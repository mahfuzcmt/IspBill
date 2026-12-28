package com.sodaionline.paymentsms;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Bundle;
import android.os.PowerManager;
import android.text.format.DateFormat;
import android.view.View;
import android.widget.EditText;
import android.widget.TextView;
import android.widget.Toast;

import java.io.IOException;
import java.util.List;

public class MainActivity extends Activity {
    private static final String[] SMS = {Manifest.permission.RECEIVE_SMS, Manifest.permission.READ_SMS};
    private Settings settings;
    private EditText address;

    @Override protected void onCreate(Bundle b) {
        super.onCreate(b);
        setContentView(R.layout.main);
        settings = new Settings(this);
        address = findViewById(R.id.address);
        address.setText(settings.address());
        findViewById(R.id.save).setOnClickListener(v -> save());
        findViewById(R.id.permission).setOnClickListener(v -> askSms());
        findViewById(R.id.battery).setOnClickListener(v -> askBattery());
        findViewById(R.id.sync).setOnClickListener(v -> background(() -> Sender.run(this) ? "Up to date" : settings.error()));
    }

    @Override protected void onResume() {
        super.onResume();
        if (settings.isSet()) SendJob.schedule(this);
        refresh();
    }

    @Override public void onRequestPermissionsResult(int code, String[] p, int[] r) {
        // Refused for good, or blocked for apps installed from a file: only the settings screen helps.
        if (!hasSms() && !shouldShowRequestPermissionRationale(SMS[0])) {
            toast("Open Permissions here and allow SMS. If it is greyed out, use the ⋮ menu: Allow restricted settings");
            startActivity(new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                    Uri.parse("package:" + getPackageName())));
        }
        refresh();
    }

    private void save() {
        String problem = settings.save(address.getText().toString());
        if (problem != null) {
            toast(problem);
            return;
        }
        SendJob.schedule(this);
        // Not a payment, so the server answers "ignored" - which proves address and token.
        background(() -> {
            try {
                Sender.post(settings, "test", "connection test");
                settings.setError("");
                return "Saved. The server accepted the connection.";
            } catch (IOException e) {
                settings.setError(String.valueOf(e.getMessage()));
                return "Saved, but the test failed: " + e.getMessage();
            }
        });
    }

    private void askSms() { requestPermissions(SMS, 1); }

    @SuppressLint("BatteryLife")   // installed privately; payments must be sent while the phone sleeps
    private void askBattery() {
        startActivity(new Intent(android.provider.Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS,
                Uri.parse("package:" + getPackageName())));
    }

    private boolean hasSms() {
        for (String p : SMS) if (checkSelfPermission(p) != PackageManager.PERMISSION_GRANTED) return false;
        return true;
    }

    private interface Work { String run(); }

    private void background(Work w) {
        new Thread(() -> {
            String message = w.run();
            runOnUiThread(() -> {
                if (isDestroyed()) return;
                toast(message);
                refresh();
            });
        }).start();
    }

    private void refresh() {
        boolean battery = getSystemService(PowerManager.class).isIgnoringBatteryOptimizations(getPackageName());
        findViewById(R.id.permission).setVisibility(hasSms() ? View.GONE : View.VISIBLE);
        findViewById(R.id.battery).setVisibility(battery ? View.GONE : View.VISIBLE);
        findViewById(R.id.sync).setEnabled(settings.isSet());

        int waiting = Outbox.get(this).pending().size();
        String s;
        if (!settings.isSet()) s = "Not set up: paste the forwarder address";
        else if (!hasSms()) s = "Not working: SMS permission is missing";
        else if (!settings.error().isEmpty()) s = "Problem: " + settings.error();
        else s = "Working";
        if (waiting > 0) s += "\n" + waiting + " SMS waiting to be sent";
        ((TextView) findViewById(R.id.status)).setText(s);

        List<Outbox.Item> items = Outbox.get(this).recent();
        StringBuilder log = new StringBuilder(items.isEmpty() ? "None yet." : "");
        for (Outbox.Item i : items) {
            log.append(DateFormat.format("dd MMM HH:mm", i.receivedAt)).append("  ").append(i.sender).append("  [")
                    .append(i.sent ? describe(i.result) : "waiting" + (i.result.isEmpty() ? "" : ": " + i.result))
                    .append("]\n").append(i.body).append("\n\n");
        }
        ((TextView) findViewById(R.id.log)).setText(log);
    }

    private static String describe(String result) {
        switch (result) {
            case "applied": return "customer recharged";
            case "stored": return "needs approval on the Payments page";
            case "duplicate": return "already received";
            case "ignored": return "not incoming money";
            default: return result;
        }
    }

    private void toast(String m) { Toast.makeText(this, m, Toast.LENGTH_LONG).show(); }
}
