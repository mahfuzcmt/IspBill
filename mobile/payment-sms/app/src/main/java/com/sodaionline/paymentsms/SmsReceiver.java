package com.sodaionline.paymentsms;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.provider.Telephony;
import android.telephony.SmsMessage;

/** Stores an incoming wallet SMS on the phone first, then asks for it to be sent. */
public class SmsReceiver extends BroadcastReceiver {
    @Override public void onReceive(Context c, Intent intent) {
        if (!Telephony.Sms.Intents.SMS_RECEIVED_ACTION.equals(intent.getAction()) || !new Settings(c).isSet()) return;
        SmsMessage[] parts = Telephony.Sms.Intents.getMessagesFromIntent(intent);
        if (parts == null || parts.length == 0 || parts[0] == null) return;
        StringBuilder body = new StringBuilder();
        for (SmsMessage m : parts) {
            if (m != null && m.getMessageBody() != null) body.append(m.getMessageBody());
        }
        String from = parts[0].getOriginatingAddress();
        if (!WalletSms.isPayment(from, body.toString())) return;
        Outbox.get(c).add(from, body.toString(), System.currentTimeMillis());
        SendJob.schedule(c);
    }
}
