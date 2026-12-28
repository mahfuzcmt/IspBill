package com.sodaionline.paymentsms;

import java.util.Locale;
import java.util.regex.Pattern;

/** Decides which SMS leave the phone: wallet messages that carry a transaction id. */
final class WalletSms {
    private static final String[] SENDERS = {"bkash", "nagad", "rocket", "16216", "upay"};
    // Wallet OTPs come from the same senders; they have no TrxID, so they are never sent.
    private static final Pattern TRX_ID =
            Pattern.compile("(trx|txn|transaction)\\s*id", Pattern.CASE_INSENSITIVE);

    private WalletSms() {}

    /**
     * Looser than the server on purpose: an unusual sender ID still reaches the
     * Payments page, where the server holds it for approval.
     */
    static boolean isPayment(String sender, String body) {
        if (sender == null || body == null || !TRX_ID.matcher(body).find()) return false;
        String s = sender.toLowerCase(Locale.ROOT);
        for (String id : SENDERS) {
            // A short code must match whole, or phone numbers containing it would pass.
            if (Character.isDigit(id.charAt(0)) ? s.equals(id) : s.contains(id)) return true;
        }
        return false;
    }
}
