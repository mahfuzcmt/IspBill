<?php
/**
 * API Controller for Hotspot Integration
 * Handles registration and other API calls from hotspot portal
 */

// Allow CORS for hotspot requests
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Needed for the PEAR2 RouterOS client used by Mikrotik:: helpers; this is
// not registered globally, so each controller that talks to Mikrotik loads it.
require_once 'system/autoload/PEAR2/Autoload.php';

$action = $routes['1'];

switch ($action) {
    case 'hotspot-register':
        hotspot_register();
        break;

    case 'hotspot-trial':
        hotspot_trial();
        break;

    case 'hotspot-trial-info':
        hotspot_trial_info();
        break;

    case 'hotspot-notice':
        hotspot_notice();
        break;

    case 'hotspot-voucher':
        hotspot_voucher();
        break;

    case 'payment-sms':
        payment_sms();
        break;

    default:
        json_response(false, 'Invalid API endpoint');
}

/**
 * Return the configured free-trial duration so the captive portal (login.html,
 * served statically by the router) can show it without being re-uploaded each
 * time the admin changes it. Best-effort: the portal falls back to its static
 * default if this endpoint is unreachable.
 */
function hotspot_trial_info() {
    global $config;
    $min = (int) ($config['hotspot_trial_duration_minutes'] ?? 60);
    if ($min < 1) $min = 60;

    // Bengali label to match the portal copy: whole hours -> "X ঘন্টা", else "X মিনিট".
    $toBn = function ($n) {
        return strtr((string) $n, [
            '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪',
            '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯',
        ]);
    };
    $label = ($min % 60 === 0) ? ($toBn($min / 60) . ' ঘন্টা') : ($toBn($min) . ' মিনিট');

    // Also what the "recharge" card on the portal shows, so prices and pay-to
    // numbers follow the admin settings without re-uploading the page.
    $units = ['Mins' => 'মিনিট', 'Hrs' => 'ঘন্টা', 'Days' => 'দিন', 'Months' => 'মাস'];
    $plans = [];
    foreach (ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->find_many() as $p) {
        if ((float) $p['price'] <= 0) continue;
        $plans[] = [
            'amount' => (float) $p['price'],
            'price'  => $toBn($p['price']) . ' টাকা',
            'label'  => $toBn($p['validity']) . ' ' . ($units[$p['validity_unit']] ?? 'দিন'),
        ];
    }
    usort($plans, function ($a, $b) { return $a['amount'] <=> $b['amount']; });
    $methods = [];
    $custom  = false;
    foreach (ManualPayment::methods($config) as $m) {
        $methods[] = ['label' => $m['label'], 'number' => $m['number']];
        if (!empty($config['pay_number_' . $m['key']])) $custom = true;
    }

    json_response(true, $label, [
        'minutes' => $min,
        'label'   => $label,
        'enabled' => (($config['hotspot_trial_enabled'] ?? '1') === '1'),
        'plans'   => $plans,
        'methods' => $methods,
        // false = no wallet numbers entered yet; the single legacy number is shown
        'methods_named' => $custom,
    ]);
}

/**
 * Per-device notice for the captive portal. login.html passes the client MAC
 * (substituted by the router); if an enabled notice exists for it, the message
 * is returned and shown at the top of the login page. Every hit is counted so
 * the admin can tell whether the device has actually seen it.
 */
function hotspot_notice() {
    $mac = strtoupper(str_replace('-', ':', trim($_REQUEST['mac'] ?? '')));
    if (!preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
        json_response(false, '');
        return;
    }
    try {
        $n = ORM::for_table('tbl_hotspot_notices')->where('mac', $mac)->where('enabled', 1)->find_one();
        if (!$n) {
            json_response(false, '');
            return;
        }
        $n->seen_count   = (int) $n['seen_count'] + 1;
        $n->last_seen_at = date('Y-m-d H:i:s');
        $n->save();
        json_response(true, (string) $n['message']);
    } catch (Throwable $e) {
        json_response(false, '');
    }
}

/**
 * Wallet SMS forwarded from the owner's phone. Protected by the secret token
 * in the address (Payments page). Accepts form fields or a JSON body; the SMS
 * text may arrive as message / text / body / msg and the sender as from /
 * sender / number, since forwarder apps name them differently.
 */
function payment_sms() {
    global $config;
    $in = $_POST + $_GET;
    $json = json_decode((string) file_get_contents('php://input'), true);
    if (is_array($json)) {
        $in += $json;
    }
    $token = (string) ($in['token'] ?? '');
    if (empty($config['payment_sms_token']) || !hash_equals((string) $config['payment_sms_token'], $token)) {
        http_response_code(403);
        json_response(false, 'forbidden');
    }
    $text = '';
    foreach (['message', 'text', 'body', 'msg', 'content'] as $k) {
        if (!empty($in[$k]) && is_string($in[$k])) { $text = $in[$k]; break; }
    }
    $from = '';
    foreach (['from', 'sender', 'number', 'address'] as $k) {
        if (!empty($in[$k]) && is_string($in[$k])) { $from = $in[$k]; break; }
    }
    try {
        $state = ManualPayment::ingestSms($from, $text);
    } catch (Throwable $e) {
        _log('Payment SMS error: ' . $e->getMessage());
        http_response_code(500);
        json_response(false, 'error');
    }
    json_response(true, $state);
}

/**
 * Redeem a voucher onto a registered mobile number from the captive portal.
 * The plan is attached to the customer's account (so the number appears as a
 * hotspot customer and the customer signs in with number + password) instead
 * of the code becoming an anonymous login. No password is returned: the portal
 * sends the customer to the sign-in form.
 */
function hotspot_voucher() {
    $phone = trim($_POST['phone'] ?? '');
    $code  = strtoupper(preg_replace('/\s+/', '', (string) ($_POST['code'] ?? '')));

    if (!preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
        json_response(false, 'সঠিক মোবাইল নম্বর দিন');
    }
    if (!preg_match('/^[A-Z0-9]{4,55}$/', $code)) {
        json_response(false, 'ভাউচার কোড সঠিক নয়');
    }

    $c = ORM::for_table('tbl_customers')->where('username', $phone)->find_one();
    if (!$c) {
        json_response(false, 'এই নম্বরটি রেজিস্টার করা নেই। আগে রেজিস্টার ট্যাব থেকে রেজিস্টার করুন।', ['reason' => 'not_registered']);
    }
    $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $c['id'])->find_one();
    if ($b && $b['type'] !== 'Hotspot') {
        json_response(false, 'এই নম্বরে ভাউচার যুক্ত করা যাবে না। অফিসে যোগাযোগ করুন।');
    }

    $v = ORM::for_table('tbl_voucher')->where('code', $code)->where('type', 'Hotspot')->find_one();
    if (!$v) {
        json_response(false, 'ভাউচার কোড সঠিক নয়');
    }
    $plan = ORM::for_table('tbl_plans')->find_one($v['id_plan']);
    if (!$plan) {
        json_response(false, 'ভাউচারটি ব্যবহার করা যাচ্ছে না। অফিসে যোগাযোগ করুন।');
    }

    try {
        // Claim the voucher atomically so two requests can't both redeem it.
        $claim = ORM::get_db()->prepare(
            "UPDATE tbl_voucher SET status = '1', `user` = ? WHERE id = ? AND status = '0' AND first_used_at IS NULL"
        );
        $claim->execute([$phone, $v['id']]);
        if ($claim->rowCount() !== 1) {
            json_response(false, 'এই ভাউচারটি আগেই ব্যবহার করা হয়েছে');
        }

        $err = Package::attachHotspotVoucher($c, $v, $plan);
        if ($err !== null) {
            // Router could not be updated: give the voucher back, nothing was saved.
            ORM::get_db()->prepare("UPDATE tbl_voucher SET status = '0', `user` = '0' WHERE id = ?")->execute([$v['id']]);
            _log("Hotspot voucher $code for $phone NOT applied: $err");
            json_response(false, 'সার্ভার সমস্যা, একটু পরে আবার চেষ্টা করুন');
        }
        _log("Hotspot voucher $code applied to $phone ({$plan['name_plan']}) from the portal", 'User', $c['id']);
        json_response(true, 'ভাউচার আপনার নম্বরে যুক্ত হয়েছে। এখন মোবাইল নম্বর ও পাসওয়ার্ড দিয়ে সাইন ইন করুন।', ['plan' => $plan['name_plan']]);
    } catch (Throwable $e) {
        _log("Hotspot voucher error ($code, $phone): " . $e->getMessage());
        json_response(false, 'সার্ভার সমস্যা, একটু পরে আবার চেষ্টা করুন');
    }
}

/**
 * Record a free-trial start (name + mobile) before the captive portal hands
 * off to the Mikrotik native trial login. One row per trial session; repeated
 * clicks within the same 1-hour trial window reuse the open row so the
 * per-number "times used" count reflects real trial sessions, not button taps.
 * Per-session bandwidth + end time are filled in later by the cron sweep
 * (system/hotspot-voucher-expiry.php) which matches the active trial session
 * to this row by MAC address.
 */
function hotspot_trial() {
    $phone = trim($_POST['phone'] ?? '');
    $name  = trim($_POST['name'] ?? '');
    $mac   = strtoupper(trim($_POST['mac'] ?? ''));
    $ip    = trim($_POST['ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));

    if (!preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
        json_response(false, 'সঠিক মোবাইল নম্বর দিন');
        return;
    }
    if (mb_strlen($name) < 3) {
        json_response(false, 'আপনার নাম দিন');
        return;
    }
    // Normalise MAC (accept AA:BB:.. or AA-BB-..); blank if not a valid MAC.
    $mac = str_replace('-', ':', $mac);
    if (!preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
        $mac = '';
    }

    global $config;
    $trialMin = (int) ($config['hotspot_trial_duration_minutes'] ?? 60);
    if ($trialMin < 1) $trialMin = 60;

    try {
        // Reuse the current open trial row for this MAC if it started within the
        // trial window — avoids double-counting rapid re-submits/relogins.
        $open = null;
        if ($mac !== '') {
            $open = ORM::for_table('tbl_hotspot_trials')
                ->where('mac', $mac)
                ->where_null('ended_at')
                ->where_gt('started_at', date('Y-m-d H:i:s', strtotime("-{$trialMin} minutes")))
                ->order_by_desc('id')
                ->find_one();
        }

        if (!$open) {
            $t = ORM::for_table('tbl_hotspot_trials')->create();
            $t->name       = $name;
            $t->phone      = $phone;
            $t->mac        = $mac ?: null;
            $t->ip         = $ip ?: null;
            $t->started_at = date('Y-m-d H:i:s');
            $t->save();
            _log("Hotspot Trial: {$phone} ({$name}) started trial, MAC {$mac}");
        } else {
            // Keep the latest name/phone in case they changed it.
            $open->name  = $name;
            $open->phone = $phone;
            if ($ip) $open->ip = $ip;
            $open->save();
        }

        json_response(true, 'ট্রায়াল শুরু হচ্ছে...');
    } catch (Exception $e) {
        _log("Hotspot Trial Error: " . $e->getMessage());
        // Never block the trial on a logging failure — let the portal proceed.
        json_response(true, 'ট্রায়াল শুরু হচ্ছে...');
    }
}

/**
 * Handle hotspot user registration
 */
function hotspot_register() {
    // Get POST data
    $phone = trim($_POST['phone'] ?? '');
    $name = trim($_POST['name'] ?? '');
    // Device MAC auto-filled from the captive portal ($(mac)); locked there so it
    // can't be faked. Kept only if it looks like a real MAC.
    $mac = trim($_POST['mac'] ?? '');
    if (!preg_match('/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/', $mac)) {
        $mac = '';
    }

    // Validate phone number (11 digits starting with 01)
    if (!preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
        json_response(false, 'সঠিক মোবাইল নম্বর দিন');
        return;
    }

    // Validate name
    if (strlen($name) < 3) {
        json_response(false, 'আপনার নাম দিন');
        return;
    }

    // Check if user already exists
    $existing = ORM::for_table('tbl_customers')
        ->where('username', $phone)
        ->find_one();

    if ($existing) {
        json_response(false, 'এই নম্বর দিয়ে আগেই রেজিস্টার করা হয়েছে। সাইন ইন করুন।');
        return;
    }

    // Also check by phone number field
    $existingPhone = ORM::for_table('tbl_customers')
        ->where('phonenumber', $phone)
        ->find_one();

    if ($existingPhone) {
        json_response(false, 'এই নম্বর দিয়ে আগেই রেজিস্টার করা হয়েছে। সাইন ইন করুন।');
        return;
    }

    // Generate password from last 6 digits
    $password = substr($phone, -6);

    try {
        // Create the billing customer account ONLY. Internet access is NOT
        // granted at registration — no Mikrotik hotspot user is created here.
        // Access is provisioned exclusively when the customer redeems a valid
        // voucher (voucher/activation-post) or is recharged (Package::recharge),
        // which creates the hotspot user with the paid plan's profile + limits.
        // This closes the "register = free internet" business loss.
        $customer = ORM::for_table('tbl_customers')->create();
        $customer->username = $phone;
        $customer->password = $password;
        $customer->fullname = $name;
        $customer->phonenumber = $phone;
        $customer->email = $phone . '@hotspot.local';
        $customer->address = 'Hotspot Registration' . ($mac !== '' ? ' · MAC ' . $mac : '');
        $customer->created_at = date('Y-m-d H:i:s');
        $customer->save();

        // Log the registration
        _log("Hotspot Registration: {$phone} ({$name}) registered (no access until a voucher is redeemed)");

        json_response(true, 'রেজিস্ট্রেশন সফল! ইন্টারনেট চালু করতে একটি ভাউচার রিডিম করুন। আপনার পাসওয়ার্ড: ' . $password);

    } catch (Exception $e) {
        _log("Hotspot Registration Error: " . $e->getMessage());
        json_response(false, 'সার্ভার সমস্যা, আবার চেষ্টা করুন');
    }
}

/**
 * Send JSON response
 */
function json_response($success, $message, $data = []) {
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
