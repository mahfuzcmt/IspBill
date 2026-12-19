<?php

/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 **/

require('../config.php');
require('orm.php');

require_once 'autoload/PEAR2/Autoload.php';

ORM::configure("mysql:host=$db_host;dbname=$db_name");
ORM::configure('username', $db_user);
ORM::configure('password', $db_password);
ORM::configure('return_result_sets', true);
ORM::configure('logging', true);


include "autoload/Hookers.php";


//register all plugin
foreach (glob("system/plugin/*.php") as $filename) {
    include $filename;
}

// on some server, it getting error because of slash is backwards
function _autoloader($class)
{
    if (strpos($class, '_') !== false) {
        $class = str_replace('_', DIRECTORY_SEPARATOR, $class);
        if (file_exists('autoload' . DIRECTORY_SEPARATOR . $class . '.php')) {
            include 'autoload' . DIRECTORY_SEPARATOR . $class . '.php';
        } else {
            $class = str_replace("\\", DIRECTORY_SEPARATOR, $class);
            if (file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'autoload' . DIRECTORY_SEPARATOR . $class . '.php'))
                include __DIR__ . DIRECTORY_SEPARATOR . 'autoload' . DIRECTORY_SEPARATOR . $class . '.php';
        }
    } else {
        if (file_exists('autoload' . DIRECTORY_SEPARATOR . $class . '.php')) {
            include 'autoload' . DIRECTORY_SEPARATOR . $class . '.php';
        } else {
            $class = str_replace("\\", DIRECTORY_SEPARATOR, $class);
            if (file_exists(__DIR__ . DIRECTORY_SEPARATOR . 'autoload' . DIRECTORY_SEPARATOR . $class . '.php'))
                include __DIR__ . DIRECTORY_SEPARATOR . 'autoload' . DIRECTORY_SEPARATOR . $class . '.php';
        }
    }
}

spl_autoload_register('_autoloader');

$result = ORM::for_table('tbl_appconfig')->find_many();
foreach ($result as $value) {
    $config[$value['setting']] = $value['value'];
}
date_default_timezone_set($config['timezone']);

$textExpired = $config['user_notification_expired_text'];

$d = ORM::for_table('tbl_user_recharges')->where('status', 'on')->find_many();

run_hook('cronjob'); #HOOK

foreach ($d as $ds) {
    if ($ds['type'] == 'Hotspot') {
        $date_now = strtotime(date("Y-m-d H:i:s"));
        $expiration = strtotime($ds['expiration'] . ' ' . $ds['time']);
        echo $ds['expiration'] . " : " . $ds['username'];
        if ($date_now >= $expiration) {
            echo " : EXPIRED \r\n";
            $u = ORM::for_table('tbl_user_recharges')->where('id', $ds['id'])->find_one();
            $c = ORM::for_table('tbl_customers')->where('id', $ds['customer_id'])->find_one();
            $m = ORM::for_table('tbl_routers')->where('name', $ds['routers'])->find_one();

            if (!$_c['radius_mode']) {
                $client = Mikrotik::tryClient($m['ip_address'], $m['username'], $m['password']);
                if ($client) {
                    try { Mikrotik::setHotspotLimitUptime($client, $c['username']); } catch (Throwable $e) { echo "  ROUTER push failed: " . $e->getMessage() . "\r\n"; }
                    try { Mikrotik::removeHotspotActiveUser($client, $c['username']); } catch (Throwable $e) {}
                } else {
                    // Leave the recharge active and send nothing: the next hourly run retries.
                    // Marking it off here lost the expiry for good (2026-10-17/19, tunnel down).
                    echo "  ROUTER unreachable, hotspot expiry not pushed, will retry next run\r\n";
                    continue;
                }
                try { Message::sendExpiredNotification($c['phonenumber'], $c['fullname'], $u['namebp'], $textExpired, $config['user_notification_expired']); } catch (Throwable $e) {}
            }
            //update database user dengan status off
            $u->status = 'off';
            $u->save();
        } else echo " : ACTIVE \r\n";
    } else {
        $date_now = strtotime(date("Y-m-d H:i:s"));
        $expiration = strtotime($ds['expiration'] . ' ' . $ds['time']);
        echo $ds['expiration'] . " : " . $ds['username'];
        if ($date_now >= $expiration) {
            echo " : EXPIRED \r\n";
            $u = ORM::for_table('tbl_user_recharges')->where('id', $ds['id'])->find_one();
            $c = ORM::for_table('tbl_customers')->where('id', $ds['customer_id'])->find_one();
            $m = ORM::for_table('tbl_routers')->where('name', $ds['routers'])->find_one();

            if (empty($config['radius_mode'])) {
                $client = Mikrotik::tryClient($m['ip_address'], $m['username'], $m['password']);
                if (!$client) {
                    // Leave the recharge active and send nothing: the next hourly run retries.
                    // Marking it off here lost the suspension and SMS for good (2026-10-17/19, tunnel down).
                    echo "  ROUTER unreachable, suspension not pushed for " . $c['username'] . ", will retry next run\r\n";
                    continue;
                } else try {
                    // NetPulse: move expired PPPoE users to the "Suspended" profile rather
                    // than disabling the secret. The Suspended profile adds the client's IP
                    // to address-list "expired-users", and a firewall NAT rule redirects
                    // HTTP traffic from that list to /notice/<username> so the customer
                    // sees a clear Bengali notice + payment info.
                    try { Mikrotik::setPpoeUserProfile($client, $c['username'], 'Suspended'); } catch (Throwable $e) {}
                    try { Mikrotik::removePpoeActive($client, $c['username']); } catch (Throwable $e) {}
                    // Send the existing PHPNuxBill SMS notification (NetPulse SMS templates
                    // are handled separately by the SmsSender helper; this preserves the
                    // upstream behaviour for backwards compat).
                    try {
                        Message::sendExpiredNotification(
                            $c['phonenumber'], $c['fullname'], $u['namebp'],
                            $textExpired, $config['user_notification_expired']
                        );
                    } catch (Throwable $e) {}
                    // Best-effort NetPulse SMS using our own templated sender
                    if (class_exists('SmsSender')) {
                        try {
                            SmsSender::sendTemplate($c['phonenumber'], 'sms_template_expiry', [
                                'company'    => isset($config['CompanyName']) ? $config['CompanyName'] : 'NetPulse',
                                'fullname'   => $c['fullname'],
                                'username'   => $c['username'],
                                'plan'       => $u['namebp'],
                                'expiration' => $u['expiration'],
                            ]);
                        } catch (Throwable $e) {}
                    }
                } catch (Throwable $e) {
                    echo "  ROUTER push failed: " . $e->getMessage() . "\r\n";
                }
            }

            $u->status = 'off';
            $u->save();
        } else echo " : ACTIVE \r\n";
    }
}

// ---------------------------------------------------------------------------
// Renewal reminder: one short Bangla SMS to each active PPPoE customer when the
// plan has at most N days left (default 3), so they can pay before the line is
// suspended. Sent once per expiry date, between 09:00 and 20:59 only. It names
// the customer ID, which is what they put in the wallet's Reference field.
//   sms_reminder_days      0 turns it off (default 3)
//   sms_template_reminder  optional own wording; placeholders {expiration}
//                          {price} {pay_number} {customer_id} {company} {brand}
//                          {fullname}. Keep it within 70 characters = one SMS.
// Honours the SMS master switch (SmsSender refuses to send when it is off).
// CRON_REMINDER_DRY=1 prints what would be sent and sends nothing.
// ---------------------------------------------------------------------------
$remindDays = isset($config['sms_reminder_days']) ? (int) $config['sms_reminder_days'] : 3;
$remindDry  = (bool) getenv('CRON_REMINDER_DRY');
$remindHour = (int) date('G');
if ($remindDays > 0 && class_exists('SmsSender') && ($remindDry || ($remindHour >= 9 && $remindHour <= 20))) {
    try {
        $db = ORM::get_db();
        $db->exec("CREATE TABLE IF NOT EXISTS `tbl_sms_reminders` (
            `recharge_id` INT NOT NULL,
            `expiration` DATE NOT NULL,
            `sent_at` DATETIME NOT NULL,
            `phone` VARCHAR(20) DEFAULT NULL,
            PRIMARY KEY (`recharge_id`, `expiration`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $already = $db->prepare("SELECT 1 FROM tbl_sms_reminders WHERE recharge_id = ? AND expiration = ?");
        $mark    = $db->prepare("INSERT IGNORE INTO tbl_sms_reminders (recharge_id, expiration, sent_at, phone) VALUES (?, ?, ?, ?)");

        // Bangla is sent as Unicode: one SMS holds 70 characters. The wordings
        // are tried longest first and the first that fits in one SMS is used.
        $tpls = !empty($config['sms_template_reminder']) ? [$config['sms_template_reminder']] : [
            "{brand} নেট মেয়াদ শেষ {expiration}। বিল {price} টাকা বিকাশ/নগদ {pay_number} Ref {customer_id}",
            "নেট মেয়াদ শেষ {expiration}। বিল {price} টাকা বিকাশ/নগদ {pay_number} Ref {customer_id}",
            "মেয়াদ শেষ {expiration}। বিল {price} টাকা বিকাশ {pay_number} Ref {customer_id}",
        ];
        $payNumber = !empty($config['expiry_pay_number']) ? $config['expiry_pay_number'] : '01975585960';
        if (class_exists('ManualPayment')) {
            $pm = ManualPayment::methods($config);
            $payNumber = $pm[0]['number'];
        }

        $nowTs = time();
        foreach (ORM::for_table('tbl_user_recharges')->where('status', 'on')->find_many() as $r) {
            if (stripos((string) $r['type'], 'PPP') !== 0) continue;
            $left = strtotime($r['expiration'] . ' ' . $r['time']) - $nowTs;
            if ($left <= 0 || $left > $remindDays * 86400) continue;
            $already->execute([$r['id'], $r['expiration']]);
            if ($already->fetchColumn()) continue;

            $c = ORM::for_table('tbl_customers')->find_one($r['customer_id']);
            if (!$c || !preg_match('/^01[3-9]\d{8}$/', (string) $c['phonenumber'])) {
                echo "  REMINDER skipped (no valid phone): " . $r['username'] . "\r\n";
                continue;
            }
            $p = ORM::for_table('tbl_plans')->find_one($r['plan_id']);
            $company = isset($config['CompanyName']) ? trim($config['CompanyName']) : '';
            $vars = [
                'expiration'  => date('d/m', strtotime($r['expiration'])),
                'price'       => $p ? $p['price'] : '',
                'pay_number'  => $payNumber,
                'customer_id' => $c['id'],
                'company'     => $company,
                'brand'       => strtok($company, ' '),
                'fullname'    => $c['fullname'],
            ];
            $text = '';
            foreach ($tpls as $tpl) {
                $text = trim(SmsSender::render($tpl, $vars));
                if (strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2 <= 70) break;
            }
            if ($remindDry) {
                echo "  REMINDER (dry) to " . $c['phonenumber'] . " [" . mb_strlen($text) . " chars]: $text\r\n";
                continue;
            }
            $res = SmsSender::send($c['phonenumber'], $text);
            if ($res['ok']) {
                $mark->execute([$r['id'], $r['expiration'], date('Y-m-d H:i:s'), $c['phonenumber']]);
                echo "  REMINDER sent: " . $r['username'] . " (" . $c['phonenumber'] . ")\r\n";
            } else {
                // Not marked, so the next hourly run tries again.
                echo "  REMINDER failed for " . $r['username'] . ": " . $res['error'] . "\r\n";
            }
        }
    } catch (Throwable $e) {
        echo "  REMINDER error: " . $e->getMessage() . "\r\n";
    }
}
