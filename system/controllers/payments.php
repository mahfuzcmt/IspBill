<?php
/**
 * Admin: payments received on the personal wallet numbers.
 * Lists what the forwarded SMS and the customers' TrxID claims produced, and
 * lets an admin approve / assign / reject the ones that did not match on
 * their own. Also holds the pay-to numbers and the SMS forwarder address.
 */
_admin();
$ui->assign('_title', 'Payments');
$ui->assign('_system_menu', 'prepaid');

$action = isset($routes['1']) ? $routes['1'] : 'list';
$admin = Admin::_info();
$ui->assign('_admin', $admin);

if ($admin['user_type'] != 'Admin' and $admin['user_type'] != 'Sales') {
    r2(U . 'dashboard', 'e', $_L['Do_Not_Access']);
}

require_once 'system/autoload/PEAR2/Autoload.php';

$saveSetting = function ($key, $value) {
    $d = ORM::for_table('tbl_appconfig')->where('setting', $key)->find_one();
    if (!$d) {
        $d = ORM::for_table('tbl_appconfig')->create();
        $d->setting = $key;
    }
    $d->value = $value;
    $d->save();
};

switch ($action) {
    case 'approve':
        // Recharge the customer for this payment. The admin may name the
        // customer (when the SMS had no usable reference) and the plan.
        $row = ORM::for_table('tbl_manual_payments')->find_one((int) _post('id'));
        if (!$row || $row['status'] !== 'pending') {
            r2(U . 'payments/list', 'e', 'That payment is not waiting for approval.');
        }
        $ref = trim((string) _post('customer'));
        $customer = $ref !== '' ? ManualPayment::findCustomer($ref)
                  : (!empty($row['customer_id']) ? ORM::for_table('tbl_customers')->find_one($row['customer_id']) : null);
        if (!$customer) {
            r2(U . 'payments/list', 'e', 'TrxID ' . $row['trxid'] . ': enter a valid customer ID, username or mobile number.');
        }
        $planId = (int) _post('plan');
        $plan = $planId ? ORM::for_table('tbl_plans')->where('enabled', '1')->find_one($planId) : ManualPayment::planFor($customer);
        if (!$plan) {
            r2(U . 'payments/list', 'e', 'TrxID ' . $row['trxid'] . ': ' . $customer['username'] . ' has no current plan - choose one.');
        }
        $row->customer_id = $customer['id'];
        $row->plan_id     = $plan['id'];
        $row->save();
        $res = ManualPayment::apply($row, $admin['username']);
        if ($res !== true) {
            r2(U . 'payments/list', 'e', 'TrxID ' . $row['trxid'] . ' NOT applied: ' . $res);
        }
        r2(U . 'payments/list', 's', 'TrxID ' . $row['trxid'] . ': ' . $customer['username'] . ' recharged with ' . $plan['name_plan'] . '.');
        break;

    case 'reject':
        $row = ORM::for_table('tbl_manual_payments')->find_one((int) _post('id'));
        if (!$row || $row['status'] !== 'pending') {
            r2(U . 'payments/list', 'e', 'That payment is not waiting for approval.');
        }
        $row->status     = 'rejected';
        $row->applied_at = date('Y-m-d H:i:s');
        $row->applied_by = $admin['username'];
        $row->save();
        _log('Payment ' . $row['trxid'] . ' rejected by ' . $admin['username'], 'Admin', $admin['id']);
        r2(U . 'payments/list', 's', 'TrxID ' . $row['trxid'] . ' rejected.');
        break;

    case 'settings-post':
        if ($admin['user_type'] != 'Admin') {
            r2(U . 'payments/list', 'e', $_L['Do_Not_Access']);
        }
        foreach (array_keys(ManualPayment::$providers) as $key) {
            $n = preg_replace('/[^0-9+]/', '', (string) _post('pay_number_' . $key));
            $saveSetting('pay_number_' . $key, $n);
        }
        if (_post('new_token') === '1') {
            $saveSetting('payment_sms_token', bin2hex(random_bytes(16)));
        }
        _log('[' . $admin['username'] . '] Payment numbers updated', 'Admin', $admin['id']);
        r2(U . 'payments/list', 's', $_L['Settings_Saved_Successfully']);
        break;

    default:
        $show = _post('show') ?: (isset($_GET['show']) ? $_GET['show'] : 'pending');
        $q = ORM::for_table('tbl_manual_payments')->order_by_desc('id')->limit(200);
        if ($show === 'pending') {
            $q->where('status', 'pending');
        }
        $rows = [];
        foreach ($q->find_many() as $r) {
            $row = $r->as_array();
            $c = !empty($row['customer_id']) ? ORM::for_table('tbl_customers')->find_one($row['customer_id']) : null;
            $p = !empty($row['plan_id']) ? ORM::for_table('tbl_plans')->find_one($row['plan_id']) : null;
            $row['c_username'] = $c ? $c['username'] : '';
            $row['c_fullname'] = $c ? $c['fullname'] : '';
            $row['p_name']     = $p ? $p['name_plan'] : '';
            $row['p_price']    = $p ? $p['price'] : '';
            $rows[] = $row;
        }
        if (empty($config['payment_sms_token'])) {
            $config['payment_sms_token'] = bin2hex(random_bytes(16));
            $saveSetting('payment_sms_token', $config['payment_sms_token']);
        }
        $numbers = [];
        foreach (ManualPayment::$providers as $key => $label) {
            $numbers[] = ['key' => $key, 'label' => $label, 'value' => isset($config['pay_number_' . $key]) ? $config['pay_number_' . $key] : ''];
        }
        $ui->assign('rows', $rows);
        $ui->assign('show', $show);
        $ui->assign('numbers', $numbers);
        $ui->assign('plans', ORM::for_table('tbl_plans')->where('enabled', '1')->order_by_asc('type')->find_many());
        $ui->assign('sms_url', APP_URL . '/index.php?_route=api/payment-sms&token=' . $config['payment_sms_token']);
        $ui->assign('pay_url', APP_URL . '/index.php?_route=pay');
        $ui->display('payments.tpl');
        break;
}
