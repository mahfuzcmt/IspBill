<?php
/**
 * Public payment page: how to pay to the wallet numbers, and the TrxID form.
 *   pay            - ask for the customer ID
 *   pay/<id>       - page for that customer (number, login name or mobile)
 *   pay/submit     - POST: record the TrxID claim
 *
 * No login: it must work for a suspended customer, who can only reach the
 * notice server. So every link here is relative, never APP_URL.
 */
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

// Recharging a PPPoE account talks to the router through the PEAR2 client.
require_once 'system/autoload/PEAR2/Autoload.php';

$action = isset($routes['1']) ? (string) $routes['1'] : '';
$result = null;   // ['type' => ok|pending|error, 'text' => ..]
$ref    = '';

$errors = [
    'bad_trxid'        => 'TrxID সঠিক নয়। পেমেন্টের SMS থেকে TrxID হুবহু লিখুন।',
    'used'             => 'এই TrxID দিয়ে আগেই রিচার্জ করা হয়েছে।',
    'claimed_by_other' => 'এই TrxID অন্য একটি আইডির জন্য জমা দেওয়া হয়েছে। অফিসে যোগাযোগ করুন।',
    'rejected'         => 'এই TrxID গ্রহণ করা হয়নি। অফিসে যোগাযোগ করুন।',
];

if ($action === 'submit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $ref      = trim((string) _post('customer'));
    $provider = strtolower(trim((string) _post('provider')));
    $trxid    = (string) _post('trxid');
    $ip       = isset($_SERVER['HTTP_X_REAL_IP']) ? $_SERVER['HTTP_X_REAL_IP'] : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');

    $customer = ManualPayment::findCustomer($ref);
    if (!$customer) {
        $result = ['type' => 'error', 'text' => 'এই আইডি পাওয়া যায়নি। আপনার কাস্টমার আইডি বা মোবাইল নম্বর ঠিক করে লিখুন।'];
    } else {
        // Renew the current plan; an account without one picks a hotspot plan.
        $plan = ManualPayment::planFor($customer);
        if (!$plan) {
            $plan = ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->find_one((int) _post('plan'));
        }
        // Light flood guard: a handful of claims per address per 10 minutes.
        $recent = ORM::for_table('tbl_manual_payments')
            ->where('claim_ip', $ip)
            ->where_gt('claimed_at', date('Y-m-d H:i:s', time() - 600))
            ->count();
        if (!$plan) {
            $result = ['type' => 'error', 'text' => 'একটি প্যাকেজ নির্বাচন করুন।'];
        } elseif ($recent >= 6) {
            $result = ['type' => 'error', 'text' => 'অনেকবার চেষ্টা করা হয়েছে। কিছুক্ষণ পরে আবার চেষ্টা করুন।'];
        } else {
            $res = ManualPayment::claim($customer, $plan, $provider, $trxid, $ip);
            if (!$res['ok']) {
                $result = ['type' => 'error', 'text' => isset($errors[$res['error']]) ? $errors[$res['error']] : 'জমা দেওয়া যায়নি।'];
            } elseif ($res['state'] === 'applied') {
                $result = ['type' => 'ok', 'text' => 'পেমেন্ট পাওয়া গেছে। আপনার ইন্টারনেট চালু করা হয়েছে — এক মিনিটের মধ্যে সংযোগ ফিরে আসবে।'];
            } else {
                $result = ['type' => 'pending', 'text' => 'আপনার TrxID জমা হয়েছে। পেমেন্ট যাচাই হলেই ইন্টারনেট চালু হবে। বেশি দেরি হলে কল করুন।'];
            }
        }
    }
} elseif ($action !== '' && $action !== 'submit') {
    $ref = $action;
} elseif (isset($_GET['id'])) {
    $ref = trim((string) $_GET['id']);
}

$customer = $ref !== '' ? ManualPayment::findCustomer($ref) : null;
$plan     = $customer ? ManualPayment::planFor($customer) : null;
$recharge = $customer ? ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->order_by_desc('id')->find_one() : null;

$ui->assign('result', $result);
$ui->assign('ref', $ref);
$ui->assign('customer', $customer);
$ui->assign('shown_name', $customer ? ManualPayment::mask($customer['fullname']) : '');
$ui->assign('shown_user', $customer ? ManualPayment::mask($customer['username']) : '');
$ui->assign('plan', $plan);
$ui->assign('recharge', $recharge);
$ui->assign('not_found', ($ref !== '' && !$customer && !$result));
$ui->assign('plans', (!$customer || $plan) ? [] : ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->find_many());
// Hotspot price list, for anyone who is not a PPPoE subscriber.
$hotspotPrices = [];
if (!$recharge || $recharge['type'] === 'Hotspot') {
    foreach (ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->order_by_asc('validity')->find_many() as $hp) {
        if ((float) $hp['price'] > 0) {
            $hotspotPrices[] = ['price' => $hp['price'], 'name_plan' => $hp['name_plan']];
        }
    }
}
$ui->assign('hotspot_prices', $hotspotPrices);
$ui->assign('methods', ManualPayment::methods($config));
$ui->assign('providers', ManualPayment::$providers);
$ui->assign('support_number', !empty($config['expiry_support_number']) ? $config['expiry_support_number'] : '01975585960');
$ui->assign('company', isset($config['CompanyName']) ? $config['CompanyName'] : 'NetPulse');
$ui->display('pay.tpl');
exit;
