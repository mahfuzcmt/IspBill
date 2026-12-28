<?php
/**
 * NetPulse entry point.
 *
 * Bare URL (no _route query) → admin login.
 * Everything else falls through to the standard PHPNuxBill router.
 */

// Short public address for customers: /pay, or /pay/<customer ID or mobile>.
$path = rawurldecode((string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH));
if (empty($_GET['_route']) && empty($_POST['_route']) && preg_match('~^/pay(?:/([\w.@+-]*))?/?$~i', $path, $m)) {
    $_GET['_route'] = 'pay' . (!empty($m[1]) ? '/' . $m[1] : '');
}

if (empty($_GET['_route']) && empty($_POST['_route'])) {
    // Bare URL → admin login. Path-only Location header so the browser
    // keeps the current scheme + host (works for any IP / domain / proxy).
    header('Location: index.php?_route=admin', true, 302);
    exit;
}

require('system/boot.php');
App::_run();
