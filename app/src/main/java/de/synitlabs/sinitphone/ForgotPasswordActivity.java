package de.synitlabs.sinitphone;

import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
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

public class ForgotPasswordActivity extends AppCompatActivity {

    public static final String EXTRA_EMAIL = "email";

    private View stepRequest, stepConfirm;
    private EditText etForgotEmail, etResetEmail, etResetCode, etNewPassword, etConfirmPassword;
    private Button btnSendCode, btnConfirmReset;
    private TextView tvStatus;
    private ProgressBar progressBar;
    private final MagnusApiClient apiClient = new MagnusApiClient();

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_forgot_password);

        stepRequest = findViewById(R.id.forgot_step_request);
        stepConfirm = findViewById(R.id.forgot_step_confirm);
        etForgotEmail = findViewById(R.id.forgot_email);
        etResetEmail = findViewById(R.id.reset_email);
        etResetCode = findViewById(R.id.reset_code);
        etNewPassword = findViewById(R.id.reset_new_password);
        etConfirmPassword = findViewById(R.id.reset_confirm_password);
        btnSendCode = findViewById(R.id.btn_send_reset_code);
        btnConfirmReset = findViewById(R.id.btn_confirm_reset);
        tvStatus = findViewById(R.id.tv_forgot_status);
        progressBar = findViewById(R.id.forgot_progress);

        ImageButton btnServerSettings = findViewById(R.id.btn_server_settings_forgot);
        Button btnHaveCode = findViewById(R.id.tv_have_code);
        Button btnNeedNewCode = findViewById(R.id.tv_need_new_code);
        Button btnContactSupport = findViewById(R.id.btn_contact_support);
        Button btnBackToLogin = findViewById(R.id.tv_back_to_login);

        String prefillEmail = getIntent().getStringExtra(EXTRA_EMAIL);
        if (prefillEmail != null && !prefillEmail.trim().isEmpty()) {
            etForgotEmail.setText(prefillEmail.trim());
            etResetEmail.setText(prefillEmail.trim());
        }

        updateApiUrl();

        btnServerSettings.setOnClickListener(v -> ApiConfig.showServerSettingsDialog(this, this::updateApiUrl));
        btnSendCode.setOnClickListener(v -> attemptRequestReset());
        btnConfirmReset.setOnClickListener(v -> attemptConfirmReset());
        btnHaveCode.setOnClickListener(v -> showStep(true));
        btnNeedNewCode.setOnClickListener(v -> showStep(false));
        btnContactSupport.setOnClickListener(v -> openSupportEmail());
        btnBackToLogin.setOnClickListener(v -> finish());
    }

    private void updateApiUrl() {
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(this);
        apiClient.setBaseUrl(ApiConfig.apiUrl(prefs));
    }

    private void showStep(boolean confirmStep) {
        if (confirmStep) {
            String email = etForgotEmail.getText().toString().trim();
            if (!email.isEmpty()) {
                etResetEmail.setText(email);
            }
            stepRequest.setVisibility(View.GONE);
            stepConfirm.setVisibility(View.VISIBLE);
        } else {
            stepConfirm.setVisibility(View.GONE);
            stepRequest.setVisibility(View.VISIBLE);
        }
    }

    private void showStatus(String message, boolean isError) {
        if (message == null || message.trim().isEmpty()) {
            tvStatus.setVisibility(View.GONE);
            return;
        }
        tvStatus.setText(message);
        tvStatus.setTextColor(getColor(isError ? R.color.error : R.color.on_background));
        tvStatus.setVisibility(View.VISIBLE);
    }

    private void setBusy(boolean busy) {
        progressBar.setVisibility(busy ? View.VISIBLE : View.GONE);
        btnSendCode.setEnabled(!busy);
        btnConfirmReset.setEnabled(!busy);
    }

    private void attemptRequestReset() {
        String email = etForgotEmail.getText().toString().trim();
        if (email.isEmpty() || !Patterns.EMAIL_ADDRESS.matcher(email).matches()) {
            showStatus("Please enter a valid email address.", true);
            return;
        }
        showStatus(null, false);
        setBusy(true);
        apiClient.requestPasswordReset(email, new MagnusApiClient.ApiCallback<String>() {
            @Override
            public void onSuccess(String message) {
                setBusy(false);
                showStep(true);
                showStatus(message, false);
            }

            @Override
            public void onError(String error) {
                setBusy(false);
                showStatus(error, true);
            }
        });
    }

    private void attemptConfirmReset() {
        String email = etResetEmail.getText().toString().trim();
        String code = etResetCode.getText().toString().trim();
        String newPassword = etNewPassword.getText().toString();
        String confirmPassword = etConfirmPassword.getText().toString();

        if (email.isEmpty() || !Patterns.EMAIL_ADDRESS.matcher(email).matches()) {
            showStatus("Please enter a valid email address.", true);
            return;
        }
        if (!code.matches("\\d{6}")) {
            showStatus("Please enter the 6-digit reset code from your email.", true);
            return;
        }
        if (!ApiConfig.isValidPassword(newPassword)) {
            showStatus("Password: 8-80 chars, no spaces or ; [ ] : @ /", true);
            return;
        }
        if (!newPassword.equals(confirmPassword)) {
            showStatus("Passwords do not match.", true);
            return;
        }

        showStatus(null, false);
        setBusy(true);
        apiClient.confirmPasswordReset(email, code, newPassword, new MagnusApiClient.ApiCallback<String>() {
            @Override
            public void onSuccess(String message) {
                setBusy(false);
                Toast.makeText(ForgotPasswordActivity.this, message, Toast.LENGTH_LONG).show();
                finish();
            }

            @Override
            public void onError(String error) {
                setBusy(false);
                showStatus(error, true);
            }
        });
    }

    private void openSupportEmail() {
        Intent intent = new Intent(Intent.ACTION_SENDTO);
        intent.setData(Uri.parse("mailto:" + ApiConfig.SUPPORT_EMAIL
                + "?subject=" + Uri.encode("sinitPHONE Password Reset")));
        try {
            startActivity(intent);
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "Please write an email to " + ApiConfig.SUPPORT_EMAIL, Toast.LENGTH_LONG).show();
        }
    }
}
