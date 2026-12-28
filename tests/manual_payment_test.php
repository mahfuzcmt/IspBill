<?php
/**
 * Wallet SMS matching, on an in-memory database with the router stubbed out.
 * Run: php tests/manual_payment_test.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
chdir(dirname(__DIR__));
require 'system/orm.php';
require 'system/autoload/ManualPayment.php';

class Package
{
    public static $calls = [];
    public static function rechargeUser($customer, $router, $plan, $gateway, $channel)
    {
        self::$calls[] = [(int) $customer, (int) $plan, "$gateway - $channel"];
        return true;
    }
}

ORM::configure('sqlite::memory:');
$db = ORM::get_db();
$db->exec("CREATE TABLE tbl_customers (id INTEGER PRIMARY KEY, username, password, fullname, phonenumber, email, address, created_at)");
$db->exec("CREATE TABLE tbl_plans (id INTEGER PRIMARY KEY, name_plan, price, type, enabled, routers, validity, validity_unit)");
$db->exec("CREATE TABLE tbl_user_recharges (id INTEGER PRIMARY KEY, customer_id, username, plan_id, expiration, time, status, type, routers)");
$db->exec("CREATE TABLE tbl_transactions (id INTEGER PRIMARY KEY, username, expiration, time)");
$db->exec("CREATE TABLE tbl_manual_payments (id INTEGER PRIMARY KEY, trxid UNIQUE, provider, sms_from, sms_amount, sms_sender,
    sms_reference, sms_text, sms_at, customer_id, plan_id, claimed_at, claim_ip, status, applied_at, applied_by, note, created_at)");
$db->exec("INSERT INTO tbl_plans VALUES (1,'Home 10M','500','PPPOE','1','R1',1,'Months'), (2,'1-Day','10','Hotspot','1','R1',1,'Days')");
$db->exec("INSERT INTO tbl_customers VALUES (12,'milon','x','Milon','01711111111','','',''), (13,'01722222222','x','Hs','01722222222','','','')");
$db->exec("INSERT INTO tbl_user_recharges VALUES (1,12,'milon',1,'2020-01-01','00:00:00','off','PPPOE','R1')");

$failed = 0;
function check($name, $got, $want)
{
    global $failed;
    $ok = $got === $want;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ' got ' . var_export($got, true) . ' want ' . var_export($want, true)) . "\n";
}
function bkash($trx, $tk, $from, $ref = '')
{
    return "You have received Tk $tk.00 from $from. " . ($ref !== '' ? "Ref $ref. " : '') . "Fee Tk 0.00. Balance Tk 9,000.00. TrxID $trx at 28/12/2026 10:00";
}
function recharges()
{
    $c = Package::$calls;
    Package::$calls = [];
    return $c;
}

check('reference recharges', ManualPayment::ingestSms('bKash', bkash('REF0000001', 500, '01799999999', '12')), 'applied');
check('  once, right account', recharges(), [[12, 1, 'bKash - TrxID REF0000001']]);
check('resend is a duplicate', ManualPayment::ingestSms('bKash', bkash('REF0000001', 500, '01799999999', '12')), 'duplicate');
check('  no second recharge', recharges(), []);

check('sender number recharges', ManualPayment::ingestSms('NAGAD',
    "Money Received.\nAmount: Tk 500.00\nSender: 01711111111\nRef: N/A\nTxnID: SND00001\nBalance: Tk 900.00"), 'applied');
check('  right account', recharges(), [[12, 1, 'Nagad - TrxID SND00001']]);
check('hotspot amount picks plan', ManualPayment::ingestSms('16216',
    'Tk10.00 received from A/C:017222222228 Fee:Tk0 Your A/C Balance: Tk100 TxnId:5550001112 Date:28-DEC-26'), 'applied');
check('  right plan', recharges(), [[13, 2, 'Rocket - TrxID 5550001112']]);

check('short payment waits', ManualPayment::ingestSms('bKash', bkash('LOW0000001', 100, '01711111111')), 'stored');
check('unknown payer waits', ManualPayment::ingestSms('bKash', bkash('UNK0000001', 500, '01788888888')), 'stored');
check('outgoing money ignored', ManualPayment::ingestSms('bKash', 'Send Money Tk 500.00 to 01711111111 successful. TrxID OUT0000001'), 'ignored');
check('  no recharge', recharges(), []);

foreach (['+8801799999999', '01799999999', '', 'bKash1', 'my bkash'] as $n => $fake) {
    check("fake from \"$fake\" waits", ManualPayment::ingestSms($fake, bkash("FAKE00000$n", 500, '01711111111', '12')), 'stored');
}
check('  no recharge', recharges(), []);
$milon = ORM::for_table('tbl_customers')->find_one(12);
$plan = ORM::for_table('tbl_plans')->find_one(1);
check('claiming a fake waits', ManualPayment::claim($milon, $plan, 'bkash', 'FAKE000000', '1.1.1.1')['state'], 'pending');
check('  no recharge', recharges(), []);
check('real SMS replaces a fake', ManualPayment::ingestSms('bKash', bkash('FAKE000001', 500, '01711111111', '12')), 'applied');
check('  one recharge', count(recharges()), 1);
check('fake cannot replace a real one', ManualPayment::ingestSms('01799999999', bkash('UNK0000001', 5000, '01711111111', '12')), 'duplicate');
check('  amount kept', (float) ORM::for_table('tbl_manual_payments')->where('trxid', 'UNK0000001')->find_one()['sms_amount'], 500.0);
check('claim settles the unknown payer', ManualPayment::claim($milon, $plan, 'bkash', 'UNK0000001', '1.1.1.1')['state'], 'applied');

check('name masked', ManualPayment::mask(' Mahfuz  Ali '), 'Mah*** A***');
check('number masked', ManualPayment::mask('01712345678'), '017***');
check('Bangla name masked', ManualPayment::mask('মিলন'), 'মি***');
check('empty name', ManualPayment::mask(''), '');

echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit($failed ? 1 : 0);
