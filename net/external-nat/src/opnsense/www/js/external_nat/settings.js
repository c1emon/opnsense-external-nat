$(function () {
    'use strict';
    const root = $('#en-settings');
    if (!root.length) return;
    const readOnly = $('#enat').attr('data-save') !== '1';
    const form = root.find('form').on('submit', event => event.preventDefault());
    const review = $('#en-review'), error = $('#en-error'), result = $('#en-result');
    const copy = value => JSON.parse(JSON.stringify(value));
    let base, draft, checked, busy = false, stale = false, generation = 0;

    function archive() {
        result.removeAttr('class');
        ENat.archiveReceipt(result);
    }

    $(document).on('enat-stopping enat-disabled', () => {
        generation++;
        checked = null;
        stale = true;
        review.empty();
        archive();
        refresh();
    });

    function dirty() {
        return draft && JSON.stringify(base) !== JSON.stringify(draft);
    }

    window.addEventListener('beforeunload', event => {
        if (dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    function refresh() {
        form.find('fieldset').prop('disabled', busy || !base || stale || readOnly);
        $('#en-reload').prop('disabled', busy || $('#en-stop').prop('disabled') === true);
        $('#en-check').prop('disabled', !dirty());
        $('#en-state').text(busy ? ' Working…' : readOnly ? ' Read-only access' : stale ? ' Reload required' :
            checked ? ' Ready for review' : dirty() ? ' Unsaved draft' : '');
    }

    function edited() {
        checked = null;
        review.empty();
        error.empty();
        refresh();
    }

    const renderEditor = ENat.settingsEditor(form, edited);

    function load(data) {
        if (!ENat.validRevision(data.configuration?.revision)) {
            stale = true;
            throw new Error('Unknown revision. Reload before editing.');
        }
        if (!Number.isSafeInteger(data.configuration.maxMappings) ||
            !Number.isSafeInteger(data.configuration.maxEndpoints)) {
            stale = true;
            throw new Error('Capacity exceeds browser integer precision. Adjust the limit using the CLI.');
        }
        base = data.configuration;
        draft = copy(base);
        stale = false;
        $('#en-baseline').text('Revision ' + base.revision);
        form.find('input[name]').each(function () { this.value = draft[this.name]; });
        $('#en-interface').prop('readOnly', data.usedMappings !== 0);
        $('#en-used-mappings').text(data.usedMappings + ' declarations in use');
        $('#en-used-endpoints').text(data.usedEndpoints + ' endpoints in use');
        renderEditor(draft);
        edited();
    }

    function differences(container, original, proposed) {
        const table = $('<table class="table table-bordered table-condensed">')
            .append('<thead><tr><th>Field</th><th>Stored</th><th>Draft</th></tr></thead>');
        const rows = $('<tbody>').appendTo(table);
        for (const key of Object.keys(original)) {
            const array = Array.isArray(original[key]);
            const count = array ? Math.max(original[key].length, proposed[key].length) : 1;
            for (let i = 0; i < count; i++) {
                const values = [original, proposed].map(item => JSON.stringify(array ? item[key][i] : item[key], null, 2));
                if (values[0] === values[1]) continue;
                const row = $('<tr>').append($('<th>').text(array ? key + ' #' + (i + 1) : key)).appendTo(rows);
                for (const value of values) row.append($('<td>').append($('<pre>').text(value ?? '—')));
            }
        }
        container.append($('<div class="table-responsive">').append(table));
    }

    function showImpact(container, response) {
        for (const [key, title] of [['affected', 'Affected mappings'], ['stopped', 'Stops'], ['withdrawals', 'Withdrawals requested']]) {
            const ids = response[key];
            container.append($('<p>').append($('<strong>').text(title + ' (' + ids.length + ') '),
                $('<span>').text(ids.join(', '))));
        }
        if (!response.committed) {
            const expected = response.rebindRequired === true ? 'Yes' :
                response.rebindRequired === false ? 'No' : 'Determined after withdrawal';
            container.append($('<p>').text('Recalculation expected: ' + expected));
        }
    }

    function report(data) {
        const revisionKnown = ENat.validRevision(data.revision);
        result.empty().append($('<h4>').text('Committed · Revision ' + (revisionKnown ? data.revision : 'unavailable')));
        showImpact(result, data);
        const recalc = data.recalculation;
        const check = data.withdrawalCheck;
        const pending = !revisionKnown || !['Checked', 'NotRun'].includes(check) || !Array.isArray(data.risks) || data.risks.length ||
            (data.rebindRequired && (!recalc || !Array.isArray(recalc.risks) || recalc.risks.length || recalc.error));
        result.attr('class', pending ? 'alert alert-warning' : 'alert alert-success');
        result.append($('<p>').text('Withdrawal PF check: ' + (check === 'NotRun' ? 'Not run (no withdrawal tasks)' :
            check === 'Checked' ? 'Checked' : 'Unconfirmed')));
        ENat.renderRisks(result, 'Outstanding risks after commit', data.risks);
        if (data.rebindRequired) {
            if (recalc?.error) result.append($('<p>').text('Recalculation unconfirmed: ' + recalc.error));
            ENat.renderRisks(result, 'Recalculation', recalc?.risks);
        } else {
            result.append('<p>Recalculation not requested.</p>');
        }
        if (pending) result.append('<strong>Check outstanding risks before proceeding. Do not repeat the commit.</strong>');
        result[0].scrollIntoView();
        return revisionKnown;
    }

    async function request(action) {
        if (busy) return;
        busy = true;
        error.empty();
        refresh();
        try {
            const ticket = generation;
            await action(() => ticket === generation);
        } catch (failure) {
            error.append($('<p class="alert alert-danger">').text(failure.message));
            if (draft && (stale || failure.message === 'StaleRevision')) {
                stale = true;
                checked = null;
                review.empty();
                error.append('<p>Draft retained. Compare with current settings, reload and reconcile changes before another preflight.</p>');
                try {
                    const current = await window.ENat.api('settings/get');
                    differences(error, current.configuration, draft);
                } catch (readError) {
                    error.append($('<p>').text('Read-back failed: ' + readError.message));
                }
            }
            error.trigger('focus');
        } finally {
            busy = false;
            refresh();
        }
    }

    function reload() {
        if (dirty() && !window.confirm('Discard this draft and read the latest policy?')) return;
        request(async current => {
            const latest = await window.ENat.api('settings/get');
            if (!current()) return;
            load(latest);
            result.empty().removeAttr('class');
        });
    }

    function commit() {
        if (readOnly || !checked || stale || busy || JSON.stringify(checked) !== JSON.stringify(draft)) return;
        request(async current => {
            archive();
            const confirmed = checked;
            checked = null;
            review.empty();
            let data;
            try {
                data = await window.ENat.api('settings/commit', confirmed);
                if (data.committed !== true) throw new Error('Incomplete response');
            } catch (failure) {
                if (!failure.status || failure.status >= 500) {
                    stale = true;
                    throw new Error('Commit outcome unknown. Check current settings before retrying. ' + failure.message);
                }
                throw failure;
            }
            stale = true;
            const revisionKnown = report(data);
            if (!current()) {
                archive();
                return;
            }
            if (!revisionKnown) {
                throw new Error('Policy committed. Revision unavailable. Reload before editing. Do not repeat the commit.');
            }
            base = copy(confirmed);
            base.revision = draft.revision = data.revision;
            try {
                const latest = await window.ENat.api('settings/get');
                if (current()) load(latest);
            } catch (failure) {
                throw new Error('Policy committed. Reload failed: ' + failure.message);
            }
        });
    }

    $('#en-check').on('click', () => {
        if (readOnly || busy || stale || !dirty() || !form[0].reportValidity()) return;
        edited();
        request(async current => {
            const candidate = copy(draft);
            const data = await window.ENat.api('settings/preflight', candidate);
            if (!current()) return;
            if (data.revision !== base.revision) throw new Error('StaleRevision');
            if (JSON.stringify(candidate) !== JSON.stringify(draft)) return;
            review.append($('<h4>').text('Review changes · Revision ' + data.revision));
            differences(review, base, candidate);
            showImpact(review, data);
            review.append('<p>Withdrawal, PF verification and recalculation outcomes are known only after commit.</p>');
            review.append($('<button type="button" class="btn btn-danger">Confirm &amp; commit now</button>').on('click', commit));
            checked = candidate;
            review.trigger('focus');
        });
    });
    $('#en-reload').on('click', reload);
    reload();
});
