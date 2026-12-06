package de.synitlabs.sinitphone;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.Context;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.os.Build;
import android.telephony.SubscriptionManager;
import android.telephony.TelephonyManager;
import android.widget.EditText;
import android.widget.TextView;

import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.content.ContextCompat;
import androidx.preference.PreferenceManager;

/**
 * Pre-fills the phone number field with the device's own number, when the SIM/carrier provides it (many
 * SIMs don't: then the result is null and the user types the number). Needs READ_PHONE_NUMBERS, asked for
 * once. This is only a convenience: the server can't tell a read number from a typed one, so it is NOT a
 * verification of the number.
 */
public final class DevicePhoneNumber {

    private static final String PREF_ASKED = "phoneNumberPermissionAsked";

    private DevicePhoneNumber() {}

    /** The device's own phone number, or null when the SIM/carrier doesn't provide it or permission is missing. */
    @SuppressLint({"MissingPermission", "HardwareIds"})
    public static String read(Context context) {
        if (ContextCompat.checkSelfPermission(context, Manifest.permission.READ_PHONE_NUMBERS)
                != PackageManager.PERMISSION_GRANTED) {
            return null;
        }
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                SubscriptionManager sm = context.getSystemService(SubscriptionManager.class);
                if (sm != null) {
                    String n = clean(sm.getPhoneNumber(SubscriptionManager.getDefaultSubscriptionId()));
                    if (n != null) return n;
                }
            }
            TelephonyManager tm = context.getSystemService(TelephonyManager.class);
            return tm == null ? null : clean(tm.getLine1Number());
        } catch (SecurityException | UnsupportedOperationException e) {
            return null;
        }
    }

    private static String clean(String number) {
        if (number == null) return null;
        String n = number.replaceAll("[^0-9+]", "");
        return n.replace("+", "").length() >= 6 ? n : null;
    }

    /**
     * Wires the pre-fill into a screen. Must be called from onCreate. Asks for the permission only once
     * (never again after the user declined); fills the field only when it is still empty.
     */
    public static void attach(AppCompatActivity activity, EditText field, TextView hint) {
        ActivityResultLauncher<String> launcher = activity.registerForActivityResult(
                new ActivityResultContracts.RequestPermission(), granted -> fill(activity, field, hint));
        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(activity);
        if (ContextCompat.checkSelfPermission(activity, Manifest.permission.READ_PHONE_NUMBERS)
                == PackageManager.PERMISSION_GRANTED) {
            fill(activity, field, hint);
        } else if (!prefs.getBoolean(PREF_ASKED, false)) {
            prefs.edit().putBoolean(PREF_ASKED, true).apply();
            launcher.launch(Manifest.permission.READ_PHONE_NUMBERS);
        }
    }

    private static void fill(Context context, EditText field, TextView hint) {
        if (field.getText().length() > 0) return;
        String number = read(context);
        if (number != null) {
            field.setText(number);
            if (hint != null) {
                hint.setText("Number taken from your SIM card - please check it.");
                hint.setVisibility(android.view.View.VISIBLE);
            }
        }
    }
}
