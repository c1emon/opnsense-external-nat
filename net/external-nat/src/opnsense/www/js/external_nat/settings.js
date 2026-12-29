$(function () {
    'use strict';
    const root = $('#en-settings');
    if (!root.length) return;
    const readOnly = $('#enat').attr('data-save') === '0';
    const form = root.find('form').on('submit', event => event.preventDefault());
    const review = $('#en-review'), error = $('#en-error'), result = $('#en-result');
    const fields = {
        families: ['IPv4', 'IPv6'], modes: ['DNAT', 'Firewall'], protocols: ['TCP', 'UDP'],
        addressTypes: ['Static', 'Dynamic', 'Direct'], addressCategories: ['GlobalUnicast', 'Private', 'Shared', 'ULA']
    };
    const sharing = ['Addresses', 'Ports', 'Combined'];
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

    function checkbox(label, on, change) {
        return $('<input type="checkbox">').attr('aria-label', label).prop('checked', on)
            .on('change', function () {
                change(this.checked);
                edited();
            });
    }

    function ruleEditor(rule, index) {
        const box = $('<div class="well well-sm">').appendTo('#en-rules');
        $('<button type="button" class="btn btn-danger btn-xs pull-right">Remove rule</button>')
            .on('click', () => {
                draft.rules.splice(index, 1);
                renderRules();
                edited();
            }).appendTo(box);
        $('<label class="checkbox-inline">').append(checkbox('Enabled', rule.enabled, on => rule.enabled = on), ' Enabled').appendTo(box);
        const name = $('<input type="text" class="form-control" required>').val(rule.name)
            .on('input', function () { rule.name = this.value; edited(); });
        $('<div class="form-group">').append($('<label>Rule name</label>').attr('for', 'en-rule-' + index),
            name.attr('id', 'en-rule-' + index)).appendTo(box);
        for (const [key, values] of Object.entries(fields)) {
            const line = $('<div class="form-group">').appendTo(box);
            $('<strong>').text(key === 'addressCategories' ? 'Address categories' :
                key === 'addressTypes' ? 'Address types' : key[0].toUpperCase() + key.slice(1)).appendTo(line);
            for (const value of values) {
                const control = checkbox(value, rule[key].includes(value), on => {
                    rule[key] = on ? rule[key].concat(value) : rule[key].filter(v => v !== value);
                });
                line.append(' ', $('<label class="checkbox-inline">').append(control, value));
            }
        }
        const row = $('<div class="clearfix">').appendTo(box);
        for (const key of ['externalCIDRs', 'targetCIDRs', 'externalPorts', 'targetPorts']) {
            const id = 'en-' + key + '-' + index;
            const label = (key.startsWith('external') ? 'External' : 'Target') + (key.endsWith('Ports') ? ' ports' : ' CIDRs');
            const input = $('<input type="text" class="form-control">').attr('id', id).prop('required', key === 'externalPorts')
                .val((rule[key] || []).join(', ')).on('input', function () {
                    if (this.value.trim()) rule[key] = this.value.split(',').map(value => value.trim());
                    else delete rule[key];
                    edited();
                });
            $('<div class="col-sm-6 form-group">').append($('<label>').attr('for', id).text(label), input).appendTo(row);
        }
    }

    function renderRules() {
        $('#en-rules').empty();
        draft.rules.forEach(ruleEditor);
    }

    $('#en-add').on('click', () => {
        draft.rules.push({
            name: '', enabled: false, families: ['IPv4'], modes: ['DNAT'], protocols: ['TCP'],
            addressTypes: ['Static'], addressCategories: ['GlobalUnicast'], externalPorts: []
        });
        renderRules();
        $('#en-rules input[required]').filter('[id^="en-rule-"]').last().trigger('focus');
        edited();
    });

    function renderSharing() {
        const table = $('#en-sharing').empty();
        for (const family of fields.families) {
            for (const addressType of ['Static', 'Dynamic']) {
                for (const protocol of fields.protocols) {
                    const label = [family, addressType, protocol].join(' · ');
                    const row = $('<tr>').append($('<th scope="row">').text(label)).appendTo(table);
                    const profile = draft.sharing.find(p => p.family === family && p.addressType === addressType &&
                        p.protocol === protocol) || {family, mode: 'DNAT', protocol, addressType, multipleExternalEntries: []};
                    for (const mode of sharing) {
                        const control = checkbox(label + ' ' + mode, profile.multipleExternalEntries.includes(mode), on => {
                            const list = profile.multipleExternalEntries;
                            profile.multipleExternalEntries = on ? list.concat(mode) : list.filter(v => v !== mode);
                            if (on && !draft.sharing.includes(profile)) draft.sharing.push(profile);
                            if (!profile.multipleExternalEntries.length) draft.sharing = draft.sharing.filter(p => p !== profile);
                        });
                        row.append($('<td>').append(control));
                    }
                }
            }
        }
    }

    form.find('input[name]').on('input', function () {
        draft[this.name] = this.type === 'number' ? this.valueAsNumber : this.value;
        edited();
    });

    function load(data) {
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
        renderRules();
        renderSharing();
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
        const revisionKnown = typeof data.revision === 'string' && /^(0|[1-9][0-9]*)$/.test(data.revision);
        result.empty().append($('<h4>').text('Committed · Revision ' + (revisionKnown ? data.revision : 'unavailable')));
        showImpact(result, data);
        const recalc = data.recalculation;
        const check = data.withdrawalCheck;
        const pending = !revisionKnown || !['Checked', 'NotRun'].includes(check) || !Array.isArray(data.risks) || data.risks.length ||
            (data.rebindRequired && (!recalc || !Array.isArray(recalc.risks) || recalc.risks.length || recalc.error));
        result.attr('class', pending ? 'alert alert-warning' : 'alert alert-success');
        function risks(title, items) {
            result.append($('<p>').text(title + ': ' + (!Array.isArray(items) ? 'Unknown' :
                items.length ? items.map(item => [item.scope, item.reason, ...(item.mappingIds || [])].join(' · ')).join(', ') :
                    'No risks reported')));
        }
        result.append($('<p>').text('Withdrawal PF check: ' + (check === 'NotRun' ? 'Not run (no withdrawal tasks)' :
            check === 'Checked' ? 'Checked' : 'Unconfirmed')));
        risks('Outstanding risks after commit', data.risks);
        if (recalc?.error) result.append($('<p>').text('Recalculation unconfirmed: ' + recalc.error));
        else if (data.rebindRequired) risks('Recalculation', recalc?.risks);
        else result.append('<p>Recalculation not requested.</p>');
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
