{include file="sections/header.tpl"}
<!-- trial-convert: free-trial user -> paid hotspot customer -->

<div class="row">
    <div class="col-md-12">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">{$trial['name']|escape} &mdash; {$phone}</h3>
                <div class="box-tools pull-right">
                    <a href="{$_url}reports/trial-users" class="btn btn-default btn-sm">&laquo; Trial Users</a>
                </div>
            </div>
            <div class="box-body">
                <div class="row">
                    <div class="col-sm-6">
                        <table class="table table-condensed">
                            <tr><th style="width:40%">Free trials used</th><td>{$trial_times}</td></tr>
                            <tr><th>Last trial</th><td>{$trial['started_at']|truncate:16:'':true}</td></tr>
                            <tr><th>Last device (MAC)</th><td>{$trial['mac']|default:'-'|escape}</td></tr>
                        </table>
                    </div>
                    <div class="col-sm-6">
                        <table class="table table-condensed">
                            <tr>
                                <th style="width:40%">Billing account</th>
                                <td>
                                    {if $c}{$c['username']|escape} <small class="text-muted">(password {$c['password']|escape})</small>
                                    {else}<span class="label label-warning">None yet</span>
                                        <small class="text-muted">created on first activation: login {$phone} / {$new_password}</small>{/if}
                                </td>
                            </tr>
                            <tr>
                                <th>Current plan</th>
                                <td>
                                    {if $b}
                                        {$b['namebp']|escape} ({$b['type']|escape})
                                        {if $live}<span class="label label-success">Active</span>
                                        {else}<span class="label label-danger">Expired</span>{/if}
                                    {else}<span class="label label-default">No plan</span>{/if}
                                </td>
                            </tr>
                            <tr>
                                <th>Valid until</th>
                                <td>{if $b}{$b['expiration']} {$b['time']|truncate:5:''}{else}-{/if}</td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

{if $other_service}
    <div class="alert alert-warning">
        This mobile number belongs to {$b['type']|escape} customer <b>{$c['username']|escape}</b>.
        Manage that account from <a href="{$_url}customers/list">Customers</a> &mdash; it cannot be converted here.
    </div>
{else}
    <div class="row">
        <div class="col-md-4">
            <div class="panel panel-primary panel-hovered">
                <div class="panel-heading">{if $b}Recharge with a plan{else}Convert to paid &mdash; activate a plan{/if}</div>
                <div class="panel-body">
                    <form method="post" action="{$_url}prepaid/trial-convert-post">
                        <input type="hidden" name="phone" value="{$phone}">
                        <input type="hidden" name="mode" value="plan">
                        <div class="form-group">
                            <label>Hotspot plan</label>
                            <select name="plan" class="form-control" required>
                                <option value="">Select plan</option>
                                {foreach $p as $ps}
                                    <option value="{$ps['id']}" {if $b && $b['plan_id'] eq $ps['id']}selected{/if}>
                                        {$ps['name_plan']|escape} &mdash; {$ps['price']} ({$ps['validity']} {$ps['validity_unit']})</option>
                                {/foreach}
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Custom expiry <small class="text-muted">(optional)</small></label>
                            <input type="datetime-local" name="expiry" class="form-control">
                            <p class="help-block">Leave empty to use the plan's validity, counted from now.</p>
                        </div>
                        <button class="btn btn-success" type="submit">Activate plan</button>
                        <p class="help-block">Recorded as a sale at the plan price.</p>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="panel panel-primary panel-hovered">
                <div class="panel-heading">Add a voucher</div>
                <div class="panel-body">
                    <form method="post" action="{$_url}prepaid/trial-convert-post">
                        <input type="hidden" name="phone" value="{$phone}">
                        <input type="hidden" name="mode" value="voucher">
                        <div class="form-group">
                            <label>{$_L['Code_Voucher']}</label>
                            <input type="text" name="code" class="form-control" required autocomplete="off"
                                style="text-transform:uppercase;letter-spacing:2px"
                                placeholder="{$_L['Enter_Voucher_Code']}">
                            <p class="help-block">An unused hotspot voucher. Its plan and validity are applied to this
                                account, and the code stops working as a separate login.</p>
                        </div>
                        <button class="btn btn-success" type="submit">Apply voucher</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="panel panel-primary panel-hovered">
                <div class="panel-heading">Extend validity</div>
                <div class="panel-body">
                    {if $b}
                        <form method="post" action="{$_url}prepaid/trial-convert-post">
                            <input type="hidden" name="phone" value="{$phone}">
                            <input type="hidden" name="mode" value="extend">
                            <div class="form-group">
                                <label>New expiry</label>
                                <input type="datetime-local" name="expiry" class="form-control"
                                    value="{$ext_default}" required>
                                <p class="help-block">Keeps the current plan ({$b['namebp']|escape}) and only moves the
                                    expiry. No sale is recorded.{if !$live} The expired login is restored on the
                                    router.{/if}</p>
                            </div>
                            <button class="btn btn-success" type="submit">Extend</button>
                        </form>
                    {else}
                        <p class="text-muted">Available once this user has a plan &mdash; activate a plan or apply a
                            voucher first.</p>
                    {/if}
                </div>
            </div>
        </div>
    </div>
{/if}

{include file="sections/footer.tpl"}
