// Use the native jQuery setup so browser requests carry the OPNsense CSRF header.
window.ENat = (() => {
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
                const message = xhr.responseJSON?.error?.code || 'Response unavailable';
                reject(Object.assign(new Error(message), {status: xhr.status}));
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

    return {api, notice, poll};
})();

$(function () {
    $('#en-stop').on('click', async function () {
        if (!confirm('Disable the entire gateway and withdraw all managed entries? Re-enabling will not restore stopped mappings.')) return;
        this.disabled = true;
        const target = '#en-stop-result';
        ENat.notice(target, 'warning', 'Emergency disable requested. Persistence and withdrawal are not yet confirmed.');
        try {
            const data = await ENat.api('maintenance/disable', {});
            const persisted = data.accepted === true && data.protection?.emergencyDisabled === true;
            const clear = persisted && data.protection.complete && data.risks?.length === 0;
            ENat.notice(target, clear ? 'success' : 'warning', (persisted ? 'Disable persisted. ' : 'Disable unconfirmed. ')
                + (clear ? 'No pending risks reported.' : 'Check remaining risks and isolate the gateway if needed.'));
        } catch (error) {
            ENat.notice(target, 'danger', error.message + '. Disable outcome unknown. Check locally and isolate if necessary.');
        } finally {
            this.disabled = false;
        }
    });
});
