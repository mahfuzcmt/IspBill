<?php

/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 * @copyright	Copyright (C) 2014-2015 PHP Mikrotik Billing
 * @license		GNU General Public License version 2 or later; see LICENSE.txt

 **/
_admin();
$ui->assign('_title', $_L['Recharge_Account']);
$ui->assign('_system_menu', 'prepaid');

$action = $routes['1'];
$admin = Admin::_info();
$ui->assign('_admin', $admin);

if ($admin['user_type'] != 'Admin' and $admin['user_type'] != 'Sales') {
    r2(U . "dashboard", 'e', $_L['Do_Not_Access']);
}

use PEAR2\Net\RouterOS;

require_once 'system/autoload/PEAR2/Autoload.php';

/**
 * Reconcile Hotspot voucher status from Mikrotik.
 *
 * Vouchers redeemed at the captive portal are consumed on the router directly
 * and never pass through the billing flow, so tbl_voucher.status can stay '0'
 * ("Not Use") even though the code is spent. This reads each router's hotspot
 * user counters (uptime / bytes) and marks spent vouchers as used so they show
 * correctly in the list AND drop out of the print list.
 */
if (!function_exists('prepaid_sync_voucher_status')) {
    function prepaid_sync_voucher_status($config)
    {
        if (!empty($config['radius_mode'])) {
            return;
        }
        $pending = ORM::for_table('tbl_voucher')
            ->where('type', 'Hotspot')
            ->where('status', '0')
            ->find_many();
        if (!$pending) {
            return;
        }
        // Group pending vouchers by router selector so each router is queried
        // only once.
        $byRouter = [];
        foreach ($pending as $vch) {
            $byRouter[(string) $vch->routers][(string) $vch->code] = $vch;
        }
        foreach ($byRouter as $selector => $codeMap) {
            $mt = Mikrotik::info($selector);
            if (!$mt || empty($mt['ip_address'])) {
                continue;
            }
            $client = Mikrotik::tryClient($mt['ip_address'], $mt['username'], $mt['password']);
            if (!$client) {
                continue;
            }
            try {
                $usedNames = Mikrotik::getUsedHotspotUsers($client);
            } catch (Throwable $e) {
                continue;
            }
            foreach ($codeMap as $code => $vch) {
                if (isset($usedNames[$code])) {
                    $vch->status = '1';
                    // Portal redemptions log in with the code as the username,
                    // so stamp the code into the user column (shown under
                    // "Customers") unless already set.
                    if ($vch->user === null || $vch->user === '' || $vch->user === '0') {
                        $vch->user = $code;
                    }
                    $vch->save();
                }
            }
        }
    }
}

/**
 * Expiry timestamp for a plan's validity, counted from $baseTs (default now).
 */
if (!function_exists('prepaid_plan_expiry_ts')) {
    function prepaid_plan_expiry_ts($plan, $baseTs = null)
    {
        $baseTs = $baseTs ?: time();
        $n = max(1, (int) $plan['validity']);
        switch ($plan['validity_unit']) {
            case 'Months': return strtotime("+$n month", $baseTs);
            case 'Hrs':    return strtotime("+$n hour", $baseTs);
            case 'Mins':   return strtotime("+$n minute", $baseTs);
            default:       return strtotime("+$n day", $baseTs);
        }
    }
}

/**
 * Parse an admin-entered expiry (<input type="datetime-local">, "Y-m-dTH:i").
 * Returns a future timestamp, or 0 if empty / unparseable / not in the future.
 */
if (!function_exists('prepaid_parse_expiry')) {
    function prepaid_parse_expiry($value)
    {
        $value = trim(str_replace('T', ' ', (string) $value));
        if ($value === '') {
            return 0;
        }
        $ts = strtotime($value);
        return ($ts && $ts > time()) ? $ts : 0;
    }
}

/**
 * Put a hotspot customer on a paid plan until $expiryTs: provision the router
 * user first (so a router failure never records access that doesn't exist),
 * then write the active-plan row and, optionally, the sale transaction.
 *
 * @return string|null router error (nothing saved), or null on success
 */
if (!function_exists('prepaid_activate_hotspot')) {
    function prepaid_activate_hotspot($customer, $plan, $routerName, $method, $expiryTs, $recordSale, $keepRouterUser = false)
    {
        global $config;
        if (empty($config['radius_mode'])) {
            $err = Mikrotik::provisionHotspotUser(
                Mikrotik::info($routerName), $plan,
                ['username' => $customer['username'], 'password' => $customer['password']],
                $keepRouterUser
            );
            if ($err !== null) {
                return $err;
            }
        }

        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->find_one();
        if (!$b) {
            $b = ORM::for_table('tbl_user_recharges')->create();
            $b->recharged_on = date('Y-m-d');
        }
        if ($recordSale) {
            $b->recharged_on = date('Y-m-d');
        }
        $b->customer_id = $customer['id'];
        $b->username    = $customer['username'];
        $b->plan_id     = $plan['id'];
        $b->namebp      = $plan['name_plan'];
        $b->expiration  = date('Y-m-d', $expiryTs);
        $b->time        = date('H:i:s', $expiryTs);
        $b->status      = 'on';
        $b->method      = $method;
        $b->routers     = $routerName;
        $b->type        = 'Hotspot';
        $b->save();

        if ($recordSale) {
            $t = ORM::for_table('tbl_transactions')->create();
            $t->invoice      = 'INV-' . _raid(5);
            $t->username     = $customer['username'];
            $t->plan_name    = $plan['name_plan'];
            $t->price        = $plan['price'];
            $t->recharged_on = date('Y-m-d');
            $t->expiration   = date('Y-m-d', $expiryTs);
            $t->time         = date('H:i:s', $expiryTs);
            $t->method       = $method;
            $t->routers      = $routerName;
            $t->type         = 'Hotspot';
            $t->save();
        }
        return null;
    }
}

/**
 * A voucher redeemed onto a customer account must stop working as a
 * stand-alone captive-portal login, or the same code buys access twice.
 */
if (!function_exists('prepaid_retire_voucher_login')) {
    function prepaid_retire_voucher_login($voucher)
    {
        global $config;
        if ($voucher['type'] !== 'Hotspot' || !empty($config['radius_mode'])) {
            return;
        }
        $mt = Mikrotik::info($voucher['routers']);
        if (!$mt) {
            return;
        }
        $client = Mikrotik::tryClient($mt['ip_address'], $mt['username'], $mt['password']);
        if ($client) {
            try { Mikrotik::removeHotspotActiveUser($client, $voucher['code']); } catch (Throwable $e) {}
            try { Mikrotik::removeHotspotUser($client, $voucher['code']); } catch (Throwable $e) {}
        }
    }
}

/**
 * Trial user (by mobile number) -> the billing account + active plan, if any.
 * Matches the account the captive-portal registration would have created
 * (username = phone), falling back to the phone-number field.
 */
if (!function_exists('prepaid_trial_account')) {
    function prepaid_trial_account($phone)
    {
        $c = ORM::for_table('tbl_customers')->where('username', $phone)->find_one();
        if (!$c) {
            $c = ORM::for_table('tbl_customers')->where('phonenumber', $phone)->find_one();
        }
        $b = $c ? ORM::for_table('tbl_user_recharges')->where('customer_id', $c['id'])->find_one() : null;
        return [$c ?: null, $b ?: null];
    }
}

switch ($action) {
    case 'list':
        $ui->assign('xfooter', '<script type="text/javascript" src="ui/lib/c/prepaid.js"></script>');

        $username = _post('username');
        if ($username != '') {
            $paginator = Paginator::bootstrap('tbl_user_recharges', 'username', '%' . $username . '%');
            $d = ORM::for_table('tbl_user_recharges')->where_like('username', '%' . $username . '%')->offset($paginator['startpoint'])->limit($paginator['limit'])->order_by_desc('id')->find_many();
        } else {
            $paginator = Paginator::bootstrap('tbl_user_recharges');
            $d = ORM::for_table('tbl_user_recharges')->offset($paginator['startpoint'])->limit($paginator['limit'])->order_by_desc('id')->find_many();
        }

        $ui->assign('d', $d);
        $ui->assign('cari', $username);
        $ui->assign('paginator', $paginator);
        run_hook('view_list_billing'); #HOOK
        $ui->display('prepaid.tpl');
        break;

    case 'recharge':
        $c = ORM::for_table('tbl_customers')->find_many();
        $ui->assign('c', $c);
        $p = ORM::for_table('tbl_plans')->where('enabled', '1')->find_many();
        $ui->assign('p', $p);
        $r = ORM::for_table('tbl_routers')->where('enabled', '1')->find_many();
        $ui->assign('r', $r);
        run_hook('view_recharge'); #HOOK
        $ui->display('recharge.tpl');
        break;

    case 'recharge-user':
        $id = $routes['2'];
        $ui->assign('id', $id);

        $c = ORM::for_table('tbl_customers')->find_many();
        $ui->assign('c', $c);
        $p = ORM::for_table('tbl_plans')->where('enabled', '1')->find_many();
        $ui->assign('p', $p);
        $r = ORM::for_table('tbl_routers')->where('enabled', '1')->find_many();
        $ui->assign('r', $r);

        // Fetch customer's current billing to pre-fill form
        $current = ORM::for_table('tbl_user_recharges')->where('customer_id', $id)->find_one();
        if ($current) {
            $ui->assign('current_type', $current['type']);
            $ui->assign('current_router', $current['routers']);
            $ui->assign('current_plan', $current['plan_id']);
        } else {
            $ui->assign('current_type', '');
            $ui->assign('current_router', '');
            $ui->assign('current_plan', '');
        }

        run_hook('view_recharge_customer'); #HOOK
        $ui->display('recharge-user.tpl');
        break;

    case 'recharge-post':
        $id_customer = _post('id_customer');
        $type = _post('type');
        $server = _post('server');
        $plan = _post('plan');
        $credit_sale = _post('credit_sale') == '1';
        $send_sms = _post('send_sms') == '1';

        $date_now = date("Y-m-d H:i:s");
        $date_only = date("Y-m-d");
        $time = date("H:i:s");

        $msg = '';
        if ($id_customer == '' or $type == '' or $server == '' or $plan == '') {
            $msg .= 'All field is required' . '<br>';
        }

        if ($msg == '') {
            $c = ORM::for_table('tbl_customers')->where('id', $id_customer)->find_one();
            $p = ORM::for_table('tbl_plans')->where('id', $plan)->where('enabled', '1')->find_one();
            $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $id_customer)->find_one();

            $mikrotik = Mikrotik::info($server);
            if($p['validity_unit']=='Months'){
                $date_exp = date("Y-m-d", strtotime('+'.$p['validity'].' month'));
            }else if($p['validity_unit']=='Days'){
                $date_exp = date("Y-m-d", strtotime('+'.$p['validity'].' day'));
            }else if($p['validity_unit']=='Hrs'){
                $datetime = explode(' ',date("Y-m-d H:i:s", strtotime('+'.$p['validity'].' hour')));
                $date_exp = $datetime[0];
                $time = $datetime[1];
            }else if($p['validity_unit']=='Mins'){
                $datetime = explode(' ',date("Y-m-d H:i:s", strtotime('+'.$p['validity'].' minute')));
                $date_exp = $datetime[0];
                $time = $datetime[1];
            }
            run_hook('recharge_customer'); #HOOK
            if ($type == 'Hotspot') {
                if ($b) {
                    if(!$config['radius_mode']){
                        // REST first (the legacy add fails on RouterOS v7), legacy as fallback.
                        $pushErr = Mikrotik::provisionHotspotUser($mikrotik, $p, $c);
                        if ($pushErr !== null) {
                            _log('Hotspot provisioning failed for ' . $c['username'] . ': ' . $pushErr, 'Admin', $admin['id']);
                        }
                    }

                    $b->customer_id = $id_customer;
                    $b->username = $c['username'];
                    $b->plan_id = $plan;
                    $b->namebp = $p['name_plan'];
                    $b->recharged_on = $date_only;
                    $b->expiration = $date_exp;
                    $b->time = $time;
                    $b->status = "on";
                    $b->method = "admin";
                    $b->routers = $server;
                    $b->type = "Hotspot";
                    $b->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "admin";
                    $t->routers = $server;
                    $t->type = "Hotspot";
                    $t->save();
                } else {
                    if(!$config['radius_mode']){
                        // REST first (the legacy add fails on RouterOS v7), legacy as fallback.
                        $pushErr = Mikrotik::provisionHotspotUser($mikrotik, $p, $c);
                        if ($pushErr !== null) {
                            _log('Hotspot provisioning failed for ' . $c['username'] . ': ' . $pushErr, 'Admin', $admin['id']);
                        }
                    }

                    $d = ORM::for_table('tbl_user_recharges')->create();
                    $d->customer_id = $id_customer;
                    $d->username = $c['username'];
                    $d->plan_id = $plan;
                    $d->namebp = $p['name_plan'];
                    $d->recharged_on = $date_only;
                    $d->expiration = $date_exp;
                    $d->time = $time;
                    $d->status = "on";
                    $d->method = "admin";
                    $d->routers = $server;
                    $d->type = "Hotspot";
                    $d->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "admin";
                    $t->routers = $server;
                    $t->type = "Hotspot";
                    $t->save();
                }
                Message::sendTelegram( "$admin[fullname] #Recharge Voucher #Hotspot for #u$c[username]\n".$p['name_plan'].
                "\nRouter: ".$server.
                "\nPrice: ".$p['price']);
            } else {

                if ($b) {
                    if(!$config['radius_mode']){
                        $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                        if ($client) {
                            try { Mikrotik::removePpoeUser($client,$c['username']); } catch (Throwable $e) {}
                            try { Mikrotik::addPpoeUser($client,$p,$c); } catch (Throwable $e) {}
                            // End the running session so the customer reconnects on the new profile at once.
                            // Without it the old session keeps the Suspended profile until their router reboots.
                            try { Mikrotik::removePpoeActive($client,$c['username']); } catch (Throwable $e) {}
                        }
                    }

                    $b->customer_id = $id_customer;
                    $b->username = $c['username'];
                    $b->plan_id = $plan;
                    $b->namebp = $p['name_plan'];
                    $b->recharged_on = $date_only;
                    $b->expiration = $date_exp;
                    $b->time = $time;
                    $b->status = "on";
                    $b->method = "admin";
                    $b->routers = $server;
                    $b->type = "PPPOE";
                    $b->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "admin";
                    $t->routers = $server;
                    $t->type = "PPPOE";
                    $t->save();
                } else {
                    if(!$config['radius_mode']){
                        $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                        if ($client) {
                            try { Mikrotik::addPpoeUser($client,$p,$c); } catch (Throwable $e) {}
                            // End the running session so the customer reconnects on the new profile at once.
                            // Without it the old session keeps the Suspended profile until their router reboots.
                            try { Mikrotik::removePpoeActive($client,$c['username']); } catch (Throwable $e) {}
                        }
                    }

                    $d = ORM::for_table('tbl_user_recharges')->create();
                    $d->customer_id = $id_customer;
                    $d->username = $c['username'];
                    $d->plan_id = $plan;
                    $d->namebp = $p['name_plan'];
                    $d->recharged_on = $date_only;
                    $d->expiration = $date_exp;
                    $d->time = $time;
                    $d->status = "on";
                    $d->method = "admin";
                    $d->routers = $server;
                    $d->type = "PPPOE";
                    $d->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "admin";
                    $t->routers = $server;
                    $t->type = "PPPOE";
                    $t->save();
                }
                Message::sendTelegram( "$admin[fullname] #Recharge Voucher #PPPOE for #u$c[username]\n".$p['name_plan'].
                "\nRouter: ".$server.
                "\nPrice: ".$p['price']);
            }

            $in = ORM::for_table('tbl_transactions')->where('username', $c['username'])->order_by_desc('id')->find_one();
            $ui->assign('in', $in);

            // Track as credit sale if checkbox was checked
            if ($credit_sale) {
                $cs = ORM::for_table('tbl_credit_sales')->create();
                $cs->customer_id = $id_customer;
                $cs->username = $c['username'];
                $cs->plan_name = $p['name_plan'];
                $cs->bill_month = date('Y-m');
                $cs->amount = $p['price'];
                $cs->status = 'due';
                $cs->created_at = $date_now;
                $cs->notes = 'Recharge by ' . ($admin['fullname'] ?? 'admin');
                $cs->save();
                _log('Credit sale created for recharge: ' . $p['name_plan'] . ' (' . $p['price'] . ' BDT)', 'User', $id_customer);
            }

            $msg = "*$config[CompanyName]*\n".
					"$config[address]\n".
					"$config[phone]\n".
					"\n\n".
					"INVOICE: *$in[invoice]*\n".
                    "$_L[Date] : $date_now\n".
					"$_L[Sales] : $admin[fullname]\n".
					"\n\n".
					"$_L[Type] : *$in[type]*\n".
					"$_L[Plan_Name] : *$in[plan_name]*\n".
					"$_L[Plan_Price] : *$config[currency_code] ".number_format($in['price'],2,$config['dec_point'],$config['thousands_sep'])."*\n\n".
					"$_L[Username] : *$in[username]*\n".
					"$_L[Password] : **********\n\n".
					"$_L[Created_On] :\n*".date($config['date_format'], strtotime($in['recharged_on']))." $in[time]*\n".
					"$_L[Expires_On] :\n*".date($config['date_format'], strtotime($in['expiration']))." $in[time]*\n".
					"\n\n".
					"$config[note]";

            // Only send SMS/WhatsApp if checkbox was checked
            if ($send_sms) {
                if ($_c['user_notification_payment'] == 'sms') {
                    Message::sendSMS($c['phonenumber'], $msg);
                } else if ($_c['user_notification_payment'] == 'wa') {
                    Message::sendWhatsapp($c['phonenumber'], $msg);
                }
            }

            $ui->assign('date', $date_now);
            $ui->display('invoice.tpl');
        } else {
            r2(U . 'prepaid/recharge', 'e', $msg);
        }
        break;

    case 'print':
        $date_now = date("Y-m-d H:i:s");
        $id = _post('id');

        $d = ORM::for_table('tbl_transactions')->where('id', $id)->find_one();
        $ui->assign('d', $d);

        $ui->assign('date', $date_now);
        run_hook('print_invoice'); #HOOK
        $ui->display('invoice-print.tpl');
        break;

    case 'edit':
        $id  = $routes['2'];
        $d = ORM::for_table('tbl_user_recharges')->find_one($id);
        if ($d) {
            $ui->assign('d', $d);
            $p = ORM::for_table('tbl_plans')->where('enabled', '1')->find_many();
            $ui->assign('p', $p);
            run_hook('view_edit_customer_plan'); #HOOK
            $ui->display('prepaid-edit.tpl');
        } else {
            r2(U . 'services/list', 'e', $_L['Account_Not_Found']);
        }
        break;

    case 'delete':
        $id  = $routes['2'];

        $d = ORM::for_table('tbl_user_recharges')->find_one($id);
        $mikrotik = Mikrotik::info($d['routers']);
        if ($d) {
            run_hook('delete_customer_active_plan'); #HOOK
            if ($d['type'] == 'Hotspot') {
                if(!$config['radius_mode']){
                    $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    if ($client) {
                        try { Mikrotik::removeHotspotUser($client,$c['username']); } catch (Throwable $e) {}
                    }
                }

                $d->delete();
            } else {
                if(!$config['radius_mode']){
                    $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    if ($client) {
                        try { Mikrotik::removePpoeUser($client,$c['username']); } catch (Throwable $e) {}
                    }
                }
                $d->delete();
            }
            r2(U . 'prepaid/list', 's', $_L['Delete_Successfully']);
        }
        break;

    case 'edit-post':
        $username = _post('username');
        $id_plan = _post('id_plan');
        $recharged_on = _post('recharged_on');
        $expiration = _post('expiration');

        $id = _post('id');
        $d = ORM::for_table('tbl_user_recharges')->find_one($id);
        if ($d) {
        } else {
            $msg .= $_L['Data_Not_Found'] . '<br>';
        }

        if ($msg == '') {
            run_hook('edit_customer_plan'); #HOOK
            $d->username = $username;
            $d->plan_id = $id_plan;
            $d->recharged_on = $recharged_on;
            $d->expiration = $expiration;
            $d->save();
            //TODO set mikrotik for editedd plan
            r2(U . 'prepaid/list', 's', $_L['Updated_Successfully']);
        } else {
            r2(U . 'prepaid/edit/' . $id, 'e', $msg);
        }
        break;

    case 'voucher':
        // Reconcile voucher usage from Mikrotik before listing, so captive-portal
        // redemptions (consumed on the router directly) show as Used.
        prepaid_sync_voucher_status($config);

        $ui->assign('xfooter', '<script type="text/javascript" src="ui/lib/c/voucher.js"></script>');

        $code = _post('code');
        if ($code != '') {
            $ui->assign('code', $code);
            $paginator = Paginator::bootstrap('tbl_voucher', 'code', '%' . $code . '%');
            $d = ORM::for_table('tbl_plans')->where('enabled', '1')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where_like('tbl_voucher.code', '%' . $code . '%')
                ->offset($paginator['startpoint'])
                ->limit($paginator['limit'])
                ->find_many();
        } else {
            $paginator = Paginator::bootstrap('tbl_voucher');
            $d = ORM::for_table('tbl_plans')->where('enabled', '1')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->offset($paginator['startpoint'])
                ->limit($paginator['limit'])->find_many();
        }

        // Suggested new expiry for the Extend / Reactivate form: one more plan
        // validity on top of the current expiry (or of now, if already past).
        $extDefault = [];
        foreach ($d as $row) {
            $base = !empty($row['expiry']) ? max(time(), (int) strtotime($row['expiry'])) : time();
            $extDefault[$row['id']] = date('Y-m-d\\TH:i', prepaid_plan_expiry_ts($row, $base));
        }
        $ui->assign('ext_default', $extDefault);
        $ui->assign('now_ts', time());

        $ui->assign('d', $d);
        $ui->assign('_code', $code);
        $ui->assign('paginator', $paginator);
        run_hook('view_list_voucher'); #HOOK
        $ui->display('voucher.tpl');
        break;

    case 'add-voucher':

        $c = ORM::for_table('tbl_customers')->find_many();
        $ui->assign('c', $c);
        $p = ORM::for_table('tbl_plans')->where('enabled', '1')->find_many();
        $ui->assign('p', $p);
        $r = ORM::for_table('tbl_routers')->where('enabled', '1')->find_many();
        $ui->assign('r', $r);
        run_hook('view_add_voucher'); #HOOK
        $ui->display('voucher-add.tpl');
        break;

    case 'print-voucher':
        // Reconcile usage from Mikrotik first so vouchers already redeemed at
        // the captive portal are marked Used and excluded from the print list
        // by the status='0' filters below.
        prepaid_sync_voucher_status($config);

        $from_id = intval(_post('from_id'));
        $planid = intval(_post('planid'));
        $pagebreak = intval(_post('pagebreak'));
        $limit = intval(_post('limit'));

        if ($pagebreak < 1) $pagebreak = 28;

        if ($limit < 1) $limit = $pagebreak * 2;

        if ($from_id > 0 && $planid > 0) {
            $v = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->where('tbl_plans.id', $planid)
                ->where_gt('tbl_voucher.id', $from_id)
                ->limit($limit)
                ->find_many();
            $vc = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->where('tbl_plans.id', $planid)
                ->where_gt('tbl_voucher.id', $from_id)
                ->count();
        } else if ($from_id == 0 && $planid > 0) {
            $v = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->where('tbl_plans.id', $planid)
                ->limit($limit)
                ->find_many();
            $vc = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->where('tbl_plans.id', $planid)
                ->count();
        } else if ($from_id > 0 && $planid == 0) {
            $v = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->where_gt('tbl_voucher.id', $from_id)
                ->limit($limit)
                ->find_many();
            $vc = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->where_gt('tbl_voucher.id', $from_id)
                ->count();
        } else {
            $v = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->limit($limit)
                ->find_many();
            $vc = ORM::for_table('tbl_plans')
                ->join('tbl_voucher', array('tbl_plans.id', '=', 'tbl_voucher.id_plan'))
                ->where('tbl_voucher.status', '0')
                ->count();
        }

        $ui->assign('_title', $_L['Voucher_Hotspot']);
        $ui->assign('from_id', $from_id);
        $ui->assign('pagebreak', $pagebreak);

        $plans = ORM::for_table('tbl_plans')->find_many();
        $ui->assign('plans', $plans);
        $ui->assign('limit', $limit);
        $ui->assign('planid', $planid);

        $ui->assign('v', $v);
        $ui->assign('vc', $vc);

        //for counting pagebreak
        $ui->assign('jml', 0);
        run_hook('view_print_voucher'); #HOOK
        $ui->display('print-voucher.tpl');
        break;
    case 'voucher-post':
        $type = _post('type');
        $plan = _post('plan');
        $server = _post('server');
        $numbervoucher = _post('numbervoucher');
        $lengthcode = _post('lengthcode');

        $msg = '';
        if ($type == '' or $plan == '' or $server == '' or $numbervoucher == '' or $lengthcode == '') {
            $msg .= $_L['All_field_is_required'] . '<br>';
        }
        if (Validator::UnsignedNumber($numbervoucher) == false) {
            $msg .= 'The Number of Vouchers must be a number' . '<br>';
        }
        if (Validator::UnsignedNumber($lengthcode) == false) {
            $msg .= 'The Length Code must be a number' . '<br>';
        }
        if ($msg == '') {
            run_hook('create_voucher'); #HOOK

            // Look up plan + router for the Mikrotik push
            // Mikrotik::info() parses Name / Name::secondary / numeric-id selectors uniformly.
            $planObj = ORM::for_table('tbl_plans')->find_one($plan);
            $mikrotik = Mikrotik::info($server);

            // Open a single Mikrotik connection for the whole batch
            $client = null;
            $pushErrors = [];
            if ($planObj && $mikrotik && empty($config['radius_mode'])) {
                $client = Mikrotik::tryClient(
                    $mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']
                );
                if (!$client) {
                    $pushErrors[] = 'Connect: router unreachable';
                }
            }

            $generated = 0;
            $pushed = 0;
            $existingCodes = []; // local de-dupe within batch
            for ($i = 0; $i < $numbervoucher; $i++) {
                // Better seed: include the loop index + microseconds to avoid same-second collisions
                $tries = 0;
                do {
                    $code = strtoupper(substr(
                        md5(microtime(true) . rand(0, PHP_INT_MAX) . $i),
                        0, max(4, $lengthcode)
                    ));
                    $tries++;
                } while (
                    (isset($existingCodes[$code]) ||
                     ORM::for_table('tbl_voucher')->where('code', $code)->find_one())
                    && $tries < 10
                );
                $existingCodes[$code] = true;

                $d = ORM::for_table('tbl_voucher')->create();
                $d->type    = $type;
                $d->routers = $server;
                $d->id_plan = $plan;
                $d->code    = $code;
                $d->user    = '0';
                $d->status  = '0';
                $d->save();
                $generated++;

                // Push to Mikrotik as hotspot user (username=code, password=code)
                // Password is same as code for simple voucher login
                if ($client && $planObj && $type === 'Hotspot') {
                    try {
                        Mikrotik::addHotspotUser($client, $planObj, [
                            'username' => $code,
                            'password' => $code,
                        ]);
                        $pushed++;
                    } catch (Throwable $e) {
                        $pushErrors[] = $code . ': ' . $e->getMessage();
                    }
                }
            }

            $msg = "Generated $generated voucher(s)";
            if ($type === 'Hotspot') {
                $msg .= "; pushed $pushed to Mikrotik";
                if (!empty($pushErrors)) {
                    $msg .= ' (' . count($pushErrors) . ' push failures: '
                         . implode(' | ', array_slice($pushErrors, 0, 3)) . ')';
                }
            }
            r2(U . 'prepaid/voucher', 's', $msg);
        } else {
            r2(U . 'prepaid/add-voucher/' . $id, 'e', $msg);
        }
        break;

    case 'voucher-delete':
        $id  = (int) $routes['2'];
        run_hook('delete_voucher'); #HOOK
        $d = ORM::for_table('tbl_voucher')->find_one($id);
        if ($d) {
            // Also remove from Mikrotik if it was a hotspot voucher and is unused
            if ($d['type'] === 'Hotspot' && empty($config['radius_mode'])) {
                $mikrotik = ORM::for_table('tbl_routers')->where('name', $d['routers'])->find_one();
                if (!$mikrotik && is_numeric($d['routers'])) {
                    $mikrotik = ORM::for_table('tbl_routers')->find_one((int) $d['routers']);
                }
                if ($mikrotik) {
                    $client = Mikrotik::tryClient(
                        $mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']
                    );
                    if ($client) {
                        try { Mikrotik::removeHotspotUser($client, $d['code']); } catch (Throwable $e) {}
                        try { Mikrotik::removeHotspotActiveUser($client, $d['code']); } catch (Throwable $e) {}
                    }
                }
            }
            $d->delete();
            r2(U . 'prepaid/voucher', 's', $_L['Delete_Successfully']);
        }
        break;

    case 'refill':
        $ui->assign('xfooter', '<script type="text/javascript" src="ui/ui/scripts/form-elements.init.js"></script>');

        $c = ORM::for_table('tbl_customers')->find_many();
        $ui->assign('c', $c);
        run_hook('view_refill'); #HOOK
        $ui->display('refill.tpl');

        break;

    case 'refill-post':
        $user = _post('id_customer');
        $code = _post('code');

        $v1 = ORM::for_table('tbl_voucher')->where('code', $code)->where('status', 0)->find_one();

        $c = ORM::for_table('tbl_customers')->find_one($user);
        $p = ORM::for_table('tbl_plans')->find_one($v1['id_plan']);
        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $user)->find_one();

        $date_now = date("Y-m-d H:i:s");
        $date_only = date("Y-m-d");
        $time = date("H:i:s");

        $mikrotik = Mikrotik::info($v1['routers']);

        if($p['validity_unit']=='Months'){
            $date_exp = date("Y-m-d", strtotime('+'.$p['validity'].' month'));
        }else if($p['validity_unit']=='Days'){
            $date_exp = date("Y-m-d", strtotime('+'.$p['validity'].' day'));
        }else if($p['validity_unit']=='Hrs'){
            $datetime = explode(' ',date("Y-m-d H:i:s", strtotime('+'.$p['validity'].' hour')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        }else if($p['validity_unit']=='Mins'){
            $datetime = explode(' ',date("Y-m-d H:i:s", strtotime('+'.$p['validity'].' minute')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        }
        run_hook('refill_customer'); #HOOK
        if ($v1) {
            if ($v1['type'] == 'Hotspot') {
                if ($b) {
                    if(!$config['radius_mode']){
                        // REST first (the legacy add fails on RouterOS v7), legacy as fallback.
                        $pushErr = Mikrotik::provisionHotspotUser($mikrotik, $p, $c);
                        if ($pushErr !== null) {
                            _log('Hotspot provisioning failed for ' . $c['username'] . ': ' . $pushErr, 'Admin', $admin['id']);
                        }
                    }

                    $b->customer_id = $user;
                    $b->username = $c['username'];
                    $b->plan_id = $v1['id_plan'];
                    $b->namebp = $p['name_plan'];
                    $b->recharged_on = $date_only;
                    $b->expiration = $date_exp;
                    $b->time = $time;
                    $b->status = "on";
                    $b->method = "voucher";
                    $b->routers = $v1['routers'];
                    $b->type = "Hotspot";
                    $b->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "voucher";
                    $t->routers = $v1['routers'];
                    $t->type = "Hotspot";
                    $t->save();
                } else {
                    if(!$config['radius_mode']){
                        // REST first (the legacy add fails on RouterOS v7), legacy as fallback.
                        $pushErr = Mikrotik::provisionHotspotUser($mikrotik, $p, $c);
                        if ($pushErr !== null) {
                            _log('Hotspot provisioning failed for ' . $c['username'] . ': ' . $pushErr, 'Admin', $admin['id']);
                        }
                    }

                    $d = ORM::for_table('tbl_user_recharges')->create();
                    $d->customer_id = $user;
                    $d->username = $c['username'];
                    $d->plan_id = $v1['id_plan'];
                    $d->namebp = $p['name_plan'];
                    $d->recharged_on = $date_only;
                    $d->expiration = $date_exp;
                    $d->time = $time;
                    $d->status = "on";
                    $d->method = "voucher";
                    $d->routers = $v1['routers'];
                    $d->type = "Hotspot";
                    $d->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "voucher";
                    $t->routers = $v1['routers'];
                    $t->type = "Hotspot";
                    $t->save();
                }

                $v1->status = "1";
                $v1->user = $c['username'];
                $v1->save();
                prepaid_retire_voucher_login($v1);

                Message::sendTelegram( "$admin[fullname] #Refill #Voucher #Hotspot for #u$c[username]\n".$p['name_plan'].
                "\nCode: ".$code.
                "\nRouter: ".$v1['routers'].
                "\nPrice: ".$p['price']);
            } else {
                if ($b) {
                    if(!$config['radius_mode']){
                        $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                        if ($client) {
                            try { Mikrotik::removePpoeUser($client,$c['username']); } catch (Throwable $e) {}
                            try { Mikrotik::addPpoeUser($client,$p,$c); } catch (Throwable $e) {}
                            // End the running session so the customer reconnects on the new profile at once.
                            // Without it the old session keeps the Suspended profile until their router reboots.
                            try { Mikrotik::removePpoeActive($client,$c['username']); } catch (Throwable $e) {}
                        }
                    }

                    $b->customer_id = $user;
                    $b->username = $c['username'];
                    $b->plan_id = $v1['id_plan'];
                    $b->namebp = $p['name_plan'];
                    $b->recharged_on = $date_only;
                    $b->expiration = $date_exp;
                    $b->time = $time;
                    $b->status = "on";
                    $b->method = "voucher";
                    $b->routers = $v1['routers'];
                    $b->type = "PPPOE";
                    $b->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "voucher";
                    $t->routers = $v1['routers'];
                    $t->type = "PPPOE";
                    $t->save();
                } else {
                    if(!$config['radius_mode']){
                        $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                        if ($client) {
                            try { Mikrotik::addPpoeUser($client,$p,$c); } catch (Throwable $e) {}
                            // End the running session so the customer reconnects on the new profile at once.
                            // Without it the old session keeps the Suspended profile until their router reboots.
                            try { Mikrotik::removePpoeActive($client,$c['username']); } catch (Throwable $e) {}
                        }
                    }

                    $d = ORM::for_table('tbl_user_recharges')->create();
                    $d->customer_id = $user;
                    $d->username = $c['username'];
                    $d->plan_id = $v1['id_plan'];
                    $d->namebp = $p['name_plan'];
                    $d->recharged_on = $date_only;
                    $d->expiration = $date_exp;
                    $d->time = $time;
                    $d->status = "on";
                    $d->method = "voucher";
                    $d->routers = $v1['routers'];
                    $d->type = "PPPOE";
                    $d->save();

                    // insert table transactions
                    $t = ORM::for_table('tbl_transactions')->create();
                    $t->invoice = "INV-" . _raid(5);
                    $t->username = $c['username'];
                    $t->plan_name = $p['name_plan'];
                    $t->price = $p['price'];
                    $t->recharged_on = $date_only;
                    $t->expiration = $date_exp;
                    $t->time = $time;
                    $t->method = "voucher";
                    $t->routers = $v1['routers'];
                    $t->type = "PPPOE";
                    $t->save();
                }

                $v1->status = "1";
                $v1->user = $c['username'];
                $v1->save();


                Message::sendTelegram( "$admin[fullname] Refill #Voucher #PPPOE for #u$c[username]\n".$p['name_plan'].
                "\nCode: ".$code.
                "\nRouter: ".$v1['routers'].
                "\nPrice: ".$p['price']);
            }
            $in = ORM::for_table('tbl_transactions')->where('username', $c['username'])->order_by_desc('id')->find_one();
            $ui->assign('in', $in);


            $msg = "*$config[CompanyName]*\n".
					"$config[address]\n".
					"$config[phone]\n".
					"\n\n".
					"INVOICE: *$in[invoice]*\n".
                    "$_L[Date] : $date_now\n".
					"$_L[Sales] : $admin[fullname]\n".
					"\n\n".
					"$_L[Type] : *$in[type]*\n".
					"$_L[Plan_Name] : *$in[plan_name]*\n".
					"$_L[Plan_Price] : *$config[currency_code] ".number_format($in['price'],2,$config['dec_point'],$config['thousands_sep'])."*\n\n".
					"$_L[Username] : *$in[username]*\n".
					"$_L[Password] : **********\n\n".
					"$_L[Created_On] :\n*".date($config['date_format'], strtotime($in['recharged_on']))." $in[time]*\n".
					"$_L[Expires_On] :\n*".date($config['date_format'], strtotime($in['expiration']))." $in[time]*\n".
					"\n\n".
					"$config[note]";

            if ($_c['user_notification_payment'] == 'sms') {
                Message::sendSMS($c['phonenumber'], $msg);
            } else if ($_c['user_notification_payment'] == 'wa') {
                Message::sendWhatsapp($c['phonenumber'], $msg);
            }
            $ui->assign('date', $date_now);
            $ui->display('invoice.tpl');
        } else {
            r2(U . 'prepaid/refill', 'e', $_L['Voucher_Not_Valid']);
        }
        break;

    case 'voucher-extend':
        // Manually move a hotspot voucher's expiry, reviving it if it already
        // expired or lost its router user. For vouchers used directly at the
        // captive portal (login = the code itself).
        $id    = (int) _post('id');
        $newTs = prepaid_parse_expiry(_post('expiry'));
        $v     = ORM::for_table('tbl_voucher')->find_one($id);
        if (!$v) {
            r2(U . 'prepaid/voucher', 'e', $_L['Data_Not_Found']);
        }
        $code = (string) $v['code'];
        if ($v['type'] !== 'Hotspot') {
            r2(U . 'prepaid/voucher', 'e', 'Only Hotspot vouchers can be extended here.');
        }
        if (!$newTs) {
            r2(U . 'prepaid/voucher', 'e', "Voucher $code: enter a new expiry date/time in the future.");
        }
        $owner = (string) $v['user'];
        if ($owner !== '' && $owner !== '0' && $owner !== $code) {
            r2(U . 'prepaid/voucher', 'e', "Voucher $code was redeemed onto customer account $owner - extend that customer's plan instead (Reports > Trial Users, or Prepaid Users).");
        }
        $p = ORM::for_table('tbl_plans')->find_one($v['id_plan']);
        if (!$p) {
            r2(U . 'prepaid/voucher', 'e', "Voucher $code: its plan no longer exists.");
        }
        if (empty($config['radius_mode'])) {
            // Re-create the router login only if it is gone; a live user keeps
            // its session and counters.
            $pushErr = Mikrotik::provisionHotspotUser(
                Mikrotik::info($v['routers']), $p, ['username' => $code, 'password' => $code], true
            );
            if ($pushErr !== null) {
                r2(U . 'prepaid/voucher', 'e', "Voucher $code NOT extended - router update failed: $pushErr");
            }
        }
        if (empty($v['first_used_at'])) {
            $v->first_used_at = date('Y-m-d H:i:s');
        }
        $v->expiry = date('Y-m-d H:i:s', $newTs);
        $v->status = '1';
        $v->user   = $code;
        $v->save();
        _log("Voucher $code extended to " . date('Y-m-d H:i', $newTs) . ' by ' . $admin['username'], 'Admin', $admin['id']);
        r2(U . 'prepaid/voucher', 's', "Voucher $code is valid until " . date('Y-m-d H:i', $newTs) . '. The customer can log in with the same code.');
        break;

    case 'trial-convert':
        // Free-trial user -> paid hotspot customer: one page to activate a
        // plan, apply a voucher, or extend the validity.
        $phone = (string) $routes['2'];
        if (!preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
            r2(U . 'reports/trial-users', 'e', 'Invalid mobile number.');
        }
        $trial = ORM::for_table('tbl_hotspot_trials')->where('phone', $phone)->order_by_desc('id')->find_one();
        if (!$trial) {
            r2(U . 'reports/trial-users', 'e', 'No trial record for ' . $phone . '.');
        }
        list($c, $b) = prepaid_trial_account($phone);
        $live = $b && $b['status'] == 'on' && strtotime($b['expiration'] . ' ' . $b['time']) > time();

        $ui->assign('_title', 'Trial User - ' . $phone);
        $ui->assign('phone', $phone);
        $ui->assign('trial', $trial);
        $ui->assign('trial_times', ORM::for_table('tbl_hotspot_trials')->where('phone', $phone)->count());
        $ui->assign('c', $c);
        $ui->assign('b', $b);
        $ui->assign('live', $live);
        $ui->assign('other_service', $b && $b['type'] !== 'Hotspot');
        $ui->assign('new_password', substr($phone, -6));
        $ui->assign('p', ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->find_many());
        $extBase = $live ? strtotime($b['expiration'] . ' ' . $b['time']) : time();
        $ui->assign('ext_default', date('Y-m-d\TH:i', strtotime('+1 day', $extBase)));
        $ui->display('trial-convert.tpl');
        break;

    case 'trial-convert-post':
        $phone = _post('phone');
        $mode  = _post('mode');
        $back  = U . 'prepaid/trial-convert/' . $phone;
        if (!preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
            r2(U . 'reports/trial-users', 'e', 'Invalid mobile number.');
        }
        $trial = ORM::for_table('tbl_hotspot_trials')->where('phone', $phone)->order_by_desc('id')->find_one();
        if (!$trial) {
            r2(U . 'reports/trial-users', 'e', 'No trial record for ' . $phone . '.');
        }
        list($c, $b) = prepaid_trial_account($phone);
        if ($b && $b['type'] !== 'Hotspot') {
            r2($back, 'e', 'This number belongs to ' . $b['type'] . ' customer ' . $c['username'] . ' - manage that account from Customers instead.');
        }

        // Work out what is being activated before touching anything.
        $voucher = null;
        $plan    = null;
        $expiry  = 0;
        if ($mode === 'plan') {
            $plan = ORM::for_table('tbl_plans')->where('type', 'Hotspot')->where('enabled', '1')->find_one((int) _post('plan'));
            if (!$plan) {
                r2($back, 'e', 'Select a hotspot plan.');
            }
            $custom = _post('expiry');
            $expiry = ($custom !== '') ? prepaid_parse_expiry($custom) : prepaid_plan_expiry_ts($plan);
            if (!$expiry) {
                r2($back, 'e', 'The custom expiry must be a date/time in the future.');
            }
            $router = $plan['routers'];
        } elseif ($mode === 'voucher') {
            $code    = strtoupper(_post('code'));
            $voucher = ORM::for_table('tbl_voucher')->where('code', $code)->where('type', 'Hotspot')->where('status', '0')->find_one();
            if (!$voucher || !empty($voucher['first_used_at'])) {
                r2($back, 'e', $_L['Voucher_Not_Valid'] . " ($code is unknown, not a hotspot voucher, or already used)");
            }
            $plan = ORM::for_table('tbl_plans')->find_one($voucher['id_plan']);
            if (!$plan) {
                r2($back, 'e', "Voucher $code: its plan no longer exists.");
            }
            $expiry = prepaid_plan_expiry_ts($plan);
            $router = $voucher['routers'];
        } elseif ($mode === 'extend') {
            if (!$c || !$b) {
                r2($back, 'e', 'This user has no plan to extend yet - activate a plan or apply a voucher first.');
            }
            $plan = ORM::for_table('tbl_plans')->find_one($b['plan_id']);
            if (!$plan) {
                r2($back, 'e', 'The current plan no longer exists - activate a new plan instead.');
            }
            $expiry = prepaid_parse_expiry(_post('expiry'));
            if (!$expiry) {
                r2($back, 'e', 'Enter a new expiry date/time in the future.');
            }
            $router = $b['routers'];
        } else {
            r2($back, 'e', 'Unknown action.');
        }

        // Create the billing account on first conversion - same credentials the
        // captive-portal registration would issue (mobile number + last 6 digits).
        $created = false;
        if (!$c) {
            $c = ORM::for_table('tbl_customers')->create();
            $c->username    = $phone;
            $c->password    = substr($phone, -6);
            $c->fullname    = mb_substr((string) ($trial['name'] ?: $phone), 0, 45);
            $c->phonenumber = $phone;
            $c->email       = $phone . '@hotspot.local';
            $c->address     = 'Converted from free trial' . (!empty($trial['mac']) ? ' - MAC ' . $trial['mac'] : '');
            $c->created_at  = date('Y-m-d H:i:s');
            $c->save();
            $created = true;
        }

        // An extension of a plan that is still running must not disturb the
        // live session; everything else gets a fresh router user (an expired
        // one is left locked by the expiry cron).
        $live = $b && $b['status'] == 'on' && strtotime($b['expiration'] . ' ' . $b['time']) > time();
        $method = ($mode === 'voucher') ? 'voucher' : (($mode === 'extend') ? $b['method'] : 'admin');
        $err = prepaid_activate_hotspot($c, $plan, $router, $method, $expiry, $mode !== 'extend', $mode === 'extend' && $live);
        if ($err !== null) {
            if ($created) {
                $c->delete();
            }
            r2($back, 'e', 'Nothing was changed - router update failed: ' . $err);
        }

        if ($voucher) {
            $voucher->status = '1';
            $voucher->user   = $c['username'];
            $voucher->save();
            prepaid_retire_voucher_login($voucher);
        }

        $until = date('Y-m-d H:i', $expiry);
        $what  = ($mode === 'extend') ? 'validity extended'
               : (($mode === 'voucher') ? 'voucher ' . $voucher['code'] . ' applied (' . $plan['name_plan'] . ')'
               : 'plan ' . $plan['name_plan'] . ' activated');
        _log("Trial user $phone: $what until $until by " . $admin['username'], 'Admin', $admin['id']);
        if ($mode !== 'extend') {
            Message::sendTelegram("$admin[fullname] #TrialConvert #Hotspot for #u$c[username]\n" . $plan['name_plan'] .
                "\nRouter: " . $router . "\nPrice: " . $plan['price'] . "\nUntil: " . $until);
        }
        $login = 'Portal login: ' . $c['username'] . ' / password ' . $c['password'] . '.';
        r2($back, 's', ucfirst($what) . " - valid until $until. " . ($created ? 'Account created. ' : '') . $login);
        break;

    default:
        echo 'action not defined';
}
