package de.synitlabs.sinitphone;

import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Bundle;
import android.view.MenuItem;

import androidx.annotation.NonNull;
import androidx.appcompat.app.ActionBar;
import androidx.appcompat.app.AlertDialog;
import androidx.appcompat.app.AppCompatActivity;
import androidx.preference.Preference;
import androidx.preference.PreferenceCategory;
import androidx.preference.PreferenceFragmentCompat;
import androidx.preference.PreferenceManager;

public class SipSettings extends AppCompatActivity {

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        
        ActionBar actionBar = getSupportActionBar();
        if (actionBar != null) {
            actionBar.setDisplayHomeAsUpEnabled(true);
            actionBar.setTitle("Settings");
        }

        getSupportFragmentManager()
                .beginTransaction()
                .replace(android.R.id.content, new SipPreferenceFragment())
                .commit();
    }

    @Override
    public boolean onOptionsItemSelected(@NonNull MenuItem item) {
        if (item.getItemId() == android.R.id.home) {
            onBackPressed();
            return true;
        }
        return super.onOptionsItemSelected(item);
    }

    public static class SipPreferenceFragment extends PreferenceFragmentCompat {
        private boolean advancedVisible = false;

        @Override
        public void onCreatePreferences(Bundle savedInstanceState, String rootKey) {
            setPreferencesFromResource(R.xml.preferences, rootKey);

            Preference reconnectPref = findPreference("reconnectPref");
            if (reconnectPref != null) {
                reconnectPref.setOnPreferenceClickListener(preference -> {
                    if (getActivity() instanceof MainActivity) {
                        ((MainActivity) getActivity()).forceRegister();
                    }
                    return true;
                });
            }

            Preference loginPref = findPreference("loginPref");
            if (loginPref != null) {
                loginPref.setOnPreferenceClickListener(preference -> {
                    startActivity(new Intent(getActivity(), LoginActivity.class));
                    return true;
                });
            }

            Preference logoutPref = findPreference("logoutPref");
            if (logoutPref != null) {
                logoutPref.setOnPreferenceClickListener(preference -> {
                    showLogoutConfirmation();
                    return true;
                });
            }

            PreferenceCategory advancedCategory = findPreference("advancedCategory");
            if (advancedCategory != null) {
                advancedCategory.setVisible(false);
            }

            Preference advancedToggle = findPreference("advancedTogglePref");
            if (advancedToggle != null && advancedCategory != null) {
                advancedToggle.setOnPreferenceClickListener(preference -> {
                    advancedVisible = !advancedVisible;
                    advancedCategory.setVisible(advancedVisible);
                    advancedToggle.setSummary(advancedVisible
                            ? "Tap to hide server & SIP options"
                            : "Server, SIP and network options (for support)");
                    return true;
                });
            }

            updateAccountState();
        }

        @Override
        public void onResume() {
            super.onResume();
            updateAccountState();
        }

        private void updateAccountState() {
            SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(requireContext());
            String user = prefs.getString("loginUsernamePref", "").trim();
            if (user.isEmpty()) {
                user = prefs.getString("namePref", "").trim();
            }
            boolean signedIn = !user.isEmpty();

            Preference statusPref = findPreference("accountStatusPref");
            if (statusPref != null) {
                statusPref.setTitle(signedIn ? "Signed in as " + user : "Not signed in");
                statusPref.setSummary(signedIn
                        ? "Active sinitPHONE account"
                        : "Sign in or register with your phone number");
            }

            Preference loginPref = findPreference("loginPref");
            if (loginPref != null) {
                loginPref.setTitle(signedIn ? "Switch Account" : "Login / Register");
                loginPref.setSummary(signedIn
                        ? "Sign in with another account or register"
                        : "Sign in or create a new account");
            }

            Preference reconnectPref = findPreference("reconnectPref");
            if (reconnectPref != null) {
                reconnectPref.setVisible(signedIn);
            }

            Preference logoutPref = findPreference("logoutPref");
            if (logoutPref != null) {
                logoutPref.setVisible(signedIn);
            }
        }

        private void showLogoutConfirmation() {
            new AlertDialog.Builder(requireContext())
                    .setTitle("Logout")
                    .setMessage("Are you sure you want to logout? This will clear your credentials.")
                    .setPositiveButton("Logout", (dialog, which) -> {
                        SharedPreferences prefs = PreferenceManager.getDefaultSharedPreferences(requireContext());
                        prefs.edit()
                                .remove("loginUsernamePref")
                                .remove("loginPasswordPref")
                                .remove("namePref")
                                .remove("passPref")
                                .putBoolean("enabledPref", false)
                                .apply();

                        Intent intent = new Intent(getActivity(), LoginActivity.class);
                        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
                        startActivity(intent);
                        requireActivity().finish();
                    })
                    .setNegativeButton("Cancel", null)
                    .show();
        }
    }
}
