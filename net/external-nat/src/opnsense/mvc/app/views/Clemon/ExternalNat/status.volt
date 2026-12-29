<section id="en-status">
    <style>
        #en-status { overflow-wrap: anywhere }
        #en-status .en-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 14px 0 }
        #en-status .en-bar h3 { margin: 0 auto 0 0 }
        #en-status .en-bar label { margin: 0 }
        #en-status dl { padding: 15px; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(190px, 100%), 1fr)); gap: 15px; margin: 0 }
        #en-status .list-group-item a { display: inline-block; margin-left: 6px }
        #en-status .list-group-item strong { display: block }
        #en-status dd { margin-top: 3px }
        #en-status .en-wide { grid-column: 1 / -1 }
    </style>
    <div class="en-bar">
        <h3>Status</h3>
        <span id="en-read" class="text-muted">Reading status…</span>
        <label><input id="en-auto" type="checkbox" checked> Auto-refresh (15 s)</label>
        <button type="button" class="btn btn-default" id="en-refresh">Refresh</button>
    </div>
    <div id="en-error" role="alert"></div>
    <div id="en-status-data"></div>
</section>
