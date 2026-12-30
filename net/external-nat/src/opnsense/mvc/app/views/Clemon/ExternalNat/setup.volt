<section id="en-setup">
    <h3>Firewall integration</h3>
    <div id="en-setup-result" role="status"></div>
    <details id="en-new" class="panel panel-default">
        <summary class="panel-heading"><strong>New installation only</strong> — Initialize storage here. Never recreate missing storage on an existing gateway.</summary>
        <div class="panel-body">
            <p>Initialize only on a new gateway. Missing storage can mean data loss. If previously deployed, isolate the gateway and investigate the independent SQLite backup before proceeding.</p>
            <label><input type="checkbox" id="en-fresh"> I confirm this is a new deployment with no previous mapping obligations.</label>
            <p><button type="button" id="en-init" class="btn btn-default" disabled>Initialize storage</button></p>
        </div>
    </details>
    <div class="panel panel-default">
        <div class="panel-heading"><strong>Deployment checks</strong></div>
        <div class="panel-body">
            <dl class="dl-horizontal">
                <dt>SQLite revision</dt><dd id="en-revision">Unknown</dd>
                <dt>Interface</dt><dd id="en-interface-name">Unknown</dd>
                <dt>Protection</dt><dd id="en-protected">Unknown</dd>
                <dt>Anchor name</dt><dd id="en-availability">Unknown</dd>
                <dt>Registration</dt><dd id="en-registration">Unknown</dd>
                <dt>PF hooks</dt><dd id="en-hooks">Not checked</dd>
                <dt>Independent calls</dt><dd id="en-independent">Not checked</dd>
            </dl>
            <p class="help-block">Counts cover standard independent RDR and filter calls. Review their rules separately.
                Reserve WAN ports and VIPs across plugins. A redirect to an IPv6 Firewall target can use its pass rule.</p>
            <button type="button" class="btn btn-default" id="en-check">Verify integration</button>
            <button type="button" class="btn btn-default" id="en-register" disabled>Register anchors</button>
            <button type="button" class="btn btn-primary" id="en-apply" disabled>Reload firewall…</button>
        </div>
    </div>
</section>
