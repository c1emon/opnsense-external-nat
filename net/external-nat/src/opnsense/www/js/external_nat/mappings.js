$(function () {
    const filters = $('#en-filters');
    function select(name, label, values, all = true) {
        const control = $('<select>', {class: 'form-control', name});
        if (all) control.append(new Option('All', ''));
        for (const value of values) control.append(new Option(value, value));
        filters.append($('<label>').text(label).append(control));
    }
    select('phase', 'Phase', ['Active', 'Paused', 'Stopped', 'Deleting']);
    select('family', 'Family', ['IPv4', 'IPv6']);
    select('protocol', 'Protocol', ['TCP', 'UDP']);
    select('mode', 'Mode', ['DNAT', 'Firewall']);
    select('addressType', 'Address', ['Dynamic', 'Static', 'Direct']);
    select('risk', 'Risk', ['Withdraw', 'Deviation', 'Restricted', 'Waiting', 'Unknown', 'None']);
    select('sort', 'Sort by', ['mappingId', 'owner', 'interface', 'family', 'protocol', 'mode',
        'addressType', 'phase', 'risk', 'externalPort'], false);
    select('order', 'Order', ['asc', 'desc'], false);
    select('size', 'Page size', [25, 10, 50, 100], false);

    const time = seconds => seconds ? new Date(seconds * 1000).toLocaleString() : 'Unknown';
    const list = values => values.join(', ') || 'None';
    const socket = (ip, port) => !ip || !port ? 'Unknown' : (ip.includes(':') ? '[' + ip + ']' : ip) + ':' + port;
    function retryFields({withdraw, retry}) {
        const fields = {Withdrawal: withdraw ? 'Pending' : 'No pending withdrawal recorded'};
        if (retry) {
            fields[withdraw ? 'Withdrawal retry' : 'Recovery retry'] =
                'failures ' + retry.failures + ' · retry due ' + time(retry.due);
        }
        return fields;
    }

    function grid(fields) {
        const block = $('<div class="en-grid">');
        for (const [label, value] of Object.entries(fields)) {
            block.append($('<div>').append($('<strong>').text(label), document.createTextNode(value)));
        }
        return block;
    }

    function detail({row, fresh, checkedAt}) {
        const m = row.mapping;
        const panel = $('<div class="panel-footer en-detail">');
        panel.append(grid({
            'Mapping version': row.mappingVersion, 'Base revision': row.baseRevision,
            'External': socket(m.externalAddress || 'Dynamic', m.externalPort),
            'Target': socket(m.targetAddress, m.targetPort),
            'Reasons': list(row.reasons), 'Restrictions': list(row.restrictions),
            'Deletion requested': row.phase === 'Deleting' ? 'Yes' : 'No',
            ...retryFields(row)
        }));
        panel.append($('<h4>').text('Endpoints (' + row.endpoints.length + ')'));
        if (!row.endpoints.length) panel.append($('<p>').text('No recorded endpoint attempt.'));
        for (const ep of row.endpoints) {
            const runtime = ep.runtime;
            const current = fresh === true && checkedAt && runtime.checkedAt && runtime.result !== 'Unknown';
            panel.append(grid({
                'Address': socket(ep.address, m.externalPort), 'Category': ep.category,
                'Endpoint version': ep.endpointVersion,
                'Commit': ep.commit.result + (ep.commit.appliedAt ? ' · ' + ep.commit.appliedAt : ''),
                'PF observation': (current ? '' : 'Unknown now · last record: ') + runtime.result
                    + ' · ' + (runtime.checkedAt || 'Unknown time'),
                'Reasons': list(ep.reasons), ...retryFields(ep)
            }));
        }
        for (const wait of row.waiting) {
            panel.append(grid({'Waiting': socket(wait.address, m.externalPort), 'Reason': wait.reason}));
        }
        for (const d of row.deviations) {
            panel.append(grid({
                'Deviation': socket(d.address, d.externalPort), 'Protocol': d.protocol,
                'Target': socket(d.targetAddress, d.targetPort), 'Endpoint version': d.endpointVersion,
                'Withdrawal': d.withdrawal
            }));
        }
        panel.append($('<small>').text('The gateway handles withdrawals. The controller must confirm cleanup before releasing the VIP. '
            + 'Stopped mappings require explicit controller recovery.'));
        return panel;
    }

    let query = {page: 1, size: 25}, revision, expanded, generation = 0, verifyRequested = false;
    // Only accept the enumerated filters used by links from Status.
    const params = new URLSearchParams(location.search);
    for (const name of ['risk', 'phase']) {
        const control = filters.find('select[name=' + name + ']')[0];
        const value = params.get(name);
        if (value && [...control.options].some(option => option.value === value)) {
            control.value = query[name] = value;
        }
    }
    let displayed;
    function pagination() {
        $('#en-prev').prop('disabled', !displayed || displayed.page <= 1);
        $('#en-next').prop('disabled', !displayed || displayed.page * displayed.size >= displayed.total);
        $('#en-rows button').prop('disabled', false);
    }

    function render(data, selected) {
        const rows = $('<div>');
        const focus = $('#en-rows button:focus').data('id');
        for (const row of data.rows) {
            const m = row.mapping;
            const open = m.mappingId === selected?.row.mapping.mappingId;
            const button = $('<button type="button" class="btn btn-link">').data('id', m.mappingId)
                .attr('aria-expanded', String(open)).text((open ? '− ' : '+ ') + m.mappingId);
            const summary = $('<div class="en-summary">').append(
                $('<div>').append(button, $('<small>').text('Owner · ' + (m.metadata?.owner || 'Unknown'))),
                $('<div>').text([m.interface, m.family, m.protocol, m.externalPort].join(' · '))
                    .append($('<small>').text(m.addressType + ' · ' + m.mode))
                    .append($('<small>').text((m.externalAddress || 'Dynamic') + ' → ' + socket(m.targetAddress, m.targetPort))),
                $('<div>').text(row.phase).append($('<small>').text('Endpoints · ' + row.endpointCount)),
                $('<div>').toggleClass('text-danger', !!row.risks.length).text('Risk · ' + list(row.risks))
            );
            const panel = $('<div class="panel panel-default">').append(summary);
            if (open) panel.append(detail(selected));
            rows.append(panel);
        }
        if (!data.rows.length) rows.text('No mappings on this page.');
        $('#en-rows').empty().append(rows);
        if (focus) rows.find('button').filter((_, el) => $(el).data('id') === focus)[0]?.focus({preventScroll: true});
        displayed = {page: data.page, size: data.size, total: data.total};
        $('#en-count').text(data.total + (data.total === 1 ? ' declaration · Page ' : ' declarations · Page ') + data.page + ' of ' + Math.max(1, Math.ceil(data.total / data.size)));
        $('#en-asof').text('Revision ' + data.revision + ' · Retrieved ' + new Date().toLocaleString()
            + ' · PF sample ' + time(data.checkedAt) + ' · Source ' + (data.source || 'unknown') + (data.fresh && data.checkedAt ? '' : ' (historical or unknown)'));
        if (revision !== undefined && revision !== data.revision) {
            ENat.notice('#en-revision', 'warning', 'Revision changed. Reloaded this page. Review earlier pages for changes.');
        }
        revision = data.revision;
        query.page = data.page;
        expanded = selected?.row.mapping.mappingId;
        $('#en-list-error').empty();
    }

    let protectionVersion = 0;
    const verification = $('#en-verified');
    async function verify() {
        const version = protectionVersion;
        const start = performance.now();
        document.dispatchEvent(new Event('enat-verifying'));
        ENat.notice('#en-list-error', 'warning', 'Verification in progress. Displayed data is historical until refreshed.');
        try {
            const data = await ENat.api('management/verify', {});
            const complete = data.fresh === true && data.complete === true && !!data.checkedAt;
            ENat.notice('#en-verified', complete ? 'info' : 'warning',
                'All managed entries · ' + (complete ? 'Sample complete' : 'Verification unconfirmed')
                + ' · Revision ' + data.revision + ' · ' + time(data.checkedAt) + ' · Protection response: ' + data.containment);
        } catch (error) {
            ENat.notice('#en-verified', 'danger', 'All managed entries · Verification unconfirmed. ' + error.message);
        } finally {
            $('#en-verified .alert').append(document.createTextNode(' · ' + ((performance.now() - start) / 1000).toFixed(1) + ' s'));
            if (version !== protectionVersion) ENat.archiveReceipt(verification);
            // Serialize these reads to avoid competing for the same gateway lock.
            else await ENat.refreshHeader?.();
            $('#en-verify').prop('disabled', $('#en-stop').prop('disabled') === true);
        }
    }

    let pending = false;
    const refresh = ENat.poll(30, async () => {
        pending = true;
        const ticket = generation;
        const stale = () => ticket !== generation || document.hidden;
        if (verifyRequested) {
            verifyRequested = false;
            await verify();
            if (stale()) return;
        }
        try {
            const data = await ENat.api('management/mappings', query);
            if (stale()) return;
            let selected;
            if (expanded && data.rows.some(row => row.mapping.mappingId === expanded)) {
                selected = await ENat.api('management/detail', {mappingId: expanded, revision: data.revision});
                if (stale()) return;
                if (selected.revision !== data.revision || selected.row.mapping.mappingId !== expanded
                    || selected.fresh !== data.fresh || selected.sampleId !== data.sampleId) {
                    throw Error('Detail changed. Reload this page.');
                }
            }
            render(data, selected);
        } catch (error) {
            if (!stale()) ENat.notice('#en-list-error', 'danger', 'Refresh failed. Any displayed data is historical. '
                + (error.status === 409 ? 'Revision changed. Reload this page.' : error.message));
        } finally {
            if (ticket === generation) {
                pending = false;
                pagination();
            }
        }
    }, $('#en-auto')[0]);

    function reload() {
        pending = true;
        generation++;
        refresh();
    }
    function page(number) {
        query.page = number;
        expanded = undefined;
        $('#en-prev, #en-next, #en-rows button').prop('disabled', true);
        reload();
    }
    $('#en-list form').on('submit', function (event) {
        event.preventDefault();
        query = Object.fromEntries(new FormData(this));
        query.size = Number(query.size);
        page(1);
    });
    filters.on('change', 'select', () => $('#en-list form').trigger('submit'));
    $('#en-prev').on('click', () => page(displayed.page - 1));
    $('#en-next').on('click', () => page(displayed.page + 1));
    $('#en-rows').on('click', 'button', function () {
        const id = $(this).data('id');
        expanded = expanded === id ? undefined : id;
        reload();
    });
    $('#en-refresh').on('click', reload);
    $(document).on('enat-stopping enat-disabled', event => {
        protectionVersion++;
        generation++;
        verifyRequested = false;
        ENat.archiveReceipt(verification);
        ENat.notice('#en-list-error', 'warning', 'Emergency disable requested. Displayed data is historical. Refresh to update.');
        $('#en-verify').prop('disabled', event.type === 'enat-stopping');
        if (event.type === 'enat-disabled' && !document.hidden) refresh();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) return;
        if (pending) {
            generation++;
            pending = false;
            pagination();
            ENat.notice('#en-list-error', 'warning', 'Refresh interrupted. Displayed data is historical and may not match the filters. Refresh to update.');
        }
        if (!verifyRequested) return;
        verifyRequested = false;
        $('#en-verify').prop('disabled', $('#en-stop').prop('disabled') === true);
        ENat.notice('#en-verified', 'info', 'Verification canceled before it started because the page was hidden.');
    });
    $('#en-verify').on('click', function () {
        this.disabled = true;
        verifyRequested = true;
        ENat.notice('#en-verified', 'info', 'Checking all managed entries…');
        reload();
    });
});
