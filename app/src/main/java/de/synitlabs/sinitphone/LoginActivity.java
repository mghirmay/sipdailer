package de.synitlabs.sinitphone;

import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Bundle;
import android.view.View;
import android.widget.Button;
import android.widget.EditText;
import android.widget.ImageButton;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AppCompatActivity;
import androidx.preference.PreferenceManager;

import org.json.JSONObject;

/**
 * Passwordless sign-in (2.2): the customer enters the phone number (or e-mail) and confirms it by a call
 * to the verification number or by a code sent by e-mail (VerifyActivity). Signing in this way gives the
 * phone a new SIP secret, so an old/lost device stops working.
 * The old password sign-in stays available for accounts whose username is not a phone number.
 */
public class LoginActivity extends AppCompatActivity {

    private EditText etUsername, etPassword;
    private Button btnVerifyCall, btnVerifyEmail, btnLogin;
    private TextView tvHint;
    private View passwordGroup;
    private ProgressBar progressBar;
    private final MagnusApiClient apiClient = new MagnusApiClient();
    private boolean callAvailable;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_login);

        etUsername = findViewById(R.id.login_username);
        etPassword = findViewById(R.id.login_password);
        btnVerifyCall = findViewById(R.id.btn_verify_call);
        btnVerifyEmail = findViewById(R.id.btn_verify_email);
        btnLogin = findViewById(R.id.btn_login);
        tvHint = findViewById(R.id.login_hint);
        passwordGroup = findViewById(R.id.login_password_group);
        progressBar = findViewById(R.id.login_progress);
        Button btnPasswordToggle = findViewById(R.id.btn_password_toggle);
        Button btnSkip = findViewById(R.id.btn_skip_login);
        ImageButton btnServerSettings = findViewById(R.id.btn_server_settings);
        Button btnGoRegister = findViewById(R.id.tv_register_link);

        updateApiUrl();

        btnVerifyCall.setOnClickListener(v -> startVerification("call"));
        btnVerifyEmail.setOnClickListener(v -> startVerification("email"));
        btnLogin.setOnClickListener(v -> attemptPasswordLogin());
        btnPasswordToggle.setOnClickListener(v ->
                passwordGroup.setVisibility(passwordGroup.getVisibility() == View.VISIBLE ? View.GONE : View.VISIBLE));
        btnSkip.setOnClickListener(v -> {
            if (isTaskRoot()) {
                Intent intent = new Intent(this, MainActivity.class);
                intent.putExtra("skipped_login", true);
                startActivity(intent);
            }
            finish();
        });
        btnServerSettings.setOnClickListener(v -> ApiConfig.showServerSettingsDialog(this, () -> {
            updateApiUrl();
            loadVerifyMethods();
        }));
        btnGoRegister.setOnClickListener(v -> startActivity(new Intent(this, RegisterActivity.class)));

        loadVerifyMethods();
        DevicePhoneNumber.attach(this, etUsername, findViewById(R.id.login_phone_hint));
    }

    private void updateApiUrl() {
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(this);
        apiClient.setBaseUrl(ApiConfig.apiUrl(prefs));
    }

    /** Call verification is only offered when the server has a verification number. */
    private void loadVerifyMethods() {
        btnVerifyCall.setVisibility(View.GONE);
        apiClient.verifyMethods(new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject methods) {
                callAvailable = methods.optBoolean("call", false);
                btnVerifyCall.setVisibility(callAvailable ? View.VISIBLE : View.GONE);
                tvHint.setText(callAvailable
                        ? "Enter your phone number and confirm it with a free call, or get a code by e-mail."
                        : "Enter your phone number or e-mail address. We send you a code by e-mail.");
            }

            @Override
            public void onError(String error) {
                // Old server without passwordless sign-in: the password login still works.
                callAvailable = false;
                passwordGroup.setVisibility(View.VISIBLE);
            }
        });
    }

    private void setBusy(boolean busy) {
        progressBar.setVisibility(busy ? View.VISIBLE : View.GONE);
        btnVerifyCall.setEnabled(!busy);
        btnVerifyEmail.setEnabled(!busy);
        btnLogin.setEnabled(!busy);
    }

    private void startVerification(String method) {
        final String identifier = etUsername.getText().toString().trim();
        if (identifier.isEmpty()) {
            Toast.makeText(this, "Please enter your phone number or e-mail", Toast.LENGTH_SHORT).show();
            return;
        }
        if ("call".equals(method) && identifier.contains("@")) {
            Toast.makeText(this, "Please enter your phone number to confirm by call", Toast.LENGTH_SHORT).show();
            return;
        }
        setBusy(true);
        apiClient.verifyStart(identifier, method, "", "", new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject data) {
                setBusy(false);
                if ("register".equals(data.optString("purpose"))) {
                    // Not expected (no email given), but never leave the user stuck.
                    Toast.makeText(LoginActivity.this, "Please create an account first", Toast.LENGTH_LONG).show();
                    return;
                }
                startActivity(verifyIntent(LoginActivity.this, data, identifier));
            }

            @Override
            public void onError(String error) {
                setBusy(false);
                Toast.makeText(LoginActivity.this, error, Toast.LENGTH_LONG).show();
            }
        });
    }

    static Intent verifyIntent(android.content.Context context, JSONObject data, String phone) {
        Intent intent = new Intent(context, VerifyActivity.class);
        intent.putExtra(VerifyActivity.EXTRA_TOKEN, data.optString("token"));
        intent.putExtra(VerifyActivity.EXTRA_METHOD, data.optString("method"));
        intent.putExtra(VerifyActivity.EXTRA_PURPOSE, data.optString("purpose"));
        intent.putExtra(VerifyActivity.EXTRA_VERIFY_NUMBER, data.optString("verify_number"));
        intent.putExtra(VerifyActivity.EXTRA_EMAIL_HINT, data.optString("email_hint"));
        intent.putExtra(VerifyActivity.EXTRA_EXPIRES_IN, data.optInt("expires_in", 600));
        intent.putExtra(VerifyActivity.EXTRA_PHONE, phone);
        return intent;
    }

    /** Old accounts: username + password (the password is also the SIP secret). */
    private void attemptPasswordLogin() {
        final String loginUser = etUsername.getText().toString().trim();
        final String loginPass = etPassword.getText().toString().trim();

        if (loginUser.isEmpty() || loginPass.isEmpty()) {
            Toast.makeText(this, "Username and password required", Toast.LENGTH_SHORT).show();
            return;
        }
        setBusy(true);
        apiClient.login(loginUser, loginPass, new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject result) {
                setBusy(false);
                try {
                    JSONObject data = result.getJSONObject("data");
                    String sipUser = data.getString("sip-username");
                    ApiConfig.saveAccount(LoginActivity.this, loginUser, loginPass, sipUser);
                    Toast.makeText(LoginActivity.this, "Logged in: " + sipUser, Toast.LENGTH_SHORT).show();
                    Intent intent = new Intent(LoginActivity.this, MainActivity.class);
                    intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
                    startActivity(intent);
                    finish();
                } catch (Exception e) {
                    onError("Invalid response from server");
                }
            }

            @Override
            public void onError(String error) {
                setBusy(false);
                Toast.makeText(LoginActivity.this, "Login Failed: " + error, Toast.LENGTH_LONG).show();
            }
        });
    }
}
