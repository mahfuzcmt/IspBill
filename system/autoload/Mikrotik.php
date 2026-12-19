<?php

use PEAR2\Net\RouterOS;

class Mikrotik
{
    /**
     * Resolve a router selector to connection details.
     *
     * The selector may be:
     *   - A router name: "Main PPPoE Router"            -> primary endpoint
     *   - Suffixed:      "Main PPPoE Router::secondary" -> secondary endpoint
     *   - A numeric id:  "1"                            -> primary endpoint (legacy)
     *
     * Returns an associative array with ip_address/username/password/enabled
     * already swapped to the chosen endpoint, plus _role ('primary'|'secondary')
     * for callers that need to know which endpoint they got. Returns null if
     * the router doesn't exist.
     */
    public static function info($selector){
        if ($selector === null || $selector === '') return null;
        $role = 'primary';
        $name = (string) $selector;
        if (strpos($name, '::') !== false) {
            list($name, $role) = explode('::', $name, 2);
        }
        $d = ORM::for_table('tbl_routers')->where('name', $name)->find_one();
        if (!$d && is_numeric($name)) {
            $d = ORM::for_table('tbl_routers')->find_one((int) $name);
        }
        if (!$d) return null;
        $row = $d->as_array();
        if ($role === 'secondary') {
            $row['ip_address'] = $row['secondary_ip_address'];
            $row['username']   = $row['secondary_username'];
            $row['password']   = $row['secondary_password'];
            $row['enabled']    = $row['secondary_enabled'];
        }
        $row['_role'] = $role;
        return $row;
    }

    /**
     * Flattened router options for <select> dropdowns. Each enabled record
     * yields one option for primary plus one for secondary if configured.
     * Returns: [ ['value' => 'Name' | 'Name::secondary', 'label' => 'Name' | 'Name (Secondary)', 'enabled' => bool], ... ]
     */
    public static function dropdownOptions(){
        $opts = [];
        $rows = ORM::for_table('tbl_routers')->find_many();
        foreach ($rows as $r) {
            if ($r['enabled']) {
                $opts[] = ['value' => $r['name'], 'label' => $r['name'], 'enabled' => true];
            }
            if (!empty($r['secondary_ip_address']) && $r['secondary_enabled']) {
                $opts[] = [
                    'value'   => $r['name'] . '::secondary',
                    'label'   => $r['name'] . ' (Secondary)',
                    'enabled' => true,
                ];
            }
        }
        return $opts;
    }

    public static function getClient($ip, $user, $pass)
    {
        try {
            $iport = explode(":", $ip);
            return new RouterOS\Client($iport[0], $user, $pass, ($iport[1]) ? $iport[1] : null);
        } catch (Exception $e) {
            die("Unable to connect to the router.<br>" . $e->getMessage());
        }
    }

    /**
     * Like getClient(), but returns null on failure instead of die()-ing.
     * Used by failover paths and the Remote Login console.
     * On failure the reason is kept in self::$lastError.
     */
    public static $lastError = '';

    public static function tryClient($ip, $user, $pass)
    {
        self::$lastError = '';
        if (empty($ip) || empty($user)) {
            self::$lastError = 'IP address or username is empty';
            return null;
        }
        try {
            $iport = explode(":", $ip);
            return new RouterOS\Client($iport[0], $user, $pass, isset($iport[1]) ? $iport[1] : null);
        } catch (Exception $e) {
            self::$lastError = $e->getMessage();
            return null;
        }
    }

    /**
     * Connect to a router row, preferring the requested target.
     * $target: 'primary' | 'secondary' | 'auto' (default).
     * 'auto' tries primary first, then secondary if it is enabled.
     * Returns [client, used_target, error_message].
     */
    public static function getClientForRouter($router, $target = 'auto')
    {
        $primary = [
            'ip'   => $router['ip_address'],
            'user' => $router['username'],
            'pass' => $router['password'],
            'on'   => !empty($router['enabled']),
        ];
        $secondary = [
            'ip'   => $router['secondary_ip_address'] ?? '',
            'user' => $router['secondary_username'] ?? '',
            'pass' => $router['secondary_password'] ?? '',
            'on'   => !empty($router['secondary_enabled']),
        ];

        $order = ($target === 'secondary')
            ? [['secondary', $secondary], ['primary', $primary]]
            : [['primary', $primary], ['secondary', $secondary]];

        $errors = [];
        foreach ($order as $entry) {
            list($label, $cfg) = $entry;
            if (!$cfg['on'] || empty($cfg['ip'])) {
                continue;
            }
            $client = self::tryClient($cfg['ip'], $cfg['user'], $cfg['pass']);
            if ($client) {
                return [$client, $label, null];
            }
            $errors[] = "$label ({$cfg['ip']}): " . self::$lastError;
            if ($target === 'primary' || $target === 'secondary') {
                // explicit target requested — do not fall back
                break;
            }
        }
        $msg = empty($errors)
            ? 'No reachable router endpoint is enabled.'
            : 'Unable to reach: ' . implode(', ', $errors);
        return [null, null, $msg];
    }

    /**
     * Run by the router on every hotspot login of a single-device plan: drop the
     * account's other sessions and their remembered-device cookies, so the
     * newest login wins instead of being refused with "no more sessions are
     * allowed" while a stale session (old MAC, other device) still holds the
     * slot. The cookies must go too, or the displaced device would silently log
     * back in and the two devices would keep kicking each other.
     */
    const HOTSPOT_TAKEOVER_SCRIPT = ':local u $user; :local m $"mac-address"; '
        . ':foreach c in=[/ip hotspot cookie find where user=$u and mac-address!=$m] do={ /ip hotspot cookie remove $c }; '
        . ':foreach s in=[/ip hotspot active find where user=$u and mac-address!=$m] do={ /ip hotspot active remove $s }';

    /**
     * Router settings for a plan's device limit: [shared-users, on-login].
     * A one-device plan is stored on the router as shared-users=2 plus the
     * takeover script: the second slot exists only so the new login is accepted,
     * and the script then removes the old one. Multi-device plans keep their
     * limit and get no script.
     */
    public static function hotspotSessionSettings($sharedusers)
    {
        $n = (int) $sharedusers;
        if ($n <= 1) {
            return [2, self::HOTSPOT_TAKEOVER_SCRIPT];
        }
        return [$n, ''];
    }

    public static function addHotspotPlan($client, $name, $sharedusers, $rate){
        list($shared, $onLogin) = self::hotspotSessionSettings($sharedusers);
        $addRequest = new RouterOS\Request('/ip/hotspot/user/profile/add');
        $client->sendSync(
            $addRequest
                ->setArgument('name', $name)
                ->setArgument('shared-users', $shared)
                ->setArgument('on-login', $onLogin)
                ->setArgument('rate-limit', $rate)
        );
    }

    public static function setHotspotPlan($client, $name, $sharedusers, $rate){
        list($shared, $onLogin) = self::hotspotSessionSettings($sharedusers);
        $printRequest = new RouterOS\Request(
            '/ip hotspot user profile print .proplist=name',
            RouterOS\Query::where('name', $name)
        );
        $profileName = $client->sendSync($printRequest)->getProperty('name');

        $setRequest = new RouterOS\Request('/ip/hotspot/user/profile/set');
        $client(
            $setRequest
                ->setArgument('numbers', $profileName)
                ->setArgument('shared-users', $shared)
                ->setArgument('on-login', $onLogin)
                ->setArgument('rate-limit', $rate)
        );
    }

    /**
     * Enable/disable the native MikroTik free trial on every hotspot server's
     * server-profile, by adding/removing 'trial' from its login-by list.
     * Removing 'trial' also makes the captive page's $(if trial=='yes') block
     * disappear, so the trial button hides automatically.
     *
     * Returns true on success, or a human-readable error string on failure.
     */
    public static function setHotspotTrial($enable)
    {
        $router = ORM::for_table('tbl_routers')->where('enabled', 1)->find_one();
        if (!$router) {
            return 'no enabled router configured';
        }
        $client = self::tryClient($router['ip_address'], $router['username'], $router['password']);
        if (!$client) {
            return 'could not connect to router ' . $router['ip_address'];
        }
        try {
            // Profiles actually bound to hotspot servers (skip the unused 'default').
            $srvReq = new RouterOS\Request('/ip/hotspot/print');
            $srvReq->setArgument('.proplist', 'profile');
            $profileNames = [];
            foreach ($client->sendSync($srvReq) as $r) {
                if ($r->getType() === RouterOS\Response::TYPE_DATA) {
                    $p = $r->getProperty('profile');
                    if ($p !== null && $p !== '') $profileNames[$p] = true;
                }
            }
            if (!$profileNames) {
                return 'no hotspot server found on router';
            }

            $changed = 0;
            foreach (array_keys($profileNames) as $pname) {
                $pReq = new RouterOS\Request('/ip/hotspot/profile/print');
                $pReq->setArgument('.proplist', '.id,login-by');
                $pReq->setQuery(RouterOS\Query::where('name', $pname));
                $id = null; $loginBy = '';
                foreach ($client->sendSync($pReq) as $r) {
                    if ($r->getType() === RouterOS\Response::TYPE_DATA) {
                        $id      = $r->getProperty('.id');
                        $loginBy = (string) $r->getProperty('login-by');
                    }
                }
                if ($id === null) continue;

                $methods = array_filter(array_map('trim', explode(',', $loginBy)), 'strlen');
                $has = in_array('trial', $methods, true);
                if ($enable && !$has) {
                    $methods[] = 'trial';
                } elseif (!$enable && $has) {
                    $methods = array_values(array_diff($methods, ['trial']));
                } else {
                    continue; // already in desired state
                }

                $setReq = new RouterOS\Request('/ip/hotspot/profile/set');
                $setReq->setArgument('numbers', $id);
                $setReq->setArgument('login-by', implode(',', $methods));
                $client->sendSync($setReq);
                $changed++;
            }
            return true;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    /**
     * Set the native MikroTik free-trial duration on every bound hotspot
     * server-profile, by writing trial-uptime-limit. The router enforces this
     * per MAC; the app only mirrors it for reporting. The daily reset
     * (trial-uptime-reset) is a separate property and is left untouched.
     *
     * Uses the RouterOS v7 REST API (port 80) — the proven write path on this
     * deployment; the PEAR2 legacy API on 8728 is unreliable for writes here
     * (see addHotspotUserRest). Returns true on success, or a human-readable
     * error string on failure.
     */
    public static function setHotspotTrialUptime($minutes)
    {
        $minutes = (int) $minutes;
        if ($minutes < 1) {
            return 'invalid trial duration';
        }
        $router = ORM::for_table('tbl_routers')->where('enabled', 1)->find_one();
        if (!$router) {
            return 'no enabled router configured';
        }
        $host = explode(':', $router['ip_address'])[0];
        $user = $router['username'];
        $pass = $router['password'];
        $rest = 'http://' . $host . '/rest/ip/hotspot';

        // Profiles actually bound to a hotspot server (skip the unused 'default').
        $srv = self::restRequest($rest . '?.proplist=profile', 'GET', null, $user, $pass);
        if (!$srv['ok']) {
            return 'router REST unreachable (' . $srv['error'] . ')';
        }
        $profileNames = [];
        if (is_array($srv['data'])) {
            foreach ($srv['data'] as $s) {
                if (!empty($s['profile'])) $profileNames[$s['profile']] = true;
            }
        }
        if (!$profileNames) {
            return 'no hotspot server found on router';
        }

        $limit = $minutes . 'm';
        foreach (array_keys($profileNames) as $pname) {
            $get = self::restRequest($rest . '/profile?name=' . rawurlencode($pname) . '&.proplist=.id',
                'GET', null, $user, $pass);
            if (!$get['ok'] || !is_array($get['data']) || !isset($get['data'][0]['.id'])) {
                return 'profile lookup failed for ' . $pname . ' (' . $get['error'] . ')';
            }
            $id = $get['data'][0]['.id'];
            // RouterOS REST: PATCH the item by its .id (e.g. "*1") to update.
            $patch = self::restRequest($rest . '/profile/' . $id, 'PATCH',
                ['trial-uptime-limit' => $limit], $user, $pass);
            if (!$patch['ok']) {
                return 'trial duration set failed on ' . $pname . ' (' . $patch['error'] . ')';
            }
        }
        return true;
    }

    public static function removeHotspotPlan($client, $name){
        $printRequest = new RouterOS\Request(
            '/ip hotspot user profile print .proplist=name',
            RouterOS\Query::where('name', $name)
        );
        $profileName = $client->sendSync($printRequest)->getProperty('name');

        $removeRequest = new RouterOS\Request('/ip/hotspot/user/profile/remove');
        $client(
            $removeRequest
                ->setArgument('numbers', $profileName)
        );
    }

    public static function removeHotspotUser($client, $username)
    {
        $printRequest = new RouterOS\Request(
            '/ip hotspot user print .proplist=name',
            RouterOS\Query::where('name', $username)
        );
        $userName = $client->sendSync($printRequest)->getProperty('name');
        $removeRequest = new RouterOS\Request('/ip/hotspot/user/remove');
        $client(
            $removeRequest
                ->setArgument('numbers', $userName)
        );
    }

    public static function addHotspotUser($client, $plan, $customer)
    {
        $addRequest = new RouterOS\Request('/ip/hotspot/user/add');
        if ($plan['typebp'] == "Limited") {
            if ($plan['limit_type'] == "Time_Limit") {
                if ($plan['time_unit'] == 'Hrs')
                    $timelimit = $plan['time_limit'] . ":00:00";
                else
                    $timelimit = "00:" . $plan['time_limit'] . ":00";
                $client->sendSync(
                    $addRequest
                        ->setArgument('name', $customer['username'])
                        ->setArgument('profile', $plan['name_plan'])
                        ->setArgument('password', $customer['password'])
                        ->setArgument('limit-uptime', $timelimit)
                );
            } else if ($plan['limit_type'] == "Data_Limit") {
                if ($plan['data_unit'] == 'GB')
                    $datalimit = $plan['data_limit'] . "000000000";
                else
                    $datalimit = $plan['data_limit'] . "000000";
                $client->sendSync(
                    $addRequest
                        ->setArgument('name', $customer['username'])
                        ->setArgument('profile', $plan['name_plan'])
                        ->setArgument('password', $customer['password'])
                        ->setArgument('limit-bytes-total', $datalimit)
                );
            } else if ($plan['limit_type'] == "Both_Limit") {
                if ($plan['time_unit'] == 'Hrs')
                    $timelimit = $plan['time_limit'] . ":00:00";
                else
                    $timelimit = "00:" . $plan['time_limit'] . ":00";
                if ($plan['data_unit'] == 'GB')
                    $datalimit = $plan['data_limit'] . "000000000";
                else
                    $datalimit = $plan['data_limit'] . "000000";
                $client->sendSync(
                    $addRequest
                        ->setArgument('name', $customer['username'])
                        ->setArgument('profile', $plan['name_plan'])
                        ->setArgument('password', $customer['password'])
                        ->setArgument('limit-uptime', $timelimit)
                        ->setArgument('limit-bytes-total', $datalimit)
                );
            }
        } else {
            $client->sendSync(
                $addRequest
                    ->setArgument('name', $customer['username'])
                    ->setArgument('profile', $plan['name_plan'])
                    ->setArgument('password', $customer['password'])
            );
        }
    }

    /**
     * Add a hotspot user via the RouterOS v7 REST API (port 80), skipping if
     * one already exists. Used by the self-service registration endpoint.
     *
     * REST is used here (rather than the PEAR2 legacy API on 8728) because it
     * is the proven path on this deployment — the same one the nginx
     * router-proxy uses (PUT /rest/ip/hotspot/user). The legacy API returns
     * "Unrecognized response type" for the add on this RouterOS version.
     *
     * Returns true if created, false if it already existed. Throws on a
     * connection/HTTP failure so the caller can try another router.
     *
     * @param string $ip ip_address from tbl_routers (may include :apiport,
     *                    which is ignored — REST is on http/80)
     */
    public static function addHotspotUserRest($ip, $user, $pass, $name, $password, $profile = 'default', $comment = '')
    {
        $host = explode(':', $ip)[0];
        $base = 'http://' . $host . '/rest/ip/hotspot/user';

        // Existence check
        $check = self::restRequest($base . '?name=' . rawurlencode($name), 'GET', null, $user, $pass);
        if (!$check['ok']) {
            throw new Exception('REST unreachable (' . $check['error'] . ')');
        }
        if (is_array($check['data']) && count($check['data']) > 0) {
            return false; // already exists
        }

        $payload = ['name' => $name, 'password' => $password, 'profile' => $profile];
        if ($comment !== '') {
            $payload['comment'] = $comment;
        }
        $add = self::restRequest($base, 'PUT', $payload, $user, $pass);
        if (!$add['ok']) {
            throw new Exception('REST add failed (' . $add['error'] . ')');
        }
        return true;
    }

    /**
     * Provision (create or replace) a hotspot user for a paid plan via the
     * RouterOS v7 REST API — the proven path on this deployment. The legacy
     * PEAR2 API returns "Unrecognized response type" for hotspot user *add*
     * on this RouterOS version, so voucher redemption / recharge must not rely
     * on addHotspotUser() to actually create the router account.
     *
     * Any pre-existing user with the same name is deleted first so a renewal /
     * plan change gets a fresh profile, limits, and zeroed usage counters
     * (mirrors the remove-then-add behaviour of the legacy path).
     *
     * @param string $ip       ip_address from tbl_routers (any :apiport is ignored — REST is http/80)
     * @param array  $plan     tbl_plans row (name_plan, typebp, limit_type, time_limit/unit, data_limit/unit)
     * @param array  $customer tbl_customers row (username, password)
     * @throws Exception on connection/HTTP failure so the caller can log it
     */
    public static function upsertHotspotUserRest($ip, $user, $pass, $plan, $customer)
    {
        $host = explode(':', $ip)[0];
        $base = 'http://' . $host . '/rest/ip/hotspot/user';

        // Delete any existing user(s) with this name so the new plan replaces
        // the old profile/limits/counters.
        $check = self::restRequest($base . '?name=' . rawurlencode($customer['username']), 'GET', null, $user, $pass);
        if (!$check['ok']) {
            throw new Exception('REST unreachable (' . $check['error'] . ')');
        }
        if (is_array($check['data'])) {
            foreach ($check['data'] as $existing) {
                if (!empty($existing['.id'])) {
                    self::restRequest($base . '/' . self::restId($existing['.id']), 'DELETE', null, $user, $pass);
                }
            }
        }

        // Build the create payload: profile = plan name, plus usage limits for
        // Limited plans (mirrors addHotspotUser()).
        $payload = [
            'name'     => $customer['username'],
            'password' => $customer['password'],
            'profile'  => $plan['name_plan'],
        ];
        if ($plan['typebp'] == 'Limited') {
            if ($plan['limit_type'] == 'Time_Limit' || $plan['limit_type'] == 'Both_Limit') {
                $payload['limit-uptime'] = ($plan['time_unit'] == 'Hrs')
                    ? $plan['time_limit'] . ':00:00'
                    : '00:' . $plan['time_limit'] . ':00';
            }
            if ($plan['limit_type'] == 'Data_Limit' || $plan['limit_type'] == 'Both_Limit') {
                $payload['limit-bytes-total'] = ($plan['data_unit'] == 'GB')
                    ? $plan['data_limit'] . '000000000'
                    : $plan['data_limit'] . '000000';
            }
        }

        $add = self::restRequest($base, 'PUT', $payload, $user, $pass);
        if (!$add['ok']) {
            throw new Exception('REST add failed (' . $add['error'] . ')');
        }
        return true;
    }

    /**
     * Give a hotspot account access on the router, picking the working path.
     *
     * Tries the REST API first (the proven path on RouterOS v7) and falls back
     * to the legacy API for routers without REST. Returns null on success or a
     * short error string, so callers can tell the admin the router push failed
     * instead of silently recording a recharge that grants no access.
     *
     * @param array|null $router       Mikrotik::info() row
     * @param array      $plan         tbl_plans row
     * @param array      $customer     ['username' => ..., 'password' => ...]
     * @param bool       $keepExisting true = leave an existing router user (and
     *                                 its live session / counters) untouched and
     *                                 only create it when missing
     */
    public static function provisionHotspotUser($router, $plan, $customer, $keepExisting = false)
    {
        if (!$router || empty($router['ip_address'])) {
            return 'router not found';
        }
        try {
            if ($keepExisting) {
                $host  = explode(':', $router['ip_address'])[0];
                $check = self::restRequest(
                    'http://' . $host . '/rest/ip/hotspot/user?name=' . rawurlencode($customer['username']),
                    'GET', null, $router['username'], $router['password']
                );
                if (!$check['ok']) {
                    throw new Exception('REST unreachable (' . $check['error'] . ')');
                }
                if (is_array($check['data']) && count($check['data']) > 0) {
                    return null; // already there, leave it alone
                }
            }
            self::upsertHotspotUserRest($router['ip_address'], $router['username'], $router['password'], $plan, $customer);
            return null;
        } catch (Throwable $restError) {
            $client = self::tryClient($router['ip_address'], $router['username'], $router['password']);
            if (!$client) {
                return 'router unreachable (' . $restError->getMessage() . ')';
            }
            try {
                if ($keepExisting) {
                    $req = new RouterOS\Request('/ip/hotspot/user/print');
                    $req->setArgument('.proplist', '.id');
                    $req->setQuery(RouterOS\Query::where('name', $customer['username']));
                    if ($client->sendSync($req)->getProperty('.id')) {
                        return null;
                    }
                } else {
                    try { self::removeHotspotUser($client, $customer['username']); } catch (Throwable $e) {}
                }
                self::addHotspotUser($client, $plan, $customer);
                return null;
            } catch (Throwable $e) {
                return $e->getMessage();
            }
        }
    }

    /**
     * Push a hotspot account's new login name and/or password to the router
     * (REST, the working path on RouterOS v7). When the password changes, the
     * account's live sessions and remembered-device cookies are removed too:
     * otherwise a device that knew the old password stays online and keeps
     * logging itself back in by cookie without ever being asked for the new one.
     *
     * @param array|null  $router      Mikrotik::info() / tbl_routers row
     * @param string      $name        current login name on the router
     * @param string|null $newPassword null = leave the password alone
     * @param string|null $newName     null = leave the name alone
     * @return string|null null on success (or when the router has no such user,
     *                     which is normal for an account with no active plan),
     *                     else a short error for the admin
     */
    public static function updateHotspotUserRest($router, $name, $newPassword = null, $newName = null)
    {
        if (!$router || empty($router['ip_address'])) {
            return 'router not found';
        }
        $base = 'http://' . explode(':', $router['ip_address'])[0] . '/rest/ip/hotspot/';
        $u = $router['username'];
        $p = $router['password'];

        $found = self::restRequest($base . 'user?name=' . rawurlencode($name), 'GET', null, $u, $p);
        if (!$found['ok']) {
            return 'router unreachable (' . $found['error'] . ')';
        }
        if (!is_array($found['data']) || empty($found['data'][0]['.id'])) {
            return null;
        }

        $changes = [];
        if ($newPassword !== null) $changes['password'] = $newPassword;
        if ($newName !== null && $newName !== $name) $changes['name'] = $newName;
        if ($changes) {
            $set = self::restRequest($base . 'user/' . self::restId($found['data'][0]['.id']), 'PATCH', $changes, $u, $p);
            if (!$set['ok']) {
                return 'router rejected the change (' . $set['error'] . ')';
            }
        }

        if ($newPassword !== null) {
            foreach (['cookie', 'active'] as $what) {
                $rows = self::restRequest($base . $what . '?user=' . rawurlencode($name), 'GET', null, $u, $p);
                if ($rows['ok'] && is_array($rows['data'])) {
                    foreach ($rows['data'] as $row) {
                        if (!empty($row['.id'])) {
                            self::restRequest($base . $what . '/' . self::restId($row['.id']), 'DELETE', null, $u, $p);
                        }
                    }
                }
            }
        }
        return null;
    }

    /**
     * Remove a hotspot login from the router together with its live sessions
     * and remembered-device cookies (REST). Used when a voucher code stops
     * being a login of its own because it was attached to a customer account.
     *
     * @return string|null null on success or if there was nothing to remove
     */
    public static function removeHotspotUserRest($router, $name)
    {
        if (!$router || empty($router['ip_address'])) {
            return 'router not found';
        }
        $base = 'http://' . explode(':', $router['ip_address'])[0] . '/rest/ip/hotspot/';
        $u = $router['username'];
        $p = $router['password'];
        foreach (['cookie' => 'user', 'active' => 'user', 'user' => 'name'] as $what => $key) {
            $rows = self::restRequest($base . $what . '?' . $key . '=' . rawurlencode($name), 'GET', null, $u, $p);
            if (!$rows['ok']) {
                return 'router unreachable (' . $rows['error'] . ')';
            }
            foreach ((array) $rows['data'] as $row) {
                if (!empty($row['.id'])) {
                    self::restRequest($base . $what . '/' . self::restId($row['.id']), 'DELETE', null, $u, $p);
                }
            }
        }
        return null;
    }

    /**
     * A record id ("*1A") as a REST path segment. It must NOT be URL-encoded:
     * RouterOS answers HTTP 500 to "%2A1A", so an encoded DELETE/PATCH silently
     * does nothing. Ids are "*" + hex, so they are safe to send as they are.
     */
    private static function restId($id)
    {
        return preg_replace('/[^*0-9A-Fa-f]/', '', (string) $id);
    }

    /**
     * Minimal RouterOS REST helper using the built-in HTTP stream wrapper
     * (the curl extension is not installed in the app container). Returns
     * ['ok' => bool, 'error' => string, 'data' => mixed].
     */
    private static function restRequest($url, $method, $body, $user, $pass)
    {
        $headers = ['Authorization: Basic ' . base64_encode($user . ':' . $pass)];
        $http = [
            'method'        => $method,
            'timeout'       => 8,
            'ignore_errors' => true, // still read body on 4xx/5xx
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $http['content'] = json_encode($body);
        }
        $http['header'] = implode("\r\n", $headers);

        $ctx  = stream_context_create(['http' => $http]);
        $resp = @file_get_contents($url, false, $ctx);

        // The wrapper populates $http_response_header in local scope.
        $code = 0;
        if (isset($http_response_header[0])
            && preg_match('#HTTP/\S+\s+(\d+)#', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        if ($resp === false && $code === 0) {
            return ['ok' => false, 'error' => 'connection failed', 'data' => null];
        }
        return [
            'ok'    => ($code >= 200 && $code < 300),
            'error' => 'HTTP ' . $code,
            'data'  => json_decode((string) $resp, true),
        ];
    }

    public static function setHotspotUser($client, $user, $pass, $nuser= null){
        $printRequest = new RouterOS\Request('/ip/hotspot/user/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $user));
        $id = $client->sendSync($printRequest)->getProperty('.id');

        $setRequest = new RouterOS\Request('/ip/hotspot/user/set');
        $setRequest->setArgument('numbers', $id);
        $setRequest->setArgument('password', $pass);
        $client->sendSync($setRequest);
    }

    /**
     * Return the set of hotspot usernames that have actually been used
     * (logged in at least once). A freshly created voucher user has zero
     * uptime and zero bytes transferred; the moment a customer redeems it at
     * the captive portal those counters become non-zero. Used to reconcile
     * voucher status back into the billing database, since portal redemptions
     * are consumed on the router directly and never touch the billing flow.
     *
     * @return array Map of username => true for every used hotspot user.
     */
    public static function getUsedHotspotUsers($client)
    {
        $used = [];
        $req = new RouterOS\Request('/ip/hotspot/user/print');
        $req->setArgument('.proplist', 'name,uptime,bytes-in,bytes-out');
        foreach ($client->sendSync($req) as $r) {
            if ($r->getType() !== RouterOS\Response::TYPE_DATA) {
                continue;
            }
            $name = $r->getProperty('name');
            if ($name === null || $name === '') {
                continue;
            }
            $uptime   = (string) $r->getProperty('uptime');
            $bytesIn  = (int) $r->getProperty('bytes-in');
            $bytesOut = (int) $r->getProperty('bytes-out');
            $usedUptime = ($uptime !== '' && $uptime !== '0s' && $uptime !== '00:00:00');
            if ($usedUptime || $bytesIn > 0 || $bytesOut > 0) {
                $used[$name] = true;
            }
        }
        return $used;
    }

    public static function removeHotspotActiveUser($client, $username)
    {
        $onlineRequest = new RouterOS\Request('/ip/hotspot/active/print');
        $onlineRequest->setArgument('.proplist', '.id');
        $onlineRequest->setQuery(RouterOS\Query::where('user', $username));
        $id = $client->sendSync($onlineRequest)->getProperty('.id');

        $removeRequest = new RouterOS\Request('/ip/hotspot/active/remove');
        $removeRequest->setArgument('numbers', $id);
        $client->sendSync($removeRequest);
    }

    public static function setHotspotLimitUptime($client, $username)
    {
        $printRequest = new RouterOS\Request('/ip/hotspot/user/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $id = $client->sendSync($printRequest)->getProperty('.id');

        $setRequest = new RouterOS\Request('/ip/hotspot/user/set');
        $setRequest->setArgument('numbers', $id);
        $setRequest->setArgument('limit-uptime', '00:00:05');
        $client->sendSync($setRequest);
    }

    public static function removePpoeUser($client, $username)
    {
        $printRequest = new RouterOS\Request(
            '/ppp secret print .proplist=name',
            RouterOS\Query::where('name', $username)
        );
        $userName = $client->sendSync($printRequest)->getProperty('name');

        $removeRequest = new RouterOS\Request('/ppp/secret/remove');
        $client(
            $removeRequest
                ->setArgument('numbers', $userName)
        );
    }

    public static function addPpoeUser($client, $plan, $customer)
    {
        $addRequest = new RouterOS\Request('/ppp/secret/add');
        $client->sendSync(
            $addRequest
                ->setArgument('name', $customer['username'])
                ->setArgument('service', 'pppoe')
                ->setArgument('profile', $plan['name_plan'])
                ->setArgument('password', $customer['password'])
        );
    }

    public static function setPpoeUser($client, $user, $pass, $nuser= null){
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $user['username']));
        $id = $client->sendSync($printRequest)->getProperty('.id');

        $setRequest = new RouterOS\Request('/ppp/secret/set');
        $setRequest->setArgument('numbers', $id);
        $setRequest->setArgument('password', $pass);
        $client->sendSync($setRequest);
    }

    public static function disablePpoeUser($client, $username)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $id = $client->sendSync($printRequest)->getProperty('.id');

        $setRequest = new RouterOS\Request('/ppp/secret/disable');
        $setRequest->setArgument('numbers', $id);
        $client->sendSync($setRequest);
    }

    /** Re-enable a previously disabled PPP secret. */
    public static function enablePpoeUser($client, $username)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $id = $client->sendSync($printRequest)->getProperty('.id');
        if (!$id) return;

        $setRequest = new RouterOS\Request('/ppp/secret/enable');
        $setRequest->setArgument('numbers', $id);
        $client->sendSync($setRequest);
    }

    /** Migrate a PPP secret to a different profile (plan change). */
    public static function setPpoeUserProfile($client, $username, $profileName)
    {
        $printRequest = new RouterOS\Request('/ppp/secret/print');
        $printRequest->setArgument('.proplist', '.id');
        $printRequest->setQuery(RouterOS\Query::where('name', $username));
        $id = $client->sendSync($printRequest)->getProperty('.id');
        if (!$id) return;

        $setRequest = new RouterOS\Request('/ppp/secret/set');
        $setRequest->setArgument('numbers', $id);
        $setRequest->setArgument('profile', $profileName);
        $client->sendSync($setRequest);
    }

    public static function removePpoeActive($client, $username)
    {
        $onlineRequest = new RouterOS\Request('/ppp/active/print');
        $onlineRequest->setArgument('.proplist', '.id');
        $onlineRequest->setQuery(RouterOS\Query::where('name', $username));
        $id = $client->sendSync($onlineRequest)->getProperty('.id');

        $removeRequest = new RouterOS\Request('/ppp/active/remove');
        $removeRequest->setArgument('numbers', $id);
        $client->sendSync($removeRequest);
    }

    public static function removePool($client, $name){
        $printRequest = new RouterOS\Request(
            '/ip pool print .proplist=name',
            RouterOS\Query::where('name', $name)
        );
        $poolName = $client->sendSync($printRequest)->getProperty('name');

        $removeRequest = new RouterOS\Request('/ip/pool/remove');
        $client($removeRequest
            ->setArgument('numbers', $poolName)
        );
    }

    public static function addPool($client, $name, $ip_address){
        $addRequest = new RouterOS\Request('/ip/pool/add');
        $client->sendSync($addRequest
            ->setArgument('name', $name)
            ->setArgument('ranges', $ip_address)
        );
    }

    public static function setPool($client, $name, $ip_address){
        $printRequest = new RouterOS\Request(
            '/ip pool print .proplist=name',
            RouterOS\Query::where('name', $name)
        );
        $poolName = $client->sendSync($printRequest)->getProperty('name');

        if(empty($poolName)){
            self::addPool($client, $name, $ip_address);
        }else{
            $setRequest = new RouterOS\Request('/ip/pool/set');
            $client(
                $setRequest
                    ->setArgument('numbers', $poolName)
                    ->setArgument('ranges', $ip_address)
            );
        }
    }


    public static function addPpoePlan($client, $name, $pool, $rate){
        $addRequest = new RouterOS\Request('/ppp/profile/add');
        $client->sendSync(
            $addRequest
                ->setArgument('name', $name)
                ->setArgument('local-address', $pool)
                ->setArgument('remote-address', $pool)
                ->setArgument('rate-limit', $rate)
        );
    }

    public static function setPpoePlan($client, $name, $pool, $rate){
        $printRequest = new RouterOS\Request(
            '/ppp profile print .proplist=name',
            RouterOS\Query::where('name', $name)
        );
        $profileName = $client->sendSync($printRequest)->getProperty('name');
        if(empty($profileName)){
            self::addPpoePlan($client, $name, $pool, $rate);
        }else{
            $setRequest = new RouterOS\Request('/ppp/profile/set');
            $client(
                $setRequest
                    ->setArgument('numbers', $profileName)
                    ->setArgument('local-address', $pool)
                    ->setArgument('remote-address', $pool)
                    ->setArgument('rate-limit', $rate)
            );
        }
    }

    public static function removePpoePlan($client, $name){
        $printRequest = new RouterOS\Request(
            '/ppp profile print .proplist=name',
            RouterOS\Query::where('name', $name)
        );
        $profileName = $client->sendSync($printRequest)->getProperty('name');

        $removeRequest = new RouterOS\Request('/ppp/profile/remove');
        $client(
            $removeRequest
                ->setArgument('numbers', $profileName)
        );
    }
}
