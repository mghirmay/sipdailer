package de.synitlabs.sinitphone;

import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.view.View;
import android.widget.Button;
import android.widget.EditText;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import androidx.appcompat.app.AppCompatActivity;
import androidx.preference.PreferenceManager;

import org.json.JSONObject;

/**
 * Second step of the passwordless sign-in / registration (started by LoginActivity or RegisterActivity
 * after verify_start):
 * - method "call": the customer calls the verification number from this phone; the server rejects the call
 *   unanswered and marks the number as confirmed. This screen polls verify_finish until then.
 * - method "email": the customer enters the 6-digit code sent by e-mail.
 * On success the server returns a fresh SIP secret, which is stored and used for SIP and the account API.
 */
public class VerifyActivity extends AppCompatActivity {

    public static final String EXTRA_TOKEN = "token";
    public static final String EXTRA_METHOD = "method";
    public static final String EXTRA_PURPOSE = "purpose";
    public static final String EXTRA_VERIFY_NUMBER = "verify_number";
    public static final String EXTRA_EMAIL_HINT = "email_hint";
    public static final String EXTRA_EXPIRES_IN = "expires_in";
    public static final String EXTRA_PHONE = "phone";

    private static final long POLL_INTERVAL_MS = 3000;

    private final MagnusApiClient apiClient = new MagnusApiClient();
    private final Handler handler = new Handler(Looper.getMainLooper());

    private String token, method, purpose, verifyNumber;
    private long expiresAtElapsed;
    private boolean polling, requestInFlight, done;

    private TextView tvStatus;
    private ProgressBar progressBar;
    private EditText etCode;
    private Button btnConfirmCode;

    private final Runnable pollRunnable = new Runnable() {
        @Override
        public void run() {
            if (!polling || done) return;
            if (SystemClock.elapsedRealtime() > expiresAtElapsed) {
                showExpired();
                return;
            }
            finishVerification("");
            handler.postDelayed(this, POLL_INTERVAL_MS);
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_verify);

        Intent in = getIntent();
        token = in.getStringExtra(EXTRA_TOKEN);
        method = in.getStringExtra(EXTRA_METHOD);
        purpose = in.getStringExtra(EXTRA_PURPOSE);
        verifyNumber = in.getStringExtra(EXTRA_VERIFY_NUMBER);
        String emailHint = in.getStringExtra(EXTRA_EMAIL_HINT);
        String phone = in.getStringExtra(EXTRA_PHONE);
        int expiresIn = in.getIntExtra(EXTRA_EXPIRES_IN, 600);
        expiresAtElapsed = SystemClock.elapsedRealtime() + expiresIn * 1000L;
        if (token == null || method == null) {
            finish();
            return;
        }

        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(this);
        apiClient.setBaseUrl(ApiConfig.apiUrl(prefs));

        TextView tvTitle = findViewById(R.id.verify_title);
        tvStatus = findViewById(R.id.verify_status);
        progressBar = findViewById(R.id.verify_progress);
        View callGroup = findViewById(R.id.verify_call_group);
        View emailGroup = findViewById(R.id.verify_email_group);
        etCode = findViewById(R.id.verify_code);
        btnConfirmCode = findViewById(R.id.btn_verify_code);
        Button btnCancel = findViewById(R.id.btn_verify_cancel);
        Button btnSupport = findViewById(R.id.btn_verify_support);

        tvTitle.setText("register".equals(purpose) ? "Confirm your number" : "Sign in");
        btnCancel.setOnClickListener(v -> finish());
        btnSupport.setText("Problems? Write to " + ApiConfig.SUPPORT_EMAIL);
        btnSupport.setOnClickListener(v -> openSupportEmail());

        if ("call".equals(method)) {
            callGroup.setVisibility(View.VISIBLE);
            emailGroup.setVisibility(View.GONE);
            TextView tvNumber = findViewById(R.id.verify_number);
            TextView tvInfo = findViewById(R.id.verify_call_info);
            tvNumber.setText(verifyNumber);
            tvInfo.setText("Call this number from the phone with the number "
                    + (phone == null ? "you entered" : phone)
                    + ".\nThe call is rejected automatically, so it is free."
                    + "\nCaller ID must not be hidden.");
            Button btnCall = findViewById(R.id.btn_verify_call_now);
            btnCall.setOnClickListener(v -> dialVerifyNumber());
            tvStatus.setText("Waiting for your call…");
            progressBar.setVisibility(View.VISIBLE);
        } else {
            callGroup.setVisibility(View.GONE);
            emailGroup.setVisibility(View.VISIBLE);
            TextView tvInfo = findViewById(R.id.verify_email_info);
            tvInfo.setText("We sent a 6-digit code to " + (emailHint == null ? "your e-mail address" : emailHint)
                    + ". Please enter it here.");
            btnConfirmCode.setOnClickListener(v -> {
                String code = etCode.getText().toString().trim();
                if (!code.matches("\\d{6}")) {
                    showStatus("Please enter the 6-digit code from the e-mail.", true);
                    return;
                }
                finishVerification(code);
            });
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        if ("call".equals(method) && !done) {
            polling = true;
            handler.removeCallbacks(pollRunnable);
            handler.post(pollRunnable);
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        polling = false;
        handler.removeCallbacks(pollRunnable);
    }

    private void dialVerifyNumber() {
        String number = verifyNumber == null ? "" : verifyNumber.replaceAll("[^0-9+]", "");
        try {
            startActivity(new Intent(Intent.ACTION_DIAL, Uri.parse("tel:" + Uri.encode(number))));
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "Please call " + verifyNumber + " from your phone", Toast.LENGTH_LONG).show();
        }
    }

    private void finishVerification(String code) {
        if (requestInFlight || done) return;
        requestInFlight = true;
        boolean manual = !code.isEmpty();
        if (manual) {
            progressBar.setVisibility(View.VISIBLE);
            btnConfirmCode.setEnabled(false);
        }
        apiClient.verifyFinish(token, code, new MagnusApiClient.ApiCallback<JSONObject>() {
            @Override
            public void onSuccess(JSONObject result) {
                requestInFlight = false;
                if (manual) {
                    progressBar.setVisibility(View.GONE);
                    btnConfirmCode.setEnabled(true);
                }
                if ("verified".equals(result.optString("verify_status"))) {
                    onVerified(result.optJSONObject("data"));
                }
            }

            @Override
            public void onError(String error) {
                requestInFlight = false;
                if (manual) {
                    progressBar.setVisibility(View.GONE);
                    btnConfirmCode.setEnabled(true);
                    showStatus(error, true);
                } else if (error != null && error.contains("expired")) {
                    showExpired();
                }
                // Other errors while polling (e.g. no network for a moment): keep polling.
            }
        });
    }

    private void onVerified(JSONObject data) {
        if (data == null) {
            showStatus("Invalid response from server", true);
            return;
        }
        String sipUser = data.optString("sip-username", "");
        String secret = data.optString("sip-password", "");
        String account = data.optString("accountcode", sipUser);
        if (sipUser.isEmpty() || secret.isEmpty()) {
            showStatus("Invalid response from server", true);
            return;
        }
        done = true;
        polling = false;
        handler.removeCallbacks(pollRunnable);
        ApiConfig.saveAccount(this, account, secret, sipUser);

        Toast.makeText(this, "register".equals(purpose)
                        ? "Welcome to sinitPHONE! Your account " + sipUser + " is ready."
                        : "Signed in: " + sipUser,
                Toast.LENGTH_LONG).show();
        Intent intent = new Intent(this, MainActivity.class);
        intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
        startActivity(intent);
        finish();
    }

    private void showExpired() {
        polling = false;
        handler.removeCallbacks(pollRunnable);
        progressBar.setVisibility(View.GONE);
        showStatus("This confirmation has expired. Please go back and start again.", true);
    }

    private void showStatus(String message, boolean isError) {
        tvStatus.setText(message);
        tvStatus.setTextColor(getColor(isError ? R.color.error : R.color.text_secondary));
        tvStatus.setVisibility(View.VISIBLE);
    }

    private void openSupportEmail() {
        Intent intent = new Intent(Intent.ACTION_SENDTO);
        intent.setData(Uri.parse("mailto:" + ApiConfig.SUPPORT_EMAIL
                + "?subject=" + Uri.encode("sinitPHONE sign-in")));
        try {
            startActivity(intent);
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "Please write an e-mail to " + ApiConfig.SUPPORT_EMAIL, Toast.LENGTH_LONG).show();
        }
    }

    @Override
    protected void onDestroy() {
        handler.removeCallbacksAndMessages(null);
        super.onDestroy();
    }
}
