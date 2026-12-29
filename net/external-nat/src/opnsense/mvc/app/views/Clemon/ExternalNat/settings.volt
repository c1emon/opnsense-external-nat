<section id="en-settings">
    <div class="clearfix">
        <button type="button" id="en-reload" class="btn btn-default pull-right">Discard &amp; reload</button>
        <h3>Local policy <small id="en-baseline"></small></h3>
    </div>
    <p>Changes stay in this tab until you review and commit the entire policy. Saving takes effect immediately.</p>
    <div id="en-result" role="status"></div>
    <form autocomplete="off">
        <fieldset disabled>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Ingress &amp; capacity</strong></div>
                <div class="panel-body">
                    <div class="clearfix">
                        <div class="col-sm-4 form-group">
                            <label for="en-interface">Logical interface</label>
                            <input type="text" id="en-interface" name="interface" class="form-control" pattern="[a-zA-Z][a-zA-Z0-9_]*" required>
                            <small>Locked while declarations exist.</small>
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="en-mappings">Mapping limit</label>
                            <input id="en-mappings" name="maxMappings" type="number" min="0" max="9007199254740991" step="1" class="form-control" required>
                            <small id="en-used-mappings"></small>
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="en-endpoints">Endpoint limit</label>
                            <input id="en-endpoints" name="maxEndpoints" type="number" min="0" max="9007199254740991" step="1" class="form-control" required>
                            <small id="en-used-endpoints"></small>
                        </div>
                    </div>
                    Lower limits retain existing mappings that still meet policy.
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Authorization rules</strong></div>
                <div class="panel-body">
                    <p>Each grant must match in full. Use separate rules for DNAT and IPv6 Firewall / Direct.</p>
                    <p class="alert alert-warning">Direct access requires IPv6, GlobalUnicast and Direct. Restrict it with target CIDRs. Both port lists apply. External CIDRs do not restrict direct access.</p>
                    <p>Separate values with commas. Use a port, a range (443-445) or * for all ports. Blank CIDRs or target ports allow any value in that field.</p>
                    <div id="en-rules"></div>
                    <button id="en-add" type="button" class="btn btn-default">+ Add rule</button>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>DNAT sharing</strong></div>
                <div class="panel-body">
                    Local switches only. Published capabilities also require device qualification and authorization.
                    Selecting both Addresses and Ports does not enable Combined. Combined permits mixed and single forms.
                    Firewall entries cannot share.
                </div>
                <div class="table-responsive">
                    <table class="table table-striped">
                        <thead><tr><th>DNAT profile</th><th>Addresses</th><th>Ports</th><th>Combined</th></tr></thead>
                        <tbody id="en-sharing"></tbody>
                    </table>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Timing</strong></div>
                <div class="panel-body clearfix">
                    <div class="col-sm-6">
                        <label for="en-wait">Dynamic stability wait (seconds)</label>
                        <input id="en-wait" name="stabilitySeconds" type="number" min="1" max="86400" step="1" class="form-control" required>
                        <small>1–86400 · Default 60</small>
                    </div>
                    <div class="col-sm-6">
                        <label for="en-interval">Routine inspection (minutes)</label>
                        <input id="en-interval" name="inspectionMinutes" type="number" min="1" max="1440" step="1" class="form-control" required>
                        <small>1–1440 · Default 1</small>
                    </div>
                </div>
                <div class="panel-footer">Startup, network changes, withdrawals and failure retries run independently.
                    Dynamic grants keep minute sampling active. Dynamic declarations require full checks every minute.</div>
            </div>
            <button id="en-check" type="button" class="btn btn-primary">Preflight changes</button>
            <span id="en-state" role="status"></span>
            <div id="en-review" tabindex="-1"></div>
        </fieldset>
    </form>
    <div id="en-error" tabindex="-1" role="alert"></div>
</section>
