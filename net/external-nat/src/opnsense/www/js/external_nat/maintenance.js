$(function () {
    const controls = $('#en-maint fieldset');
    const state = $('#en-state'), result = $('#en-action-result');
    const options = $('#en-options'), selected = $('#en-selected');
    const {yes, validRevision} = ENat;
    let revision, generation = 0, queued = false;

    function invalidate(message) {
        generation++;
        $('#en-gateway-summary').text(message);
        revision = undefined;
        $('#en-retire-consent').prop('checked', false).prop('disabled', true);
        options.empty();
        selected.empty();
        $('#en-find button,#en-enable,#en-retry,#en-retire').prop('disabled', true);
        ENat.notice(state, 'warning', message);
    }

    const archiveReceipt = () => ENat.archiveReceipt(result);

    async function request(path, body, render, write = false) {
        if (controls.prop('disabled')) return;
        const current = generation;
        controls.prop('disabled', true);
        ENat.syncControls();
        if (path === 'maintenance/enable') ENat.archiveReceipt($('#en-stop-result'));
        if (write) document.dispatchEvent(new Event('enat-maintaining'));
        if (write) ENat.notice(result, 'warning', 'Request in progress. Outcome unknown.');
        try {
            const data = await ENat.api(path, body);
            if (write || current === generation) render(data);
            if (write && current !== generation) archiveReceipt();
        } catch (error) {
            if (write) ENat.notice(result, 'danger', error.message + '. Outcome unknown. Check status before another action.');
            if (current === generation) invalidate((write ? '' : error.message + '. ') + 'Refresh status to continue.');
            else if (write) archiveReceipt();
        } finally {
            controls.prop('disabled', false);
            ENat.syncControls();
            if (queued) { queued = false; refresh(); }
        }
    }

    function refresh() {
        invalidate('Reading gateway status…');
        if (controls.prop('disabled')) { queued = true; return; }
        request('management/status', undefined, s => {
            if (!validRevision(s.revision)) throw Error('Unknown revision');
            ENat.header(s);
            revision = s.revision;
            $('#en-new').prop('hidden', true);
            state.empty().append($('<p>').text('Revision ' + revision + ' · Read ' + new Date().toLocaleString()
                + ' · Emergency disabled: ' + yes(s.emergencyDisabled) + ' · Disable pending: ' + yes(s.disabling)
                + ' · Retiring: ' + yes(s.retiring)),
            $('<p>').text('Pending work: ' + yes(s.pending) + ' · Mappings with withdrawals: ' + (s.risks?.Withdraw ?? 'Unknown')
                + ' · Orphan entries: ' + (s.orphanCount ?? 'Unknown')));
            if (s.rollbackId) state.append($('<p class="text-danger">').text('Rollback ' + s.rollbackId
                + '. Isolate and investigate before local CLI acknowledge-rollback. Web actions cannot clear this protection.'));
            const disabled = s.emergencyDisabled === true && s.disabling === false && s.saveFailed === false;
            $('#en-find button').prop('disabled', !disabled);
            $('#en-enable').prop('disabled', !disabled || s.pending !== false || s.retiring !== false || s.policyUnreadable !== false);
            const eventsClear = Array.isArray(s.incidents) && s.incidents.length === 0 && s.rollbackId === null;
            if (!eventsClear && !s.retiring) {
                state.append($('<p class="text-danger">').text(
                    'Verify and resolve all device incidents and rollback protection before retirement. Permanent retirement disables Resume.'));
            }
            $('#en-retire-consent').prop('disabled', !eventsClear || s.retiring !== false || s.disabling !== false);
            $('#en-retry').prop('disabled', false);
        });
    }

    function execute(action, body, prompt) {
        if (!validRevision(revision) || !confirm(prompt + '\nRevision ' + revision)) return;
        invalidate('Refresh status before another action.');
        request('maintenance/' + action, body, data => {
            const p = data.protection;
            const known = validRevision(data.revision) && Array.isArray(data.risks);
            const clear = known && !data.risks.length;
            const accepted = data.accepted;
            ENat.notice(result, clear && accepted === true && p?.complete === true ? 'info' : 'warning',
                action + ' · Accepted: ' + yes(accepted) + ' · Revision: ' + (validRevision(data.revision) ? data.revision : 'Unknown')
                + ' · Protection complete: ' + yes(p?.complete) + ' · Emergency disabled: ' + yes(p?.emergencyDisabled)
                + ' · Retiring: ' + yes(p?.retiring) + ' · Withdrawal: ' + (clear ? 'No unresolved risks reported' : 'Unconfirmed') + '. Verify firewall state.');
            ENat.renderRisks(result, 'Remaining risks', data.risks);
        }, true);
    }

    function network(mapping) {
        const keys = ['mappingId', 'family', 'interface', 'mode', 'protocol', 'addressType', 'targetAddress'];
        if (mapping.addressType !== 'Dynamic') keys.push('externalAddress');
        if (!['Static', 'Direct', 'Dynamic'].includes(mapping.addressType)
            || keys.some(k => typeof mapping[k] !== 'string' || !mapping[k])
            || !Number.isInteger(mapping.externalPort) || !Number.isInteger(mapping.targetPort)) {
            throw Error('Incomplete network identity');
        }
        return Object.fromEntries([...keys, 'externalPort', 'targetPort'].map(k => [k, mapping[k]]));
    }

    function review(item) {
        selected.empty();
        const mappingId = item.mapping.mappingId;
        request('management/detail', {revision, mappingId}, data => {
            const row = data.row;
            const mapping = network(row.mapping);
            const mappingVersion = row.mappingVersion;
            if (data.revision !== revision || !/^[A-Za-z0-9_.-]{1,128}$/.test(mappingId)
                || !validRevision(mappingVersion) || mappingVersion === '0' || mappingVersion !== item.mappingVersion
                || row.phase !== item.phase || !['Stopped', 'Deleting'].includes(row.phase)
                || JSON.stringify(mapping) !== JSON.stringify(network(item.mapping))) throw Error('Identity or revision changed');
            const body = {expectedRevision: revision, mappingVersion, mapping};
            const consent = $('<input type="checkbox">');
            const remove = $('<button type="button" class="btn btn-danger" disabled>').text('Remove this mapping…');
            selected.append($('<p>').text(row.phase + ' · Owner: ' + (row.mapping.metadata?.owner || 'Unknown')),
                $('<pre>').text(JSON.stringify(body, null, 2)),
                $('<label>').append(consent, ' I have isolated the affected network and previous writers and verified this exact mapping.'),
                $('<p>').append(remove));
            consent.on('change', () => remove.prop('disabled', !consent.prop('checked')));
            remove.on('click', () => execute('cleanup', body, 'Remove only this declaration and its residual entries? '
                + 'Emergency disable must remain active. No automatic restore or VIP release.\n' + JSON.stringify(body, null, 2)));
        });
    }

    function search(page) {
        options.empty();
        selected.empty();
        request('management/mappings', {page, size: 10, search: $('#en-search').val().trim()}, data => {
            if (data.revision !== revision) throw Error('Revision changed');
            options.append($('<p>').text(data.total + ' mappings · Page ' + data.page));
            for (const item of data.rows) {
                const button = $('<button type="button" class="btn btn-default">').text('Review')
                    .prop('disabled', !['Stopped', 'Deleting'].includes(item.phase)).on('click', () => review(item));
                options.append($('<p>').append(button, document.createTextNode(' ' + item.mapping.mappingId + ' · ' + item.phase)));
            }
            for (const [label, index] of [['Previous', page - 1], ['Next', page + 1]]) {
                if (index > 0 && (index - 1) * 10 < data.total) {
                    options.append($('<button type="button" class="btn btn-link">').text(label).on('click', () => search(index)));
                }
            }
        });
    }

    $('#en-search').on('input', () => { options.empty(); selected.empty(); });
    $('#en-find').on('submit', event => {
        event.preventDefault();
        if (!$('#en-find button').prop('disabled')) search(1);
    });
    $('#en-review').on('click', refresh);
    $('#en-retry').on('click', () => execute('retry', {}, 'Retry all registered withdrawals only? No mapping will be restored.'));
    $('#en-enable').on('click', () => execute('enable', {expectedRevision: revision},
        'Clear gateway disable after verifying persisted restrictions and withdrawals? Other protections remain. The controller must review and explicitly restore mappings.'));
    $('#en-retire-consent').on('change', function () { $('#en-retire').prop('disabled', !this.checked); });
    $('#en-retire').on('click', () => execute('retire', {expectedRevision: revision, confirmRetire: true},
        'Persistently block openings and withdraw ALL entries? No automatic recovery. Keep the plugin installed for cleanup and handover.'));
    $(document).on('enat-stopping enat-disabled enat-configuring', archiveReceipt);
    $(document).on('enat-setup', refresh);
    $(document).on('enat-configuring enat-stopping', () => invalidate('Protection may have changed. Refresh status.'));
    $(document).on('enat-disabled', () => invalidate('Emergency disable requested. Refresh status to review the outcome.'));
    refresh();
});
