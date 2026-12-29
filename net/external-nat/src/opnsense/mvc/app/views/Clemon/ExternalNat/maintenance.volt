<section id="en-maint" style="overflow-wrap:anywhere">
    <h3>Gateway maintenance</h3>
    <div id="en-action-result" role="alert"></div>
    <fieldset>
        <p><button type="button" id="en-review" class="btn btn-default">Refresh status</button></p>
        <div id="en-state" role="status"></div>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Withdrawals and recovery</strong></div>
            <div class="panel-body">
                <p>The gateway retries registered withdrawals only. Review <a href="/ui/external_nat/index/mappings?risk=Withdraw">pending mappings</a> and verify actual firewall state before releasing resources.</p>
                <p><button type="button" class="btn btn-default" id="en-retry" disabled>Retry withdrawals…</button></p>
                <p>Clear emergency disable only after withdrawal and per-mapping restrictions are verified. Other protections remain. The controller must review all mappings and explicitly restore each stopped mapping.</p>
                <button type="button" class="btn btn-warning" id="en-enable" disabled>Clear emergency disable…</button>
            </div>
        </div>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Orphan cleanup</strong></div>
            <div class="panel-body">
                <p>Requires persisted emergency disable. Only a single Stopped or Deleting mapping and its residual entries can be removed. Keep the VIP reserved until the controller confirms cleanup.</p>
                <form id="en-find">
                    <label for="en-search">Search mappings</label>
                    <div class="input-group">
                        <input type="search" id="en-search" maxlength="128" class="form-control">
                        <span class="input-group-btn"><button class="btn btn-default" disabled>Search</button></span>
                    </div>
                </form>
                <div id="en-options"></div>
                <div id="en-selected" aria-live="polite"></div>
            </div>
        </div>
        <div class="panel panel-default">
            <div class="panel-heading"><strong>Retirement · Permanent action</strong></div>
            <div class="panel-body">
                <p>Persistently block new openings and withdraw all entries. Continue monitoring, cleanup and handover. Starting retirement does not authorize uninstall.</p>
                <p><label><input type="checkbox" id="en-retire-consent" disabled> I confirm permanent retirement of this gateway and withdrawal of all entries.</label></p>
                <button type="button" class="btn btn-danger" id="en-retire" disabled>Start retirement…</button>
            </div>
        </div>
    </fieldset>
</section>
