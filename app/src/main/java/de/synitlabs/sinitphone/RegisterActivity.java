package de.synitlabs.sinitphone;

import android.content.SharedPreferences;
import android.os.Bundle;
import android.util.Patterns;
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
 * Registration without a password (2.2): phone number + e-mail (+ optional name). The number is confirmed by
 * a free call to the verification number (or, when the server has none, by an e-mail code); the server then
 * creates the account with a random SIP secret and sends a welcome e-mail.
 */
public class RegisterActivity extends AppCompatActivity {

    private EditText etUsername, etEmail, etFirstName;
    private Button btnRegister;
    private ProgressBar progressBar;
    private final MagnusApiClient apiClient = new MagnusApiClient();
    private boolean callAvailable = true;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_register);

        etUsername = findViewById(R.id.reg_username);
        etEmail = findViewById(R.id.reg_email);
        etFirstName = findViewById(R.id.reg_firstname);
        btnRegister = findViewById(R.id.btn_register);
        ImageButton btnServerSettings = findViewById(R.id.btn_server_settings_reg);
        progressBar = findViewById(R.id.reg_progress);
        TextView tvLoginLink = findViewById(R.id.tv_login_link);

        updateApiUrl();
        loadVerifyMethods();
        DevicePhoneNumber.attach(this, etUsername, findViewById(R.id.reg_phone_hint));

        btnRegister.setOnClickListener(v -> attemptRegister());
        btnServerSettings.setOnClickListener(v -> ApiConfig.showServerSettingsDialog(this, () -> {
            updateApiUrl();
            loadVerifyMethods();
        }));
        tvLoginLink.setOnClickListener(v -> finish());
    }

    private void updateApiUrl() {
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(this);
        apiClient.setBaseUrl(ApiConfig.apiUrl(prefs));
    }

    private void loadVerifyMethods() {
        apiClient.verifyMethods(new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject methods) {
                callAvailable = methods.optBoolean("call", false);
                if (!methods.optBoolean("registration", true)) {
                    btnRegister.setEnabled(false);
                    Toast.makeText(RegisterActivity.this, "Registration is currently not available. Please write to "
                            + ApiConfig.SUPPORT_EMAIL, Toast.LENGTH_LONG).show();
                }
            }

            @Override
            public void onError(String error) {}
        });
    }

    private void attemptRegister() {
        String phone = etUsername.getText().toString().trim();
        String email = etEmail.getText().toString().trim();
        String name = etFirstName.getText().toString().trim();

        if (phone.isEmpty()) {
            Toast.makeText(this, "Please enter your phone number", Toast.LENGTH_SHORT).show();
            return;
        }
        if (email.isEmpty() || !Patterns.EMAIL_ADDRESS.matcher(email).matches()) {
            Toast.makeText(this, "Please enter a valid email address", Toast.LENGTH_SHORT).show();
            return;
        }

        progressBar.setVisibility(View.VISIBLE);
        btnRegister.setEnabled(false);
        apiClient.verifyStart(phone, callAvailable ? "call" : "email", email, name, new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject data) {
                progressBar.setVisibility(View.GONE);
                btnRegister.setEnabled(true);
                if (!"register".equals(data.optString("purpose"))) {
                    Toast.makeText(RegisterActivity.this,
                            "This number already has an account - please confirm it to sign in.", Toast.LENGTH_LONG).show();
                }
                startActivity(LoginActivity.verifyIntent(RegisterActivity.this, data, phone));
            }

            @Override
            public void onError(String error) {
                progressBar.setVisibility(View.GONE);
                btnRegister.setEnabled(true);
                Toast.makeText(RegisterActivity.this, error, Toast.LENGTH_LONG).show();
            }
        });
    }
}
