<?php
/**
 * Payments to personal bKash / Nagad / Rocket / Upay accounts.
 *
 * There is no gateway, so a payment is known from two independent sides:
 *   - the wallet's "money received" SMS, forwarded from the owner's phone
 *     (api/payment-sms) - carries TrxID, amount, sender and maybe a reference;
 *   - the customer's claim on the pay page - carries customer + TrxID.
 * One row of tbl_manual_payments per TrxID collects both. The account is
 * recharged automatically only when the two agree; everything else waits for
 * an admin on the Payments page.
 */
class ManualPayment
{
    /** Wallets shown to customers: config key suffix => label. */
    public static $providers = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'upay' => 'Upay'];

    /**
     * Pay-to numbers to show the customer: [['label' => .., 'number' => ..], ..].
     * Falls back to the single number the expired page has always shown.
     */
    public static function methods($config)
    {
        $out = [];
        foreach (self::$providers as $key => $label) {
            if (!empty($config['pay_number_' . $key])) {
                $out[] = ['key' => $key, 'label' => $label, 'number' => $config['pay_number_' . $key]];
            }
        }
        if (!$out) {
            $n = !empty($config['expiry_pay_number']) ? $config['expiry_pay_number'] : '01975585960';
            $out[] = ['key' => 'bkash', 'label' => 'bKash / Nagad / Rocket', 'number' => $n];
        }
        return $out;
    }

    /**
     * Customer from what a person types as their ID: the customer number
     * (tbl_customers.id), else the login name, else the phone number.
     */
    public static function findCustomer($ref)
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        if (preg_match('/^\d{1,6}$/', $ref)) {
            $c = ORM::for_table('tbl_customers')->find_one((int) $ref);
            if ($c) {
                return $c;
            }
        }
        $c = ORM::for_table('tbl_customers')->where('username', $ref)->find_one();
        if (!$c && preg_match('/^01\d{9}$/', $ref)) {
            $c = ORM::for_table('tbl_customers')->where('phonenumber', $ref)->find_one();
        }
        return $c ?: null;
    }

    /**
     * A name or login shortened for the public pay page: enough for its owner to
     * recognise, not enough to tell a stranger who it is. The stars are a fixed
     * number so they do not give away the length.
     */
    public static function mask($text)
    {
        $words = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);
        return implode(' ', array_map(function ($w) {
            preg_match_all('/\X/u', $w, $m);   // whole letters, so Bangla vowel signs stay attached
            return implode('', array_slice($m[0], 0, count($m[0]) > 4 ? 3 : 1)) . '***';
        }, $words ?: []));
    }

    /** The plan a payment renews: the account's current plan, if still offered. */
    public static function planFor($customer)
    {
        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->order_by_desc('id')->find_one();
        if (!$b) {
            return null;
        }
        $p = ORM::for_table('tbl_plans')->where('enabled', '1')->find_one($b['plan_id']);
        return $p ?: null;
    }

    /**
     * The hotspot plan that costs exactly this amount, if exactly one does.
     * Hotspot packages are bought by paying their price (10 Tk = 1-Day, ...),
     * so the amount says which one the customer wants. Free plans never match.
     */
    public static function planByAmount($amount)
    {
        $amount = (float) $amount;
        if ($amount <= 0) {
            return null;
        }
        $hit = [];
        foreach (ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->find_many() as $p) {
            if (abs((float) $p['price'] - $amount) < 0.005) {
                $hit[] = $p;
            }
        }
        return count($hit) === 1 ? $hit[0] : null;
    }

    /**
     * The plan a received amount pays for. A PPPoE subscriber always renews
     * the current plan. A hotspot customer (or an account with no plan yet)
     * gets the hotspot plan priced at exactly that amount, else the current one.
     */
    public static function planForPayment($customer, $amount)
    {
        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->order_by_desc('id')->find_one();
        if ($b && $b['type'] !== 'Hotspot') {
            return self::planFor($customer);
        }
        $byAmount = self::planByAmount($amount);
        return $byAmount ?: self::planFor($customer);
    }

    /**
     * Account for a mobile number that paid before registering - the same
     * account the captive-portal registration creates (login = number,
     * password = its last 6 digits).
     */
    private static function createHotspotCustomer($phone, $trxid)
    {
        $c = ORM::for_table('tbl_customers')->create();
        $c->username    = $phone;
        $c->password    = substr($phone, -6);
        $c->fullname    = $phone;
        $c->phonenumber = $phone;
        $c->email       = $phone . '@hotspot.local';
        $c->address     = 'Created from payment ' . $trxid;
        $c->created_at  = date('Y-m-d H:i:s');
        $c->save();
        if (function_exists('_log')) {
            _log("Hotspot account $phone created from payment $trxid", 'User', $c->id());
        }
        return ORM::for_table('tbl_customers')->find_one($c->id());
    }

    /**
     * Pull the payment facts out of a wallet SMS. Returns null unless it is
     * incoming money - a Send Money received or an agent Cash In - with a
     * transaction id and an amount. Outgoing messages (the owner's own Send
     * Money, Cash Out, Payment) are ignored.
     * 'kind' is 'cashin' for an agent deposit: there the "sender" is the agent
     * and there is no reference, so only the customer's TrxID can place it.
     * The wallets word these differently and change them now and then, so the
     * patterns are deliberately loose; the raw text is always stored.
     */
    public static function parseSms($from, $text)
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));
        $cashIn = (bool) preg_match('/cash[\s\-]*in/i', $text);
        if ($text === '' || !($cashIn || preg_match('/receiv/i', $text))) {
            return null;
        }
        if (preg_match('/cash[\s\-]*out|send money (?:tk|of|to)|you have (?:sent|paid)|payment (?:tk|of|to)\b/i', $text)) {
            return null;
        }
        if (!preg_match('/(?:Trx\s*ID|Txn\s*ID|Transaction\s*ID)\s*[:\-]?\s*([A-Z0-9]{6,20})/i', $text, $m)) {
            return null;
        }
        $trx = strtoupper($m[1]);
        if (!preg_match('/(?:Tk|BDT|৳)\.?\s*([\d,]+(?:\.\d+)?)/iu', $text, $m)) {
            return null;
        }
        $amount = (float) str_replace(',', '', $m[1]);

        $sender = '';
        if (preg_match('/(?:from|Sender|Uddokta|Agent)\s*(?:A\/C)?\s*[:\-]?\s*\+?(?:88)?(01\d{9})/i', $text, $m)) {
            $sender = $m[1];
        }
        $reference = '';
        // A reference may itself contain dots (milon@ahad.net); only the
        // sentence punctuation after it is dropped.
        if (preg_match('/\bRef(?:erence)?\b\s*[:.\-]?\s*([^\s,;]+)/i', $text, $m)) {
            $ref = rtrim($m[1], '.');
            if (!preg_match('/^(n\/?a|none|no)$/i', $ref)) {
                $reference = $ref;
            }
        }

        $hay = strtolower($from . ' ' . $text);
        $provider = 'other';
        foreach (['bkash', 'nagad', 'rocket', 'upay'] as $p) {
            if (strpos($hay, $p) !== false) { $provider = $p; break; }
        }
        if ($provider === 'other' && preg_match('/16216|dbbl/i', $hay)) {
            $provider = 'rocket';
        }
        return ['trxid' => $trx, 'amount' => $amount, 'sender' => $sender, 'reference' => $reference,
                'provider' => $provider, 'kind' => $cashIn ? 'cashin' : 'send'];
    }

    /**
     * The wallet that owns an SMS sender ID, or null if it is not a wallet's.
     * Anyone can text the phone a message worded like a payment, so only an
     * exact sender ID counts; the wording alone never recharges an account.
     */
    public static function walletOfSender($from)
    {
        $ids = ['bkash' => 'bkash', 'nagad' => 'nagad', 'rocket' => 'rocket', '16216' => 'rocket', 'upay' => 'upay'];
        $id = strtolower(trim((string) $from));
        return isset($ids[$id]) ? $ids[$id] : null;
    }

    private static function row($trxid)
    {
        $r = ORM::for_table('tbl_manual_payments')->where('trxid', $trxid)->find_one();
        return $r ?: null;
    }

    /**
     * Record a forwarded wallet SMS. Returns a short status word:
     * ignored | duplicate | applied | stored.
     */
    public static function ingestSms($from, $text)
    {
        $p = self::parseSms($from, $text);
        if (!$p) {
            return 'ignored';
        }
        $wallet = self::walletOfSender($from);
        $row = self::row($p['trxid']);
        if ($row && !empty($row['sms_at'])) {
            // The wallet's own SMS replaces an unverified one with the same
            // TrxID, so a fake message cannot block the real payment.
            if ($wallet === null || $row['status'] !== 'pending' || self::walletOfSender($row['sms_from']) !== null) {
                return 'duplicate';
            }
            $row->note = null;
        }
        if (!$row) {
            $row = ORM::for_table('tbl_manual_payments')->create();
            $row->trxid      = $p['trxid'];
            $row->status     = 'pending';
            $row->created_at = date('Y-m-d H:i:s');
        }
        $row->provider      = $wallet !== null ? $wallet : $p['provider'];
        $row->sms_from      = mb_substr(trim((string) $from), 0, 32);
        $row->sms_amount    = $p['amount'];
        $row->sms_sender    = $p['sender'];
        $row->sms_reference = mb_substr($p['reference'], 0, 64);
        $row->sms_text      = mb_substr($text, 0, 1000);
        $row->sms_at        = date('Y-m-d H:i:s');

        // Not from a wallet: keep it for the admin, but match nothing to it.
        if ($wallet === null) {
            $row->save();
            self::tryApply($row);
            return 'stored';
        }

        // "Customer ID in the reference": no claim needed if it names an account.
        // A mobile number with no account yet gets one, but only when the amount
        // buys a hotspot plan - a stray payment must not create junk accounts.
        if (empty($row['customer_id']) && $p['reference'] !== '') {
            $c = self::findCustomer($p['reference']);
            if (!$c && preg_match('/^01[3-9]\d{8}$/', $p['reference']) && self::planByAmount($p['amount'])) {
                $c = self::createHotspotCustomer($p['reference'], $p['trxid']);
            }
            if ($c) {
                $row->customer_id = $c['id'];
            }
        }
        // Send Money with no (usable) reference: the sending number itself, if
        // it is a customer's number. Never for Cash In - that number is the agent.
        if (empty($row['customer_id']) && $p['kind'] === 'send' && $p['sender'] !== '') {
            $c = ORM::for_table('tbl_customers')->where('username', $p['sender'])->find_one();
            if (!$c) {
                $same = ORM::for_table('tbl_customers')->where('phonenumber', $p['sender'])->find_many();
                $c = count($same) === 1 ? $same[0] : null;   // shared phone number = ambiguous
            }
            if ($c) {
                $row->customer_id = $c['id'];
                $row->note = 'matched by sender number';
            }
        }
        // Now that the amount is known it decides the plan (see planForPayment);
        // a plan picked earlier on the pay page stays if nothing better is known.
        if (!empty($row['customer_id'])) {
            $c = ORM::for_table('tbl_customers')->find_one($row['customer_id']);
            $plan = $c ? self::planForPayment($c, $p['amount']) : null;
            if ($plan) {
                $row->plan_id = $plan['id'];
            }
        }
        $row->save();
        return self::tryApply($row) === true ? 'applied' : 'stored';
    }

    /**
     * Record a customer's "I paid, here is my TrxID" claim.
     * Returns ['ok' => bool, 'state' => applied|pending|error, 'error' => code].
     */
    public static function claim($customer, $plan, $provider, $trxid, $ip)
    {
        $trxid = strtoupper(preg_replace('/\s+/', '', (string) $trxid));
        if (!preg_match('/^[A-Z0-9]{6,20}$/', $trxid)) {
            return ['ok' => false, 'state' => 'error', 'error' => 'bad_trxid'];
        }
        $row = self::row($trxid);
        if ($row) {
            if ($row['status'] === 'applied') {
                return ['ok' => false, 'state' => 'error', 'error' => 'used'];
            }
            if (!empty($row['claimed_at']) && (int) $row['customer_id'] !== (int) $customer['id']) {
                return ['ok' => false, 'state' => 'error', 'error' => 'claimed_by_other'];
            }
            if ($row['status'] === 'rejected') {
                return ['ok' => false, 'state' => 'error', 'error' => 'rejected'];
            }
        } else {
            $row = ORM::for_table('tbl_manual_payments')->create();
            $row->trxid      = $trxid;
            $row->provider   = isset(self::$providers[$provider]) ? $provider : 'other';
            $row->status     = 'pending';
            $row->created_at = date('Y-m-d H:i:s');
        }
        // An SMS whose reference named a different account is not silently
        // moved: keep that account and let an admin decide.
        $smsCustomer = (!empty($row['sms_at']) && !empty($row['customer_id'])) ? (int) $row['customer_id'] : 0;
        if ($smsCustomer && $smsCustomer !== (int) $customer['id']) {
            $row->note = mb_substr('Also claimed by customer #' . $customer['id'] . ' (' . $customer['username'] . ')', 0, 255);
            $row->save();
            return ['ok' => true, 'state' => 'pending'];
        }
        // If the money already arrived, its amount decides the plan (a Cash In
        // of 10 Tk is a 1-Day, whatever the account had before).
        if (!empty($row['sms_at'])) {
            $paidFor = self::planForPayment($customer, $row['sms_amount']);
            if ($paidFor) {
                $plan = $paidFor;
            }
        }
        $row->customer_id = $customer['id'];
        $row->plan_id     = $plan ? $plan['id'] : null;
        $row->claimed_at  = date('Y-m-d H:i:s');
        $row->claim_ip    = mb_substr((string) $ip, 0, 45);
        $row->save();

        return ['ok' => true, 'state' => self::tryApply($row) === true ? 'applied' : 'pending'];
    }

    /**
     * Recharge automatically when the SMS and the account agree. Returns true
     * if applied, else a reason string (kept on the row for the admin).
     */
    public static function tryApply($row)
    {
        if ($row['status'] !== 'pending') {
            return 'not pending';
        }
        if (empty($row['sms_at'])) {
            return 'no SMS yet';
        }
        if (self::walletOfSender($row['sms_from']) === null) {
            $row->note = mb_substr('SMS sender "' . $row['sms_from'] . '" is not a wallet - check the wallet app before approving', 0, 255);
            $row->save();
            return 'unverified sender';
        }
        if (empty($row['customer_id'])) {
            return 'no customer';
        }
        $reason = null;
        $customer = ORM::for_table('tbl_customers')->find_one($row['customer_id']);
        $plan = !empty($row['plan_id']) ? ORM::for_table('tbl_plans')->where('enabled', '1')->find_one($row['plan_id']) : null;
        if (!$customer) {
            $reason = 'customer not found';
        } elseif (!$plan) {
            $reason = 'no plan chosen';
        } elseif ((float) $row['sms_amount'] + 0.001 < (float) $plan['price']) {
            $reason = 'paid ' . (float) $row['sms_amount'] . ', plan costs ' . $plan['price'];
        } elseif ($row['sms_reference'] !== null && $row['sms_reference'] !== '') {
            $refCustomer = self::findCustomer($row['sms_reference']);
            if ($refCustomer && (int) $refCustomer['id'] !== (int) $customer['id']) {
                $reason = 'SMS reference names customer #' . $refCustomer['id'];
            }
        }
        if ($reason !== null) {
            $row->note = mb_substr($reason, 0, 255);
            $row->save();
            return $reason;
        }
        return self::apply($row, 'auto');
    }

    /**
     * Recharge the row's customer with the row's plan and close the row.
     * Returns true, or an error string.
     */
    public static function apply($row, $by)
    {
        $customer = ORM::for_table('tbl_customers')->find_one($row['customer_id']);
        $plan = ORM::for_table('tbl_plans')->find_one($row['plan_id']);
        if (!$customer || !$plan) {
            return 'customer or plan missing';
        }
        // Close the row first, atomically, so a double click or a claim racing
        // the SMS can never recharge twice for one TrxID.
        $st = ORM::get_db()->prepare(
            "UPDATE tbl_manual_payments SET status='applied', applied_at=?, applied_by=? WHERE id=? AND status='pending'"
        );
        $st->execute([date('Y-m-d H:i:s'), mb_substr((string) $by, 0, 45), $row['id']]);
        if ($st->rowCount() !== 1) {
            return 'already handled';
        }
        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->order_by_desc('id')->find_one();
        $router = ($b && $b['routers'] !== '') ? $b['routers'] : $plan['routers'];
        $label = isset(self::$providers[$row['provider']]) ? self::$providers[$row['provider']] : 'Wallet';

        // Hotspot time already paid for is kept: a recharge normally counts
        // from now, which would throw away e.g. 29 days of a 30-Days plan when
        // the customer sends 10 Tk for one more day.
        $carry = 0;
        if ($plan['type'] === 'Hotspot' && $b && $b['type'] === 'Hotspot' && $b['status'] === 'on') {
            $carry = max(0, strtotime($b['expiration'] . ' ' . $b['time']) - time());
        }
        try {
            $ok = Package::rechargeUser($customer['id'], $router, $plan['id'], $label, 'TrxID ' . $row['trxid']);
        } catch (Throwable $e) {
            $ok = false;
        }
        if ($ok && $carry > 0) {
            $nb = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->order_by_desc('id')->find_one();
            if ($nb) {
                $until = strtotime($nb['expiration'] . ' ' . $nb['time']) + $carry;
                $nb->expiration = date('Y-m-d', $until);
                $nb->time       = date('H:i:s', $until);
                $nb->save();
                $tx = ORM::for_table('tbl_transactions')->where('username', $customer['username'])->order_by_desc('id')->find_one();
                if ($tx) {
                    $tx->expiration = date('Y-m-d', $until);
                    $tx->time       = date('H:i:s', $until);
                    $tx->save();
                }
            }
        }
        if (!$ok) {
            ORM::get_db()->prepare(
                "UPDATE tbl_manual_payments SET status='pending', applied_at=NULL, applied_by=NULL, note=? WHERE id=?"
            )->execute(['recharge failed - check the plan and router', $row['id']]);
            return 'recharge failed';
        }
        if (function_exists('_log')) {
            _log('Payment ' . $row['trxid'] . ' (' . $label . ') applied to ' . $customer['username']
                . ': ' . $plan['name_plan'] . ' by ' . $by, 'User', $customer['id']);
        }
        return true;
    }
}
