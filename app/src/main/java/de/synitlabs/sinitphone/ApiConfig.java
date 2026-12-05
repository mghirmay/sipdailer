package de.synitlabs.sinitphone;

import android.content.SharedPreferences;

/**
 * Where the sinitPHONE account API lives (login, balance, call history, user info, refill requests).
 * Single place for the default path, so all screens use the same endpoint.
 */
public final class ApiConfig {
    public static final String DEFAULT_DOMAIN = "synitlabs.de";
    /** New API on the sinitphone database (replaces the MagnusBilling proxy). */
    public static final String DEFAULT_API_PATH = "/webAPI/api.php";
    /** Old default; still served on the server as an alias of api.php for older app versions. */
    static final String LEGACY_API_PATH = "/webAPI/magnusbillingApi.php";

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
}
