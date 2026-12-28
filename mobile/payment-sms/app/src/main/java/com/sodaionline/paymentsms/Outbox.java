package com.sodaionline.paymentsms;

import android.content.ContentValues;
import android.content.Context;
import android.database.Cursor;
import android.database.sqlite.SQLiteDatabase;
import android.database.sqlite.SQLiteOpenHelper;

import java.util.ArrayList;
import java.util.List;

/** Every payment SMS seen, kept until the server has confirmed it. */
final class Outbox extends SQLiteOpenHelper {
    static final class Item {
        long id;
        String sender, body, result;
        long receivedAt;
        boolean sent;
    }

    private static Outbox instance;

    static synchronized Outbox get(Context c) {
        if (instance == null) instance = new Outbox(c.getApplicationContext());
        return instance;
    }

    private Outbox(Context c) { super(c, "outbox.db", null, 1); }

    @Override public void onCreate(SQLiteDatabase db) {
        // The body holds the TrxID, so sender + body identifies one payment: the
        // same SMS seen live and again in the inbox is stored once.
        db.execSQL("CREATE TABLE sms (id INTEGER PRIMARY KEY AUTOINCREMENT, sender TEXT NOT NULL,"
                + " body TEXT NOT NULL, received_at INTEGER NOT NULL, sent INTEGER NOT NULL DEFAULT 0,"
                + " result TEXT NOT NULL DEFAULT '', UNIQUE(sender, body))");
    }

    @Override public void onUpgrade(SQLiteDatabase db, int from, int to) {}

    void add(String sender, String body, long receivedAt) {
        ContentValues v = new ContentValues();
        v.put("sender", sender);
        v.put("body", body.trim());
        v.put("received_at", receivedAt);
        getWritableDatabase().insertWithOnConflict("sms", null, v, SQLiteDatabase.CONFLICT_IGNORE);
    }

    void mark(long id, boolean sent, String result) {
        ContentValues v = new ContentValues();
        v.put("sent", sent ? 1 : 0);
        v.put("result", result);
        getWritableDatabase().update("sms", v, "id=?", new String[]{String.valueOf(id)});
    }

    List<Item> pending() { return query("sent=0", "id ASC", null); }

    List<Item> recent() { return query(null, "received_at DESC", "50"); }

    private List<Item> query(String where, String order, String limit) {
        List<Item> out = new ArrayList<>();
        try (Cursor c = getReadableDatabase().query("sms",
                new String[]{"id", "sender", "body", "received_at", "sent", "result"},
                where, null, null, null, order, limit)) {
            while (c.moveToNext()) {
                Item i = new Item();
                i.id = c.getLong(0);
                i.sender = c.getString(1);
                i.body = c.getString(2);
                i.receivedAt = c.getLong(3);
                i.sent = c.getInt(4) == 1;
                i.result = c.getString(5);
                out.add(i);
            }
        }
        return out;
    }
}
