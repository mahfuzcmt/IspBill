package com.sodaionline.paymentsms;

import android.Manifest;
import android.content.Context;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.provider.Telephony;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;

/** Moves payment SMS from the inbox to the outbox and from the outbox to the server. */
final class Sender {
    private static final long LOOK_BACK_MS = 7L * 24 * 3600 * 1000;

    private Sender() {}

    /** Returns true when nothing is left to send. One run at a time. */
    static synchronized boolean run(Context c) {
        Settings s = new Settings(c);
        if (!s.isSet()) return true;
        scanInbox(c, s);
        Outbox box = Outbox.get(c);
        boolean allSent = true;
        for (Outbox.Item i : box.pending()) {
            try {
                String state = post(s, i.sender, i.body);
                box.mark(i.id, true, state);
                s.setError("");
            } catch (IOException e) {
                allSent = false;
                box.mark(i.id, false, String.valueOf(e.getMessage()));
                s.setError(String.valueOf(e.getMessage()));
                // One refused message must not hold back the others, but without a
                // connection or a valid token there is no point in going on.
                if (!(e instanceof ServerError) || ((ServerError) e).code == 403) break;
            }
        }
        return allSent;
    }

    /** Catches SMS whose broadcast was missed (app killed, phone restarting). */
    private static void scanInbox(Context c, Settings s) {
        if (c.checkSelfPermission(Manifest.permission.READ_SMS) != PackageManager.PERMISSION_GRANTED) return;
        long since = Math.max(s.since(), System.currentTimeMillis() - LOOK_BACK_MS);
        try (Cursor cur = c.getContentResolver().query(Telephony.Sms.Inbox.CONTENT_URI,
                new String[]{Telephony.Sms.ADDRESS, Telephony.Sms.BODY, Telephony.Sms.DATE},
                Telephony.Sms.DATE + ">=?", new String[]{String.valueOf(since)}, Telephony.Sms.DATE + " ASC")) {
            while (cur != null && cur.moveToNext()) {
                if (WalletSms.isPayment(cur.getString(0), cur.getString(1))) {
                    Outbox.get(c).add(cur.getString(0), cur.getString(1), cur.getLong(2));
                }
            }
        }
    }

    static final class ServerError extends IOException {
        final int code;
        ServerError(int code, String m) { super(m); this.code = code; }
    }

    /**
     * Returns the server's word for it: applied, stored, duplicate or ignored.
     * Sending the same SMS twice is safe - the server keeps one row per TrxID.
     */
    static String post(Settings s, String from, String message) throws IOException {
        byte[] form = ("token=" + enc(s.token()) + "&from=" + enc(from) + "&message=" + enc(message)).getBytes("UTF-8");
        HttpURLConnection h = (HttpURLConnection) new URL(s.endpoint()).openConnection();
        try {
            h.setConnectTimeout(15000);
            h.setReadTimeout(60000);   // a recharge waits for the router
            h.setInstanceFollowRedirects(false);
            h.setRequestMethod("POST");
            h.setDoOutput(true);
            h.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=utf-8");
            h.setFixedLengthStreamingMode(form.length);
            try (OutputStream o = h.getOutputStream()) { o.write(form); }
            int code = h.getResponseCode();
            if (code == 403) throw new ServerError(code, "Server refused the token - paste the address again");
            if (code != 200) throw new ServerError(code, "Server answered HTTP " + code);
            JSONObject r = new JSONObject(read(h.getInputStream()));
            if (!r.optBoolean("success")) throw new ServerError(code, "Server: " + r.optString("message"));
            return r.optString("message");
        } catch (JSONException e) {
            throw new ServerError(200, "Unexpected answer - is this the billing server?");
        } finally {
            h.disconnect();
        }
    }

    private static String enc(String v) throws IOException { return URLEncoder.encode(v, "UTF-8"); }

    private static String read(InputStream in) throws IOException {
        try (InputStream i = in) {
            ByteArrayOutputStream o = new ByteArrayOutputStream();
            byte[] b = new byte[4096];
            for (int n; (n = i.read(b)) > 0 && o.size() < 65536; ) o.write(b, 0, n);
            return o.toString("UTF-8");
        }
    }
}
