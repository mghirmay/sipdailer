package de.synitlabs.sinitphone;

import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Bundle;
import android.view.View;
import android.widget.Button;
import android.widget.EditText;
import android.widget.ImageButton;
import android.widget.ProgressBar;
import android.widget.Toast;

import androidx.appcompat.app.AppCompatActivity;
import androidx.preference.PreferenceManager;

import org.json.JSONObject;

public class LoginActivity extends AppCompatActivity {

    private EditText etUsername, etPassword;
    private Button btnLogin, btnSkip, btnGoRegister, btnForgotPassword;
    private ImageButton btnServerSettings;
    private ProgressBar progressBar;
    private final MagnusApiClient apiClient = new MagnusApiClient();

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        
        setContentView(R.layout.activity_login);

        etUsername = findViewById(R.id.login_username);
        etPassword = findViewById(R.id.login_password);
        btnLogin = findViewById(R.id.btn_login);
        btnForgotPassword = findViewById(R.id.btn_forgot_password);
        btnSkip = findViewById(R.id.btn_skip_login);
        btnServerSettings = findViewById(R.id.btn_server_settings);
        btnGoRegister = findViewById(R.id.tv_register_link);
        progressBar = findViewById(R.id.login_progress);

        updateApiUrl();

        btnLogin.setOnClickListener(v -> attemptLogin());
        btnForgotPassword.setOnClickListener(v -> {
            Intent intent = new Intent(this, ForgotPasswordActivity.class);
            String typed = etUsername.getText().toString().trim();
            if (typed.contains("@")) {
                intent.putExtra(ForgotPasswordActivity.EXTRA_EMAIL, typed);
            }
            startActivity(intent);
        });
        btnSkip.setOnClickListener(v -> {
            if (isTaskRoot()) {
                Intent intent = new Intent(this, MainActivity.class);
                intent.putExtra("skipped_login", true);
                startActivity(intent);
            }
            finish();
        });
        btnServerSettings.setOnClickListener(v -> ApiConfig.showServerSettingsDialog(this, this::updateApiUrl));
        btnGoRegister.setOnClickListener(v -> {
            startActivity(new Intent(this, RegisterActivity.class));
        });
    }

    private void updateApiUrl() {
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(this);
        apiClient.setBaseUrl(ApiConfig.apiUrl(prefs));
    }

    private void attemptLogin() {
        final String loginUser = etUsername.getText().toString().trim();
        final String loginPass = etPassword.getText().toString().trim();

        if (loginUser.isEmpty() || loginPass.isEmpty()) {
            Toast.makeText(this, "Username and password required", Toast.LENGTH_SHORT).show();
            return;
        }

        progressBar.setVisibility(View.VISIBLE);
        btnLogin.setEnabled(false);

        apiClient.login(loginUser, loginPass, new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject result) {
                progressBar.setVisibility(View.GONE);
                
                try {
                    JSONObject data = result.getJSONObject("data");
                    
                    // The server no longer sends the password back. 
                    // We use the 'loginPass' that the user just typed.
                    String sipUser = data.getString("sip-username");

                    SharedPreferences.Editor editor = PreferenceManager.getDefaultSharedPreferences(LoginActivity.this).edit();
                    
                    // 1. Store the Login Credentials (used for API calls)
                    editor.putString("loginUsernamePref", loginUser);
                    editor.putString("loginPasswordPref", loginPass);
                    
                    // 2. Store the SIP Credentials (since password is the same)
                    editor.putString("namePref", sipUser);
                    editor.putString("passPref", loginPass); // Using the password entered locally
                    
                    editor.putBoolean("enabledPref", true);
                    editor.apply();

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
                progressBar.setVisibility(View.GONE);
                btnLogin.setEnabled(true);
                Toast.makeText(LoginActivity.this, "Login Failed: " + error, Toast.LENGTH_LONG).show();
            }
        });
    }
}
