package de.synitlabs.sinitphone;

import android.os.Handler;
import android.os.Looper;
import android.util.Log;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.IOException;

import okhttp3.Call;
import okhttp3.Callback;
import okhttp3.OkHttpClient;
import okhttp3.Request;
import okhttp3.Response;

public class MagnusApiClient {
    private String baseUrl = "https://" + ApiConfig.DEFAULT_DOMAIN + ApiConfig.DEFAULT_API_PATH;
    private final OkHttpClient client = new OkHttpClient();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());

    public interface ApiCallback<T> {
        void onSuccess(T result);
        void onError(String error);
    }

    public void setBaseUrl(String url) {
        this.baseUrl = url;
    }

    public void login(String username, String password, ApiCallback<JSONObject> callback) {
        JSONObject body = new JSONObject();
        try {
            body.put("action", "login");
            body.put("username", username);
            body.put("password", password);
        } catch (Exception ignored) {}
        executePostRequest(baseUrl, body, callback::onSuccess, callback::onError);
    }

    /** Which verification methods the server offers: {"call", "verify_number", "email", "registration"}. */
    public void verifyMethods(ApiCallback<JSONObject> callback) {
        JSONObject body = new JSONObject();
        try {
            body.put("action", "verify_methods");
        } catch (Exception ignored) {}
        executePostRequest(baseUrl, body, json -> callback.onSuccess(json.getJSONObject("data")), callback::onError);
    }

    /**
     * Starts a passwordless sign-in / registration. method: "call" or "email". For a new account email is
     * required. Returns {"token", "purpose", "method", "verify_number", "email_hint", "expires_in"}.
     */
    public void verifyStart(String username, String method, String email, String firstname,
                            ApiCallback<JSONObject> callback) {
        JSONObject body = new JSONObject();
        try {
            body.put("action", "verify_start");
            body.put("client", "app");
            body.put("username", username);
            body.put("method", method);
            body.put("email", email == null ? "" : email);
            body.put("firstname", firstname == null ? "" : firstname);
        } catch (Exception ignored) {}
        executePostRequest(baseUrl, body, json -> callback.onSuccess(json.getJSONObject("data")), callback::onError);
    }

    /**
     * Polls / finishes a verification. The result has "verify_status": "pending" or "verified"; when
     * verified, "data" holds the account incl. the new "sip-username" / "sip-password".
     */
    public void verifyFinish(String token, String code, ApiCallback<JSONObject> callback) {
        JSONObject body = new JSONObject();
        try {
            body.put("action", "verify_finish");
            body.put("token", token);
            body.put("code", code == null ? "" : code);
        } catch (Exception ignored) {}
        executePostRequest(baseUrl, body, callback::onSuccess, callback::onError);
    }

    // All account actions need the portal password (the server rejects requests without it). They are
    // sent as POST form fields so the credentials don't end up in URLs / server access logs.
    private JSONObject authBody(String action, String username, String password) {
        JSONObject body = new JSONObject();
        try {
            body.put("action", action);
            body.put("username", username);
            body.put("password", password);
        } catch (Exception ignored) {}
        return body;
    }

    public void getBalance(String username, String password, ApiCallback<String> callback) {
        executePostRequest(baseUrl, authBody("balance", username, password), json -> {
            if (json.has("balance")) {
                callback.onSuccess(json.getString("balance"));
            } else if (json.has("data") && json.getJSONObject("data").has("credit")) {
                callback.onSuccess(json.getJSONObject("data").getString("credit"));
            } else {
                callback.onError("No balance field");
            }
        }, callback::onError);
    }

    public void getCallHistory(String username, String password, ApiCallback<JSONArray> callback) {
        executePostRequest(baseUrl, authBody("call", username, password), json -> {
            if (json.has("data")) {
                callback.onSuccess(json.getJSONArray("data"));
            } else {
                callback.onError("No history found");
            }
        }, callback::onError);
    }

    public void getUserInfo(String username, String password, ApiCallback<JSONObject> callback) {
        executePostRequest(baseUrl, authBody("user_info", username, password), json -> {
            if (json.has("data")) {
                callback.onSuccess(json.getJSONObject("data"));
            } else {
                callback.onError("No user data found");
            }
        }, callback::onError);
    }

    private void executePostRequest(String url, JSONObject jsonBody, JsonProcessor processor, ErrorHandler errorHandler) {
        okhttp3.FormBody.Builder formBuilder = new okhttp3.FormBody.Builder();
        java.util.Iterator<String> keys = jsonBody.keys();
        while(keys.hasNext()) {
            String key = keys.next();
            formBuilder.add(key, jsonBody.optString(key));
        }

        Request request = new Request.Builder()
                .url(url)
                .post(formBuilder.build())
                .build();

        client.newCall(request).enqueue(new Callback() {
            @Override
            public void onFailure(Call call, IOException e) {
                mainHandler.post(() -> errorHandler.onError(e.getMessage()));
            }

            @Override
            public void onResponse(Call call, Response response) throws IOException {
                handleResponse(response, processor, errorHandler);
            }
        });
    }

    private void handleResponse(Response response, JsonProcessor processor, ErrorHandler errorHandler) throws IOException {
        String responseData = (response.body() != null) ? response.body().string() : "";
        if (response.isSuccessful()) {
            try {
                JSONObject json = new JSONObject(responseData);
                if ("success".equals(json.optString("status"))) {
                    mainHandler.post(() -> {
                        try { processor.process(json); } catch (Exception e) { errorHandler.onError(e.getMessage()); }
                    });
                } else {
                    mainHandler.post(() -> errorHandler.onError(json.optString("message", "Unknown error")));
                }
            } catch (Exception e) {
                mainHandler.post(() -> errorHandler.onError("Invalid server response"));
            }
        } else {
            mainHandler.post(() -> errorHandler.onError("Server error: " + response.code()));
        }
    }

    interface JsonProcessor { void process(JSONObject json) throws Exception; }
    interface ErrorHandler { void onError(String error); }
}
