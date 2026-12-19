<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
<title>বিল পরিশোধ — {$company|escape}</title>
<link rel="shortcut icon" href="/ui/ui/images/logo.png" type="image/x-icon">
<style>
  :root { --brand:#0F2742; --accent:#E8900A; --bad:#DC2626; --good:#15803D; --card:#FFFFFF; --soft:#F1F5F9; --ink:#0F2742; --muted:#64748B; }
  * { box-sizing: border-box }
  html, body { margin: 0; padding: 0; }
  body { min-height:100vh; font-family: 'Hind Siliguri','Noto Sans Bengali','Segoe UI',Roboto,sans-serif; color: var(--ink);
         background: linear-gradient(135deg,#0A1928 0%,#0F2742 60%,#1E3A5F 100%); padding: 20px 14px; }
  .card { max-width: 640px; margin: 12px auto; background: var(--card); border-radius: 16px; box-shadow: 0 30px 60px rgba(0,0,0,.4); overflow: hidden; }
  .top { background: var(--brand); color:#fff; padding: 22px 26px; }
  .top h1 { margin:0 0 4px; font-size: 22px; }
  .top .sub { opacity: .85; font-size: 14px; }
  .body { padding: 22px 26px; line-height: 1.65; font-size: 16px; }
  .msg { border-radius: 10px; padding: 14px 16px; margin: 0 0 18px; font-weight: 600; }
  .msg.ok { background:#DCFCE7; color: var(--good); border:1px solid #86EFAC; }
  .msg.pending { background:#FEF9C3; color:#854D0E; border:1px solid #FDE047; }
  .msg.error { background:#FEE2E2; color: var(--bad); border:1px solid #FCA5A5; }
  .id-row { background: var(--soft); border-left: 4px solid var(--accent); padding: 12px 16px; border-radius: 8px; margin: 0 0 16px; }
  .id-row .label { color: var(--muted); font-size: 13px; display:block; }
  .id-row .value { font-weight: 700; font-size: 26px; font-family: Consolas,monospace; color: var(--brand); }
  .id-row .meta { font-size: 14px; color: var(--muted); margin-top: 4px; }
  .pay { background:#FFF6E6; border:1px solid var(--accent); border-radius: 10px; padding: 16px; margin: 0 0 18px; }
  .pay h3, .form h3 { margin:0 0 10px; font-size: 18px; color: var(--brand); }
  .num { display:flex; justify-content:space-between; align-items:center; gap:10px; padding: 8px 0; border-bottom: 1px dashed #E5C99A; }
  .num:last-of-type { border-bottom: 0 }
  .num b { font-size: 14px; }
  .num a { font-size: 22px; font-weight: 700; color: var(--bad); text-decoration:none; font-family: Consolas,monospace; letter-spacing: 1px; }
  ol.steps { padding-left: 22px; margin: 12px 0 0; }
  ol.steps li { margin-bottom: 5px; }
  .hl { color: var(--bad); font-weight: 700; }
  .form { border:1px solid #CBD5E1; border-radius: 10px; padding: 16px; }
  label { display:block; font-weight: 600; font-size: 14px; margin: 10px 0 5px; }
  input[type=text], input[type=tel], select { width:100%; padding: 12px; font-size: 16px; border: 2px solid #CBD5E1; border-radius: 8px; font-family: inherit; }
  input:focus, select:focus { outline: none; border-color: var(--accent); }
  .trx { text-transform: uppercase; letter-spacing: 2px; font-family: Consolas,monospace; }
  button { width:100%; margin-top: 16px; padding: 14px; font-size: 18px; font-weight: 700; color:#fff; background: var(--good); border:0; border-radius: 10px; cursor:pointer; font-family: inherit; }
  .hint { font-size: 13px; color: var(--muted); margin-top: 5px; }
  .footer { padding: 14px 26px; background: var(--soft); color: var(--muted); font-size: 14px; text-align:center; }
  .footer a { color: var(--brand); font-weight: 700; text-decoration: none; }
</style>
</head>
<body>
<div class="card">
    <div class="top">
        <h1>বিল পরিশোধ / Pay your bill</h1>
        <div class="sub">{$company|escape}</div>
    </div>
    <div class="body">
        {if $result}<div class="msg {$result['type']}">{$result['text']}</div>{/if}
        {if $not_found}<div class="msg error">এই আইডি পাওয়া যায়নি। আপনার কাস্টমার আইডি বা মোবাইল নম্বর ঠিক করে লিখুন।</div>{/if}

        {if $customer}
            <div class="id-row">
                <span class="label">আপনার কাস্টমার আইডি / Your Customer ID</span>
                <span class="value">{$customer['id']}</span>
                <div class="meta">
                    {$customer['fullname']|escape} &middot; {$customer['username']|escape}
                    {if $plan}<br>প্যাকেজ: {$plan['name_plan']|escape} &middot; বিল: <b>{$plan['price']} টাকা</b>{/if}
                    {if $recharge && $recharge['expiration']}<br>মেয়াদ: {$recharge['expiration']}{/if}
                </div>
            </div>
        {/if}

        {if !$result || $result['type'] eq 'error'}
            <div class="pay">
                <h3>১. সেন্ড মানি করুন / Send Money</h3>
                {foreach $methods as $m}
                    <div class="num"><b>{$m['label']|escape}</b> <a href="tel:{$m['number']|escape}">{$m['number']|escape}</a></div>
                {/foreach}
                <ol class="steps">
                    <li>উপরের নম্বরে <b>Send Money</b> করুন{if $plan} — <span class="hl">{$plan['price']} টাকা</span>{/if}।</li>
                    <li><b>Reference</b>-এ আপনার কাস্টমার আইডি লিখুন{if $customer}: <span class="hl">{$customer['id']}</span>{/if}। তাহলে ইন্টারনেট নিজে থেকেই চালু হয়ে যাবে।</li>
                    <li>কয়েক মিনিটে চালু না হলে, অথবা এজেন্ট থেকে <b>Cash In</b> করলে, নিচে TrxID জমা দিন।</li>
                </ol>
                {if $hotspot_prices}
                    <p style="margin:12px 0 0; font-size:14px"><b>হটস্পট প্যাকেজ:</b>
                        {foreach $hotspot_prices as $hp}{$hp['price']} টাকা = {$hp['name_plan']|escape}{if !$hp@last} &middot; {/if}{/foreach}
                        <br>হটস্পটের জন্য Reference-এ আপনার মোবাইল নম্বর দিন — ঠিক প্যাকেজের টাকা পাঠালে সেটিই চালু হবে।
                        নতুন নম্বরের পাসওয়ার্ড: নম্বরের শেষ ৬ সংখ্যা।</p>
                {/if}
            </div>

            <div class="form">
                <h3>২. পেমেন্ট করেছেন? TrxID জমা দিন</h3>
                <form method="post" action="/index.php?_route=pay/submit" autocomplete="off">
                    <label>কাস্টমার আইডি বা মোবাইল নম্বর</label>
                    <input type="text" name="customer" value="{if $customer}{$customer['id']}{else}{$ref|escape}{/if}" required {if $customer}readonly{/if}>
                    {if $plans}
                        <label>প্যাকেজ</label>
                        <select name="plan" required>
                            <option value="">নির্বাচন করুন</option>
                            {foreach $plans as $p}
                                <option value="{$p['id']}">{$p['name_plan']|escape} — {$p['price']} টাকা</option>
                            {/foreach}
                        </select>
                    {/if}
                    <label>কোন মাধ্যমে পাঠিয়েছেন</label>
                    <select name="provider" required>
                        {foreach $providers as $k => $v}<option value="{$k}">{$v}</option>{/foreach}
                    </select>
                    <label>TrxID / Transaction ID</label>
                    <input type="text" name="trxid" class="trx" maxlength="20" required placeholder="যেমন: 9FG4H7K2LM">
                    <div class="hint">টাকা পাঠানোর পর আপনার ফোনে আসা SMS-এ TrxID লেখা থাকে।</div>
                    <button type="submit">জমা দিন</button>
                </form>
            </div>
        {else}
            <p><a href="/index.php?_route=pay/{if $customer}{$customer['id']}{/if}">&laquo; ফিরে যান</a></p>
        {/if}
    </div>
    <div class="footer">সাহায্যের জন্য কল করুন: <a href="tel:{$support_number|escape}">{$support_number|escape}</a></div>
</div>
</body>
</html>
