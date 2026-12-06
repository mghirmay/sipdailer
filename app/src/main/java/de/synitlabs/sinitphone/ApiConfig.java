package de.synitlabs.sinitphone;

import android.content.Context;
import android.content.SharedPreferences;
import android.view.LayoutInflater;
import android.view.View;
import android.widget.EditText;
import android.widget.Toast;

import androidx.appcompat.app.AlertDialog;
import androidx.preference.PreferenceManager;

/**
 * Where the sinitPHONE account API lives (login, balance, call history, user info, refill requests,
 * registration, password reset), plus shared validation and server settings dialog helpers.
 */
public final class ApiConfig {
    public static final String DEFAULT_DOMAIN = "synitlabs.de";
    /** New API on the sinitphone database (replaces the MagnusBilling proxy). */
    public static final String DEFAULT_API_PATH = "/webAPI/api.php";
    /** Old default; still served on the server as an alias of api.php for older app versions. */
    static final String LEGACY_API_PATH = "/webAPI/magnusbillingApi.php";
    public static final String SUPPORT_EMAIL = "synitlab@gmail.com";

    private ApiConfig() {}

    /** The configured API path; an untouched old default is upgraded to the new endpoint once. */
    public static String apiPath(SharedPreferences prefs) {
        String path = prefs.getString("apiPathPref", DEFAULT_API_PATH);
        if (path == null || path.trim().isEmpty() || LEGACY_API_PATH.equals(path.trim())) {
            path = DEFAULT_API_PATH;
            prefs.edit().putString("apiPathPref", path).apply();
        }
        return path.trim();
    }

    public static String domain(SharedPreferences prefs) {
        String domain = prefs.getString("domainPref", DEFAULT_DOMAIN);
        return (domain == null || domain.trim().isEmpty()) ? DEFAULT_DOMAIN : domain.trim();
    }

    public static String apiUrl(SharedPreferences prefs) {
        return "https://" + domain(prefs) + apiPath(prefs);
    }

    /**
     * Stores an account after sign-in. Since 2.2 the server generates the secret: it is both the SIP password
     * and the password for the account API, and the user never sees it.
     */
    public static void saveAccount(Context context, String apiUser, String secret, String sipUser) {
        PreferenceManager.getDefaultSharedPreferences(context).edit()
                .putString("loginUsernamePref", apiUser)
                .putString("loginPasswordPref", secret)
                .putString("namePref", sipUser)
                .putString("passPref", secret)
                .putBoolean("enabledPref", true)
                .apply();
    }

    public static void showServerSettingsDialog(Context context, Runnable onSaved) {
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(context);
        View dialogView = LayoutInflater.from(context).inflate(R.layout.dialog_server_settings, null);
        EditText etDomain = dialogView.findViewById(R.id.edit_domain);
        EditText etPath = dialogView.findViewById(R.id.edit_api_path);

        etDomain.setText(prefs.getString("domainPref", DEFAULT_DOMAIN));
        etPath.setText(apiPath(prefs));

        new AlertDialog.Builder(context)
                .setTitle("Server Settings")
                .setView(dialogView)
                .setPositiveButton("Save", (dialog, which) -> {
                    String domain = etDomain.getText().toString().trim();
                    String path = etPath.getText().toString().trim();

                    prefs.edit()
                            .putString("domainPref", domain)
                            .putString("apiPathPref", path)
                            .apply();

                    if (onSaved != null) {
                        onSaved.run();
                    }
                    Toast.makeText(context, "Settings updated", Toast.LENGTH_SHORT).show();
                })
                .setNegativeButton("Cancel", null)
                .show();
    }
}
