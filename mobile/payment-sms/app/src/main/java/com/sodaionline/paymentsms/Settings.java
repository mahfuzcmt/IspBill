package com.sodaionline.paymentsms;

import android.content.Context;
import android.content.SharedPreferences;
import android.net.Uri;

/** Server address and token, from the address pasted out of the Payments page. */
final class Settings {
    private final SharedPreferences prefs;

    Settings(Context c) {
        prefs = c.getSharedPreferences("settings", Context.MODE_PRIVATE);
    }

    String address() { return prefs.getString("address", ""); }

    boolean isSet() { return !address().isEmpty(); }

    /** SMS older than the first setup are never sent: they were handled by hand. */
    long since() { return prefs.getLong("since", Long.MAX_VALUE); }

    String error() { return prefs.getString("error", ""); }

    void setError(String e) { prefs.edit().putString("error", e).apply(); }

    /** Returns null when saved, else what is wrong with the address. */
    String save(String address) {
        address = address.trim();
        Uri u = Uri.parse(address);
        if (!"https".equalsIgnoreCase(u.getScheme()) || u.getHost() == null) {
            return "The address must start with https://";
        }
        String token = u.getQueryParameter("token");
        if (token == null || token.isEmpty() || !"api/payment-sms".equals(u.getQueryParameter("_route"))) {
            return "Copy the whole SMS forwarder address from the Payments page";
        }
        SharedPreferences.Editor e = prefs.edit().putString("address", address).putString("error", "");
        if (!prefs.contains("since")) e.putLong("since", System.currentTimeMillis());
        e.apply();
        return null;
    }

    String token() { return Uri.parse(address()).getQueryParameter("token"); }

    /** The address without the token, which goes in the body to stay out of access logs. */
    String endpoint() {
        return Uri.parse(address()).buildUpon().clearQuery().fragment(null)
                .appendQueryParameter("_route", "api/payment-sms").build().toString();
    }
}
