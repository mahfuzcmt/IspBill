<?php

/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 **/


use PEAR2\Net\RouterOS;

class Package
{
    /**
     * Expiry for a recharge of $plan, given the customer's current
     * tbl_user_recharges row ($current; falsy on a first purchase).
     *
     * PPPoE subscriptions keep a fixed billing cycle: the new expiry counts from
     * the previous expiry, not from the payment date, so paying early or late
     * never moves it. If whole cycles were missed, the date rolls forward along
     * the same cycle to the first expiry still in the future.
     *
     * Hotspot passes, Hrs/Mins plans and first purchases count from now.
     *
     * @return array [expiration 'Y-m-d', time 'H:i:s']
     */
    public static function nextExpiry($plan, $current = null)
    {
        $now = time();
        $units = ['Months' => 'month', 'Days' => 'day', 'Hrs' => 'hour', 'Mins' => 'minute'];
        $validityUnit = $plan ? $plan['validity_unit'] : '';
        $unit = isset($units[$validityUnit]) ? $units[$validityUnit] : 'day';
        $n = $plan ? max(1, (int) $plan['validity']) : 1;

        $anchor = 0;
        if ($plan && $current
            && ($unit === 'month' || $unit === 'day')
            && strcasecmp((string) $plan['type'], 'PPPOE') === 0
            && strcasecmp((string) $current['type'], 'PPPOE') === 0
        ) {
            $anchor = (int) strtotime($current['expiration'] . ' ' . $current['time']);
        }
        if ($anchor <= 0) {
            $ts = strtotime("+$n $unit", $now);
            return [date('Y-m-d', $ts), date('H:i:s', $ts)];
        }

        $cycle = 0;
        do {
            $cycle += $n;
            if ($unit === 'month') {
                // Clamp to the month's last day: 31 Jan + 1 month is 28 Feb, not 3 Mar.
                $first = strtotime(date('Y-m-01 H:i:s', $anchor) . " +$cycle month");
                $day = min((int) date('j', $anchor), (int) date('t', $first));
                $ts = strtotime('+' . ($day - 1) . ' day', $first);
            } else {
                $ts = strtotime("+$cycle day", $anchor);
            }
        } while ($ts <= $now);

        return [date('Y-m-d', $ts), date('H:i:s', $ts)];
    }

    /**
     * @param int   $id_customer String user identifier
     * @param string $router_name router name for this package
     * @param int   $plan_id plan id for this package
     * @param string $gateway payment gateway name
     * @param string $channel channel payment gateway
     * @return boolean
     */
    public static function rechargeUser($id_customer, $router_name, $plan_id, $gateway, $channel)
    {
        global $_c, $_L;
        $date_now = date("Y-m-d H:i:s");
        $date_only = date("Y-m-d");
        $time = date("H:i:s");

        if ($id_customer == '' or $router_name == '' or $plan_id == '') {
            return false;
        }

        $c = ORM::for_table('tbl_customers')->where('id', $id_customer)->find_one();
        $p = ORM::for_table('tbl_plans')->where('id', $plan_id)->where('enabled', '1')->find_one();
        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $id_customer)->find_one();

        $mikrotik = Mikrotik::info($router_name);
        list($date_exp, $time) = Package::nextExpiry($p, $b);

        if ($p['type'] == 'Hotspot') {
            if ($b) {
                if (!$_c['radius_mode']) {
                    // Provision via REST (proven path on this RouterOS); the
                    // legacy addHotspotUser() does not create the user here.
                    try {
                        Mikrotik::upsertHotspotUserRest($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password'], $p, $c);
                    } catch (Throwable $e) {
                        _log('Recharge hotspot provisioning failed for ' . $c['username'] . ': ' . $e->getMessage());
                    }
                }

                $b->customer_id = $id_customer;
                $b->username = $c['username'];
                $b->plan_id = $plan_id;
                $b->namebp = $p['name_plan'];
                $b->recharged_on = $date_only;
                $b->expiration = $date_exp;
                $b->time = $time;
                $b->status = "on";
                $b->method = "$gateway - $channel";
                $b->routers = $router_name;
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
                $t->method = "$gateway - $channel";
                $t->routers = $router_name;
                $t->type = "Hotspot";
                $t->save();
            } else {
                if (!$_c['radius_mode']) {
                    // Provision via REST (proven path on this RouterOS).
                    try {
                        Mikrotik::upsertHotspotUserRest($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password'], $p, $c);
                    } catch (Throwable $e) {
                        _log('Recharge hotspot provisioning failed for ' . $c['username'] . ': ' . $e->getMessage());
                    }
                }

                $d = ORM::for_table('tbl_user_recharges')->create();
                $d->customer_id = $id_customer;
                $d->username = $c['username'];
                $d->plan_id = $plan_id;
                $d->namebp = $p['name_plan'];
                $d->recharged_on = $date_only;
                $d->expiration = $date_exp;
                $d->time = $time;
                $d->status = "on";
                $d->method = "$gateway - $channel";
                $d->routers = $router_name;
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
                $t->method = "$gateway - $channel";
                $t->routers = $router_name;
                $t->type = "Hotspot";
                $t->save();
            }
            Message::sendTelegram("#u$c[username] #buy #Hotspot \n" . $p['name_plan'] .
                "\nRouter: " . $router_name .
                "\nGateway: " . $gateway .
                "\nChannel: " . $channel .
                "\nPrice: " . $p['price']);
        } else {

            if ($b) {
                if (!$_c['radius_mode']) {
                    $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    if ($client) {
                        try { Mikrotik::removePpoeUser($client, $c['username']); } catch (Throwable $e) {}
                        try { Mikrotik::addPpoeUser($client, $p, $c); } catch (Throwable $e) {}
                        // End the running session so the customer reconnects on the new profile at once.
                        // Without it the old session keeps the Suspended profile until their router reboots.
                        try { Mikrotik::removePpoeActive($client, $c['username']); } catch (Throwable $e) {}
                    }
                }

                $b->customer_id = $id_customer;
                $b->username = $c['username'];
                $b->plan_id = $plan_id;
                $b->namebp = $p['name_plan'];
                $b->recharged_on = $date_only;
                $b->expiration = $date_exp;
                $b->time = $time;
                $b->status = "on";
                $b->method = "$gateway - $channel";
                $b->routers = $router_name;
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
                $t->method = "$gateway - $channel";
                $t->routers = $router_name;
                $t->type = "PPPOE";
                $t->save();
            } else {
                if (!$_c['radius_mode']) {
                    $client = Mikrotik::tryClient($mikrotik['ip_address'], $mikrotik['username'], $mikrotik['password']);
                    if ($client) {
                        try { Mikrotik::addPpoeUser($client, $p, $c); } catch (Throwable $e) {}
                        // End the running session so the customer reconnects on the new profile at once.
                        // Without it the old session keeps the Suspended profile until their router reboots.
                        try { Mikrotik::removePpoeActive($client, $c['username']); } catch (Throwable $e) {}
                    }
                }

                $d = ORM::for_table('tbl_user_recharges')->create();
                $d->customer_id = $id_customer;
                $d->username = $c['username'];
                $d->plan_id = $plan_id;
                $d->namebp = $p['name_plan'];
                $d->recharged_on = $date_only;
                $d->expiration = $date_exp;
                $d->time = $time;
                $d->status = "on";
                $d->method = "$gateway - $channel";
                $d->routers = $router_name;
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
                $t->method = "$gateway - $channel";
                $t->routers = $router_name;
                $t->type = "PPPOE";
                $t->save();
            }
            Message::sendTelegram("#u$c[username] #buy #PPPOE \n" . $p['name_plan'] .
                "\nRouter: " . $router_name .
                "\nGateway: " . $gateway .
                "\nChannel: " . $channel .
                "\nPrice: " . $p['price']);
        }

        $in = ORM::for_table('tbl_transactions')->where('username', $c['username'])->order_by_desc('id')->find_one();

        $msg = "*$_c[CompanyName]*\n" .
            "$_c[address]\n" .
            "$_c[phone]\n" .
            "\n\n" .
            "INVOICE: *$in[invoice]*\n" .
            "$_L[Date] : $date_now\n" .
            "$gateway $channel\n" .
            "\n\n" .
            "$_L[Type] : *$in[type]*\n" .
            "$_L[Plan_Name] : *$in[plan_name]*\n" .
            "$_L[Plan_Price] : *$_c[currency_code] " . number_format($in['price'], 2, $_c['dec_point'], $_c['thousands_sep']) . "*\n\n" .
            "$_L[Username] : *$in[username]*\n" .
            "$_L[Password] : **********\n\n" .
            "$_L[Created_On] :\n*" . date($_c['date_format'], strtotime($in['recharged_on'])) . " $in[time]*\n" .
            "$_L[Expires_On] :\n*" . date($_c['date_format'], strtotime($in['expiration'])) . " $in[time]*\n" .
            "\n\n" .
            "$_c[note]";

        if ($_c['user_notification_payment'] == 'sms') {
            Message::sendSMS($c['phonenumber'], $msg);
        } else if ($_c['user_notification_payment'] == 'wa') {
            Message::sendWhatsapp($c['phonenumber'], $msg);
        }
        return true;
    }

    /**
     * Put a hotspot voucher's plan onto a customer account, so the customer
     * signs in with their own number and shows up as a hotspot customer,
     * instead of the code being an anonymous login of its own.
     *
     * The router login for the account is created first: if that fails,
     * nothing is recorded. The voucher's own router login (name = code) is
     * then removed so the code cannot be used a second time.
     *
     * @param ORM|array $customer   tbl_customers row
     * @param ORM       $voucher    tbl_voucher row (Hotspot)
     * @param ORM|array $plan       tbl_plans row of the voucher
     * @param int|null  $expiryTs   null = now + the plan's validity
     * @param bool      $recordSale write a tbl_transactions row at the plan price
     * @return string|null null on success, else a short error (nothing saved)
     */
    public static function attachHotspotVoucher($customer, $voucher, $plan, $expiryTs = null, $recordSale = true)
    {
        global $config;
        if ($expiryTs === null) {
            $n = max(1, (int) $plan['validity']);
            $units = ['Months' => 'month', 'Hrs' => 'hour', 'Mins' => 'minute'];
            $unit = isset($units[$plan['validity_unit']]) ? $units[$plan['validity_unit']] : 'day';
            $expiryTs = strtotime("+$n $unit");
        }
        $router = Mikrotik::info($voucher['routers']);

        if (empty($config['radius_mode'])) {
            $err = Mikrotik::provisionHotspotUser($router, $plan, [
                'username' => $customer['username'],
                'password' => $customer['password'],
            ]);
            if ($err !== null) {
                return $err;
            }
        }

        $b = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->find_one();
        if (!$b) {
            $b = ORM::for_table('tbl_user_recharges')->create();
        }
        $b->customer_id  = $customer['id'];
        $b->username     = $customer['username'];
        $b->plan_id      = $plan['id'];
        $b->namebp       = $plan['name_plan'];
        $b->recharged_on = date('Y-m-d');
        $b->expiration   = date('Y-m-d', $expiryTs);
        $b->time         = date('H:i:s', $expiryTs);
        $b->status       = 'on';
        $b->method       = 'voucher';
        $b->routers      = $voucher['routers'];
        $b->type         = 'Hotspot';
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
            $t->method       = 'voucher';
            $t->routers      = $voucher['routers'];
            $t->type         = 'Hotspot';
            $t->save();
        }

        $voucher->status = '1';
        $voucher->user   = $customer['username'];
        $voucher->save();

        if (empty($config['radius_mode'])) {
            Mikrotik::removeHotspotUserRest($router, $voucher['code']);
        }
        return null;
    }
}
