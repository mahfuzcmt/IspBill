{include file="sections/header.tpl"}
<!-- payments: wallet payments matched from SMS + customer TrxID claims -->

<div class="row">
    <div class="col-md-12">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Payments {if $show eq 'pending'}waiting for approval{else}(latest 200){/if}</h3>
                <div class="box-tools pull-right">
                    <a href="{$_url}payments/list&show=pending" class="btn btn-sm {if $show eq 'pending'}btn-primary{else}btn-default{/if}">Pending</a>
                    <a href="{$_url}payments/list&show=all" class="btn btn-sm {if $show neq 'pending'}btn-primary{else}btn-default{/if}">All</a>
                </div>
            </div>
            <div class="box-body table-responsive">
                <table class="table table-bordered table-condensed table-striped">
                    <thead>
                        <tr>
                            <th>TrxID</th>
                            <th>Wallet SMS</th>
                            <th>Customer claim</th>
                            <th>Plan</th>
                            <th>Status</th>
                            <th style="min-width:330px">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $rows as $r}
                            <tr>
                                <td><b>{$r['trxid']|escape}</b><br><small>{$r['provider']|escape}</small></td>
                                <td>
                                    {if $r['sms_at']}
                                        <b>Tk {$r['sms_amount']}</b> from {$r['sms_sender']|default:'?'|escape}
                                        <br><small class="text-muted">SMS from {$r['sms_from']|default:'unknown'|escape}</small>
                                        {if $r['sms_reference']}<br><small>Ref: {$r['sms_reference']|escape}</small>{/if}
                                        <br><small class="text-muted" title="{$r['sms_text']|escape}">{$r['sms_at']|truncate:16:'':true}</small>
                                    {else}
                                        <span class="label label-warning">No SMS received</span>
                                    {/if}
                                </td>
                                <td>
                                    {if $r['customer_id']}
                                        #{$r['customer_id']} {$r['c_username']|escape}<br><small>{$r['c_fullname']|escape}</small>
                                        {if $r['claimed_at']}<br><small class="text-muted">TrxID entered {$r['claimed_at']|truncate:16:'':true}</small>
                                        {else}<br><small class="text-muted">from SMS reference</small>{/if}
                                    {else}
                                        <span class="label label-default">Unknown customer</span>
                                    {/if}
                                </td>
                                <td>{if $r['p_name']}{$r['p_name']|escape}<br><small>Tk {$r['p_price']}</small>{else}-{/if}</td>
                                <td>
                                    {if $r['status'] eq 'applied'}<span class="label label-success">Applied</span>
                                    {elseif $r['status'] eq 'rejected'}<span class="label label-danger">Rejected</span>
                                    {else}<span class="label label-warning">Pending</span>{/if}
                                    {if $r['applied_by']}<br><small>{$r['applied_by']|escape} {$r['applied_at']|truncate:16:'':true}</small>{/if}
                                    {if $r['note']}<br><small class="text-danger">{$r['note']|escape}</small>{/if}
                                </td>
                                <td>
                                    {if $r['status'] eq 'pending'}
                                        <form method="post" action="{$_url}payments/approve" class="form-inline" style="display:inline-block">
                                            <input type="hidden" name="id" value="{$r['id']}">
                                            <input type="text" name="customer" class="form-control input-sm" style="width:105px"
                                                placeholder="Customer ID" value="{if $r['customer_id']}{$r['customer_id']}{/if}">
                                            <select name="plan" class="form-control input-sm" style="width:120px">
                                                <option value="">Current plan</option>
                                                {foreach $plans as $p}
                                                    <option value="{$p['id']}" {if $r['plan_id'] eq $p['id']}selected{/if}>{$p['name_plan']|escape} ({$p['price']})</option>
                                                {/foreach}
                                            </select>
                                            <button class="btn btn-success btn-sm" type="submit"
                                                onclick="return confirm('Recharge this customer for TrxID {$r['trxid']|escape}?{if !$r['sms_at']} No wallet SMS has arrived for it - check your wallet first.{/if}')">Approve</button>
                                        </form>
                                        <form method="post" action="{$_url}payments/reject" style="display:inline-block">
                                            <input type="hidden" name="id" value="{$r['id']}">
                                            <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('Reject TrxID {$r['trxid']|escape}?')">Reject</button>
                                        </form>
                                    {/if}
                                </td>
                            </tr>
                        {foreachelse}
                            <tr><td colspan="6" class="text-center text-muted">Nothing here.</td></tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{if $_admin['user_type'] eq 'Admin'}
<div class="row">
    <div class="col-md-6">
        <div class="panel panel-primary panel-hovered">
            <div class="panel-heading">Numbers customers pay to</div>
            <div class="panel-body">
                <form method="post" action="{$_url}payments/settings-post" class="form-horizontal">
                    {foreach $numbers as $n}
                        <div class="form-group">
                            <label class="col-sm-3 control-label">{$n['label']}</label>
                            <div class="col-sm-8">
                                <input type="text" class="form-control" name="pay_number_{$n['key']}" value="{$n['value']|escape}" placeholder="01XXXXXXXXX">
                            </div>
                        </div>
                    {/foreach}
                    <p class="help-block">Shown on the expired page and the pay page. Leave all empty to keep showing the single
                        number used until now.</p>
                    <label class="checkbox-inline"><input type="checkbox" name="new_token" value="1"> Generate a new SMS forwarder address</label>
                    <br><br>
                    <button class="btn btn-success" type="submit">Save</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="panel panel-primary panel-hovered">
            <div class="panel-heading">How it connects</div>
            <div class="panel-body">
                <p><b>Customer pay page</b><br><code>{$pay_url|escape}</code></p>
                <p><b>SMS forwarder address</b> (keep it secret)<br><code style="word-break:break-all">{$sms_url|escape}</code></p>
                <p class="help-block">Install the Payment SMS app (<code>mobile/payment-sms</code>) on the phone that holds the
                    wallet SIMs and paste that address into it. Only SMS sent by bKash, NAGAD, 16216 (Rocket) or upay can
                    recharge automatically. A "money received" SMS whose reference is a customer ID recharges that customer
                    automatically; anything else waits in the list above.</p>
            </div>
        </div>
    </div>
</div>
{/if}

{include file="sections/footer.tpl"}
