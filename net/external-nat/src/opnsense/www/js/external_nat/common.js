// Use the native jQuery setup so browser requests carry the OPNsense CSRF header.
window.ENat = (() => {
    const queryErrors = new Map([
        ['StateBusy', 'External NAT is busy. Retry shortly'],
        ['FilterBusy', 'Firewall operation in progress. Retry after it completes'],
        ['StorageBusy', 'External NAT database is busy. Recheck shortly'],
        ['StorageUnavailable', 'Storage unavailable. Check storage and permissions before making changes'],
        ['StateInvalid', 'Invalid External NAT state. Stop changes and verify storage and protection']
    ]);
    function api(path, body) {
        return new Promise((resolve, reject) => {
            $.ajax({
                url: '/api/external_nat/' + path,
                type: body === undefined ? 'GET' : 'POST',
                dataType: 'json',
                contentType: 'application/json',
                data: JSON.stringify(body), processData: false, timeout: 55000
            }).done(data => {
                if (!data || typeof data !== 'object' || data.error) {
                    reject(new Error('Unconfirmed response'));
                } else {
                    resolve(data);
                }
            }).fail(xhr => {
                const query = ['management/status', 'management/mappings', 'management/detail'].includes(path);
                const code = query && xhr.status >= 500 && xhr.status !== 503 ? undefined : xhr.responseJSON?.error?.code;
                const message = query && xhr.status >= 500
                    ? queryErrors.get(code) || 'Evidence incomplete. Check the device logs'
                    : code || 'Response unavailable';
                reject(Object.assign(new Error(message), {status: xhr.status, code}));
            });
        });
    }

    function notice(element, kind, message) {
        $(element).empty().append($('<div>', {class: 'alert alert-' + kind}).text(message));
    }
    // Coalesce user refreshes during a request. Timer starts after completion.
    function poll(seconds, refresh, checkbox) {
        const toggle = $(checkbox);
        let timer, running = false, queued = false;
        function enabled() { return !document.hidden && toggle.prop('checked'); }
        function schedule() {
            clearTimeout(timer);
            if (enabled() && !running) timer = setTimeout(update, seconds * 1000);
        }
        async function update() {
            clearTimeout(timer);
            if (running) {
                queued = true;
                return;
            }
            running = true;
            try {
                do {
                    queued = false;
                    await refresh();
                } while (queued && !document.hidden);
            } finally {
                running = false;
                schedule();
            }
        }
        const resume = () => enabled() ? update() : clearTimeout(timer);
        toggle.on('change', resume);
        document.addEventListener('visibilitychange', resume);
        if (!document.hidden) Promise.resolve().then(update);
        return update;
    }

    function header(state) {
        const summary = $('#en-gateway-summary');
        const constraints = [
            state.disabling && 'Disable pending', state.emergencyDisabled && 'Disabled',
            state.retiring && 'Retiring', state.rollbackId && 'Rollback protection',
            state.incidents?.length && 'Incident', state.saveFailed && 'Save failed',
            state.policyUnreadable && 'Policy unreadable'
        ].filter(Boolean);
        summary.text(['External NAT ' + (state.pluginVersion || 'Unknown'), 'OPNsense ' + (state.platformVersion || 'Unknown'),
            state.compatibility || 'Unknown',
            state.health || 'Health unknown', ...constraints, 'Read ' + new Date().toLocaleTimeString()].join(' · '));
    }
    return {api, notice, poll, header};
})();

// A dated summary for secondary pages. Let their initial read finish first.
$(function () {
    const summary = $('#en-gateway-summary');
    // Status and Maintenance render the header from their own status request.
    if (!summary.length || $('#en-setup, #en-status-data').length) return;
    let generation = 0;
    $(document).on('enat-stopping enat-disabled enat-verifying', () => {
        generation++;
        summary.text('Protection may have changed. Refresh status.');
    });
    ENat.refreshHeader = () => readHeader(generation);
    async function readHeader(ticket) {
        if (ticket !== generation) return;
        try {
            const state = await ENat.api('management/status');
            if (ticket === generation) ENat.header(state);
        } catch {
            if (ticket === generation) summary.text('Gateway summary unavailable. Check Status before making changes.');
        }
    }
    setTimeout(() => {
        if ($.active) $(document).one('ajaxStop', () => readHeader(0));
        else readHeader(0);
    }, 0);
});
