package de.synitlabs.sinitphone;

import android.content.Intent;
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

public class RegisterActivity extends AppCompatActivity {

    private EditText etUsername, etEmail, etPassword, etFirstName;
    private Button btnRegister;
    private ImageButton btnServerSettings;
    private ProgressBar progressBar;
    private final MagnusApiClient apiClient = new MagnusApiClient();

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_register);

        etUsername = findViewById(R.id.reg_username);
        etEmail = findViewById(R.id.reg_email);
        etPassword = findViewById(R.id.reg_password);
        etFirstName = findViewById(R.id.reg_firstname);
        btnRegister = findViewById(R.id.btn_register);
        btnServerSettings = findViewById(R.id.btn_server_settings_reg);
        progressBar = findViewById(R.id.reg_progress);
        TextView tvLoginLink = findViewById(R.id.tv_login_link);

        updateApiUrl();

        btnRegister.setOnClickListener(v -> attemptRegister());
        btnServerSettings.setOnClickListener(v -> ApiConfig.showServerSettingsDialog(this, this::updateApiUrl));
        tvLoginLink.setOnClickListener(v -> finish());
    }

    private void updateApiUrl() {
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(this);
        apiClient.setBaseUrl(ApiConfig.apiUrl(prefs));
    }

    private void attemptRegister() {
        String phone = etUsername.getText().toString().trim();
        String email = etEmail.getText().toString().trim();
        String password = etPassword.getText().toString();
        String name = etFirstName.getText().toString().trim();

        if (phone.isEmpty()) {
            Toast.makeText(this, "Please enter your phone number", Toast.LENGTH_SHORT).show();
            return;
        }
        if (email.isEmpty() || !Patterns.EMAIL_ADDRESS.matcher(email).matches()) {
            Toast.makeText(this, "Please enter a valid email address", Toast.LENGTH_SHORT).show();
            return;
        }
        if (!ApiConfig.isValidPassword(password)) {
            Toast.makeText(this, "Password: 8-80 chars, no spaces or ; [ ] : @ /", Toast.LENGTH_LONG).show();
            return;
        }

        progressBar.setVisibility(View.VISIBLE);
        btnRegister.setEnabled(false);

        apiClient.register(phone, password, name, "", email, new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject result) {
                progressBar.setVisibility(View.GONE);
                String sipUser = phone;
                try {
                    JSONObject data = result.optJSONObject("data");
                    if (data != null) {
                        sipUser = data.optString("sip-username", data.optString("accountcode", phone));
                    }
                } catch (Exception ignored) {}

                SharedPreferences.Editor editor = PreferenceManager.getDefaultSharedPreferences(RegisterActivity.this).edit();
                editor.putString("loginUsernamePref", sipUser);
                editor.putString("loginPasswordPref", password);
                editor.putString("namePref", sipUser);
                editor.putString("passPref", password);
                editor.putBoolean("enabledPref", true);
                editor.apply();

                Toast.makeText(RegisterActivity.this,
                        "Account created: " + sipUser + ". Welcome email sent to " + email,
                        Toast.LENGTH_LONG).show();
                Intent intent = new Intent(RegisterActivity.this, MainActivity.class);
                intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
                startActivity(intent);
                finish();
            }

            @Override
            public void onError(String error) {
                progressBar.setVisibility(View.GONE);
                btnRegister.setEnabled(true);
                Toast.makeText(RegisterActivity.this, "Registration failed: " + error, Toast.LENGTH_LONG).show();
            }
        });
    }
}
