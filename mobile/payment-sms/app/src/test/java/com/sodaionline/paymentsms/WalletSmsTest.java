package com.sodaionline.paymentsms;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

public class WalletSmsTest {
    private static final String PAID = "You have received Tk 500.00 from 01712345678. Ref 12. TrxID ABC1234567";

    @Test public void walletPaymentsAreSent() {
        assertTrue(WalletSms.isPayment("bKash", PAID));
        assertTrue(WalletSms.isPayment("NAGAD", "Money Received.\nAmount: Tk 500.00\nTxnID: 7ABCDEFG"));
        assertTrue(WalletSms.isPayment("16216", "Tk500.00 received from A/C:017123456781 TxnId: 1234567890"));
    }

    @Test public void othersStayOnThePhone() {
        assertFalse(WalletSms.isPayment("+8801712345678", PAID));
        assertFalse(WalletSms.isPayment("01716216000", PAID));
        assertFalse(WalletSms.isPayment("bKash", "Your bKash verification code is 123456"));
        assertFalse(WalletSms.isPayment(null, PAID));
    }
}
