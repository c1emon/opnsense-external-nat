<section id="en-list">
    <style>
        #en-list { overflow-wrap: anywhere }
        #en-list .en-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 14px 0 }
        #en-list .en-bar h3, #en-list .en-bar span:first-child { margin: 0 auto 0 0 }
        #en-list .en-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(145px, 100%), 1fr)); gap: 10px }
        #en-list .en-summary { padding: 15px; display: grid; grid-template-columns: 2fr 2fr 1fr 1fr; gap: 12px; align-items: start }
        #en-list .en-grid select { font-weight: normal }
        #en-list .en-summary button { text-align: left; white-space: normal; padding: 0; overflow-wrap: anywhere }
        #en-list .en-summary small, #en-list .en-grid strong { display: block }
        #en-list .panel, #en-list .well { margin-bottom: 8px }
        #en-list .en-detail .en-grid { padding: 10px 0; border-top: 1px solid #ddd }
        @media (max-width: 700px) {
            #en-list .en-summary { grid-template-columns: 1fr 1fr }
            #en-list .en-bar h3 { width: 100% }
        }
    </style>
    <div class="en-bar">
        <h3>Mappings</h3>
        <label><input id="en-auto" type="checkbox" checked> Auto-refresh (30 s)</label>
        <button class="btn btn-default" id="en-refresh" type="button">Refresh</button>
        <button class="btn btn-primary" id="en-verify" type="button">Verify live PF</button>
    </div>
    <p>Refresh reads saved observations. Live verification checks all managed entries and may trigger protection for confirmed violations.</p>
    <div id="en-verified" role="status"></div>
    <form class="well well-sm" autocomplete="off">
        <label for="en-search">Mapping ID, owner, interface, IP or port</label>
        <div class="input-group">
            <input class="form-control" id="en-search" name="search" type="search" maxlength="256">
            <span class="input-group-btn"><button class="btn btn-default" type="submit">Search</button></span>
        </div>
        <div class="en-grid" id="en-filters"></div>
    </form>
    <div id="en-list-error" role="alert"></div>
    <div id="en-revision" role="status"></div>
    <div id="en-asof" role="status"></div>
    <div class="en-bar">
        <span id="en-count"></span>
        <button type="button" id="en-prev" class="btn btn-default" disabled>Previous</button>
        <button type="button" id="en-next" class="btn btn-default" disabled>Next</button>
    </div>
    <div id="en-rows"></div>
</section>
