# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

An Android SIP/VoIP dialer app ("sinitPHONE") built on the Linphone SDK, targeting the `synitlabs.de` SIP
server, with an optional web-portal login/billing layer (`webAPI/` + `backend/`). Package/namespace:
`de.synitlabs.sinitphone`, minSdk 26, targetSdk 34, versionCode 4 (2.2).

## Build & Deploy

Standard Gradle project, no CI/CD. There is no `gradlew` script in the repo (only
`gradle/wrapper/gradle-wrapper.properties`, Gradle 8.13): use Android Studio or a local Gradle 8.13. Backend tests:
`cd backend && php tests/run.php` (database tests need `SINITPHONE_TEST_DSN`, see `backend/README.md`).

```bash
# Build debug APK
./gradlew assembleDebug

# Install on connected device
./gradlew installDebug
# or
adb install app/build/outputs/apk/debug/app-debug.apk
```

`settings.gradle` configures the Linphone Maven repo (`https://download.linphone.org/maven_repository`).
`app/build.gradle` declares `org.linphone:linphone-sdk-android:5.2.+` plus `okhttp3` for the MagnusBilling
API calls. Supported ABIs: arm64-v8a, armeabi-v7a.

## Architecture

Source is under `app/src/main/java/de/synitlabs/sinitphone/` (single package, no submodules):

- **`LinphoneService.java`** — Foreground service (type: microphone) that owns the Linphone `Core` for the
  app lifetime. Handles account registration, outgoing/incoming calls, and broadcasts state changes
  (`ACTION_REGISTRATION_STATE`, `ACTION_CALL_STATE_CHANGED`) via local intents. Public API:
  `registerAccount()`, `makeCall(address)`, `answerCall()`, `hangUp()`, `isInCall()`. Launches
  `ActiveCallActivity` for outgoing calls and `IncomingCallActivity` for incoming ones.

- **`MainActivity.java`** — Launcher activity (`MAIN`/`LAUNCHER`). Bottom navigation (Dialpad / History /
  Settings tabs — there is no Contacts tab currently wired in, see below), binds to `LinphoneService`,
  requests runtime permissions (RECORD_AUDIO, READ_CONTACTS, POST_NOTIFICATIONS), and shows a colored
  status indicator reflecting registration state. On successful registration it also calls
  `MagnusApiClient.getUserInfo()` to refresh the displayed account balance.

- **`ActiveCallActivity.java`** — Full-screen in-call UI (speaker toggle, hang up, live call-state text),
  shown once a call connects; finishes itself on `End`/`Released`/`Error` call-state broadcasts.

- **`IncomingCallActivity.java`** — Full-screen incoming call UI, shown over the lock screen. Answer
  hands off to `ActiveCallActivity`; Decline ends the call.

- **`WalkieTalkieActivity.java`** — Alternative single-button UI. Large image button opens a dialog with
  an inline dialpad to enter a callee address. Binds the same `LinphoneService`.

- **`SipSettings.java`** — `PreferenceFragmentCompat`-based settings activity (`res/xml/preferences.xml`).
  Keys: `loginUsernamePref`/`loginPasswordPref` (portal/API account), `namePref`, `passPref` (SIP
  credentials), `enabledPref`, `domainPref` (default `synitlabs.de`), `apiPathPref` (default
  `/webAPI/api.php` since v2.1; `ApiConfig` upgrades the old `/webAPI/magnusbillingApi.php` default once),
  `portPref` (default `5060`), `transportPref` (UDP/TCP/TLS), `stunEnabledPref`/`stunServerPref`,
  `countryCodePref`, `reconnectPref` (forces re-registration), `logoutPref` (clears SIP credentials and
  routes to `LoginActivity`).

- **`LoginActivity.java` / `RegisterActivity.java` / `VerifyActivity.java`** — passwordless sign-in/signup
  (2.2): phone number (+ e-mail for new accounts) → `verify_start` → `VerifyActivity` either shows the
  verification number to call (polls `verify_finish` every 3 s) or takes the 6-digit e-mail code. On success
  the server returns a fresh random SIP secret; `ApiConfig.saveAccount()` stores it as both the API password
  (`loginPasswordPref`) and the SIP password (`passPref`). Signing in on a new device rotates the secret.
  Password login remains behind "Sign in with password (older accounts)". Login is skippable (`btnSkip`).
  `allowBackup=false` so the secret never moves to another device via Android backup.
  `DevicePhoneNumber` pre-fills the phone field from the SIM (READ_PHONE_NUMBERS, asked once; often null,
  then the user types it) — a convenience only, not a verification.

- **`MagnusApiClient.java`** — Thin OkHttp wrapper around `https://<domainPref><apiPathPref>`
  (`/webAPI/api.php` on the server; `/webAPI/magnusbillingApi.php` stays an alias). Actions: `login`,
  `verify_methods`, `verify_start`, `verify_finish`, `balance`, `call` (history), `user_info`.

- **`HistoryFragment.java`** — Call history tab; fetches via `MagnusApiClient.getCallHistory()` and renders
  with a `SwipeRefreshLayout` + `RecyclerView`.

- **`DialpadFragment.java`** — Dialpad tab, hosted by `MainActivity`; calls `MainActivity.makeCall()`.

- **`ContactsFragment.java`** / **`AlphabetIndexView.java`** — Device-contacts list with an A-Z fast-scroll
  index. **Currently orphaned**: neither is referenced from `MainActivity` or any other wired-up UI (the
  bottom nav menu only has Dialpad/History/Settings) — treat as in-progress/disconnected, not dead code to
  delete without checking intent first.

**Call flow:** `LinphoneService.onCreate()` creates a Linphone `Core`; `MainActivity.performRegistration()`
reads SIP prefs and calls `registerAccount()`. User dials via `DialpadFragment` → `MainActivity.makeCall()`
(appends `domainPref` if the entered address has no `@`) → `LinphoneService.makeCall()`. Incoming calls
arrive via `CoreListenerStub.onCallStateChanged()`; `LinphoneService` launches `IncomingCallActivity`, which
hands off to `ActiveCallActivity` once answered.

### Web portal / billing backend (`webAPI/` + `backend/`)

PHP 7.4 backend on the `sinitphone` MySQL database (replacing MagnusBilling; see `backend/README.md` and
`../Documentation/magnusbilling-replacement-plan.md`):
- `webAPI/api.php` — implements `login`, `user_info`, `call` (history), `balance`, `manual_refill` (records
  pending request; all accept username+password or a portal `session`), and the passwordless flow
  `verify_methods`/`verify_start`/`verify_finish`/`logout` (registration gated behind `allow_registration`,
  €0 start credit, rate-limited per IP and number). Phone numbers are confirmed by a free call to the
  verification number (`[sinitphone-verify]` + `AGI(sinitphone.php,verify)`), sign-in codes and the welcome
  mail go out via PHP `mail()` → msmtp/Gmail. See `backend/README.md` "Passwordless sign-in".
- `webAPI/magnusbillingApi.php` — alias of `api.php` for older installed apps.
- `webAPI/admin/index.php` — admin UI (customers incl. "phone number confirmed", SIP accounts, top-ups, rates, calls,
  settings). The Settings tab (`backend/lib/Settings.php`) stores whitelisted overrides in `meta` (`setting.<name>`);
  `sinitphone_config()` applies them on top of the config file (`sinitphone_file_config()` = file only).
- `webAPI/login.php` — standalone Bootstrap-based web portal (separate from the Android login flow).
- `backend/config.sample.php` — copy to `/etc/sinitphone/config.php` outside the web root (contains DB and AMI credentials).

## Key Implementation Notes

- SIP address completion: if the entered address lacks `@`, the domain from `domainPref` is appended
  before calling Linphone; `normalizeNumber()` also strips formatting and applies `countryCodePref`.
- Speaker mode is enabled by default when a call starts.
- `LinphoneService` must remain running for incoming calls to be received; it is started from
  `MainActivity` and should not be stopped while the app is in use.
- Media encryption is disabled (`NONE`); SRTP or ZRTP can be enabled via `CallParams`.
