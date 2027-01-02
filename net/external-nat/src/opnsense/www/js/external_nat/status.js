$(function () {
    const unknown = 'Unknown';
    const value = item => typeof item === 'string' && item ? item : unknown;
    const count = n => Number.isSafeInteger(n) && n >= 0 ? n : unknown;
    const flag = (b, yes, no) => b === true ? yes : b === false ? no : unknown;
    function time(at) {
        const date = new Date(typeof at === 'number' ? at * 1000 : at);
        return at && date.getTime() > 0 ? date.toLocaleString() : unknown;
    }

    function panel(title, rows) {
        const body = $('<dl>');
        for (const [name, data, wide] of rows) {
            body.append($('<div>').toggleClass('en-wide', !!wide).append(
                $('<dt>').text(name), $('<dd>').text(data)));
        }
        return $('<div class="panel panel-default">').append(
            $('<div class="panel-heading">').append($('<h4 class="panel-title">').text(title)), body);
    }

    function attention(s) {
        const list = $('<div class="list-group">');
        const maintenance = $('#enat').is('[data-maintain="1"]') && 'maintenance';
        const settings = $('#enat').is('[data-settings="1"]') && 'settings';
        function issue(title, detail, route, danger = false) {
            const row = $('<div class="list-group-item">')
                .addClass(danger ? 'list-group-item-danger' : 'list-group-item-warning')
                .append($('<strong>').text(title), $('<span>').text(detail));
            if (route) {
                row.append($('<a>', {href: '/ui/external_nat/index/' + route})
                    .text(route.startsWith('mappings') ? 'Mappings' : route === 'maintenance' ? 'Maintenance' : 'Settings'));
            }
            list.append(row);
        }
        if (s.policyUnreadable) issue('Policy unreadable', 'Check local storage and policy integrity before making changes.', maintenance, true);
        if (s.saveFailed) issue('Save failed', 'Check storage and confirm protection on the device.', maintenance, true);
        if (s.rollbackId) issue('Rollback protection · ' + s.rollbackId, 'Reconcile the restored configuration before recovery.', maintenance, true);
        for (const event of s.incidents) {
            issue('Paused · ' + value(event.reason) + ' · ' + value(event.eventId),
                'Time: ' + time(event.at) + ' · Mapping IDs: ' + (event.mappingIds?.join(', ') || unknown)
                + '. Check isolation and port ownership before recovery.', maintenance, true);
        }
        if (s.disabling) issue('Emergency disable in progress', 'Confirm persistence and withdrawal on the device.', maintenance, true);
        if (s.emergencyDisabled) issue('Emergency disabled', 'Verify withdrawal before considering recovery.', 'mappings?risk=Withdraw', true);
        if (s.retiring) issue('Retiring', 'Confirm cleanup before removing the plugin.', maintenance);
        if (s.pending) issue('Pending changes', 'Check withdrawal and unconfirmed results.', 'mappings');
        if (s.orphanCount > 0) issue('Unassociated entries · ' + s.orphanCount, 'Check remaining firewall entries on the device.', maintenance);
        for (const [key, hint] of [
            ['Withdraw', 'Check withdrawal retries.'], ['Deviation', 'Compare requested and observed entries.'],
            ['Unknown', 'Verify live PF to confirm runtime.'], ['Restricted', 'Check recovery restrictions.'],
            ['Waiting', 'Review address and capacity requirements.']
        ]) {
            const n = count(s.risks?.[key]);
            if (n !== 0) issue(key + ' · mappings: ' + n, hint, 'mappings?risk=' + key);
        }
        if (s.platformCoverage === 'unlisted') {
            issue('Untested OPNsense version · ' + value(s.platformVersion),
                'Assess this version before use. Historical lab baseline: ' + value(s.platformBaseline) + '.');
        } else if (s.platformCoverage === 'incompatible') {
            issue('Incompatible product or architecture', 'Check the OPNsense and plugin identities and CPU architecture.', null, true);
        } else if (s.platformCoverage === 'unavailable') {
            issue('Product metadata unavailable', 'Check the OPNsense and plugin version files, then refresh.', null, true);
        }
        if (s.compatibility !== 'Full' && !['incompatible', 'unavailable'].includes(s.platformCoverage)) {
            issue('Compatibility · ' + value(s.compatibility), 'Check the installed plugin build and product metadata.');
        }
        if (s.authorized !== true) issue(s.authorized === false ? 'No local authorization' : 'Local authorization unknown', 'Review local policy.', settings);
        for (const [name, used, limit] of [
            ['Mapping', s.usage?.mappings, s.maxMappings], ['Endpoint', s.usage?.endpoints, s.maxEndpoints]
        ]) {
            if (limit === 0 || (count(used) !== unknown && count(limit) !== unknown && used > limit)) {
                issue(name + (limit === 0 ? ' limit is zero' : ' usage exceeds limit'),
                    'No capacity for new allocations. Review limits and existing usage.', settings);
            }
        }
        if (s.registerAnchors !== true) issue('Anchor registration · ' + flag(s.registerAnchors, '', 'Off'), 'Review firewall integration.', maintenance);
        if (s.fresh !== true || s.mounted !== true) issue('Firewall attachment unconfirmed', 'Check integration and the latest PF observation.', maintenance);
        if (s.inspection?.failure || s.inspection?.pfUnavailable) issue('Inspection failed', 'Check the device and verify live PF.', 'mappings');
        else if (s.inspection?.fresh !== true) issue('Inspection overdue or unconfirmed', 'Check the background inspection schedule on the device.');
        return list;
    }

    function profile(p) {
        const modes = p.multipleExternalEntries;
        return [p.family, p.mode, p.protocol, p.addressType].map(value).join('/')
            + (modes?.length ? ' (multiple entries: ' + modes.join(', ') + ')' : '');
    }

    function render(s) {
        const inspection = s.inspection || {};
        const runtime = s.fresh === true ? s.runtime : null;
        const usage = (used, max) => count(used) + ' / ' + count(max);
        const combinations = rows => Array.isArray(rows) ? rows.join(' · ') || 'None' : unknown;
        return [
            attention(s),
            panel('Gateway', [
                ['Health', value(s.health)],
                ['Plugin', value(s.pluginVersion)], ['OPNsense', value(s.platformVersion)],
                ['Compatibility', value(s.compatibility)], ['Revision', value(s.revision)],
                ['Platform test coverage', ({
                    baseline: 'Version matches the historical lab baseline',
                    unlisted: 'Untested version', incompatible: 'Incompatible product or architecture',
                    unavailable: 'Metadata unavailable'
                })[s.platformCoverage] || unknown, true],
                ['Historical lab baseline', value(s.platformBaseline)
                    + '. Earlier isolated tests do not establish coverage for the installed package.', true],
                ['Interface', value(s.interface)], ['Local authorization', flag(s.authorized, 'Granted', 'None')],
                ['Anchor registration', flag(s.registerAnchors, 'On', 'Off')],
                ['Observed attachment', s.fresh === true ? flag(s.mounted, 'Mounted', 'Not mounted') : unknown],
                ['Mappings used / limit', usage(s.usage?.mappings, s.maxMappings)],
                ['Endpoints used / limit', usage(s.usage?.endpoints, s.maxEndpoints)],
                ['Device combinations', combinations(s.deviceCombinations), true],
                ['Locally authorized combinations', combinations(s.combinations), true],
                ['Advertised profiles', combinations(s.profiles?.map(profile)), true]
            ]),
            panel('Activity · browser local time', [
                ['Gateway API access', time(s.lastAccess) + ' · Caller unknown'],
                ['Configured interval (min)', count(s.inspectionMinutes)],
                ['Inspection interval (min)', count(inspection.intervalMinutes)],
                ['Last inspection attempt', time(inspection.checkedAt)],
                ['Last successful inspection', time(inspection.lastSuccess)],
                ['Inspection freshness', inspection.fresh === true ? 'Current at page refresh'
                    : inspection.lastSuccess ? 'Historical' : unknown],
                ['Inspection failure', inspection.failure || (inspection.checkedAt && inspection.failure === null ? 'None reported' : unknown)],
                ['PF unavailable', flag(inspection.pfUnavailable, 'Yes', 'No')],
                ['Next retry', time(s.nextRetry)]
            ]),
            panel('Saved PF observation', [
                ['Sample time', time(s.checkedAt)], ['Source', value(s.source)],
                ['Freshness', s.fresh === true ? 'Current at page refresh' : s.checkedAt ? 'Historical' : unknown],
                ['Matching endpoints', count(runtime?.Match)], ['Missing endpoints', count(runtime?.Missing)]
            ])
        ];
    }

    let lastRead, generation = 0, stopping = false;
    async function refresh() {
        if (stopping) return;
        const ticket = generation;
        try {
            const s = await ENat.api('management/status');
            if (document.hidden || ticket !== generation) return;
            const panels = render(s);
            ENat.header(s);
            $('#en-status-data').empty().append(...panels);
            lastRead = new Date().toLocaleString();
            $('#en-read').text('Page refreshed ' + lastRead);
            $('#en-error').empty();
        } catch (error) {
            if (document.hidden || ticket !== generation) return;
            $('#en-gateway-summary').text('Gateway summary unavailable. Refresh to retry.');
            $('#en-read').text(lastRead ? 'Last page refresh ' + lastRead : 'Status unknown');
            const busy = ['StateBusy', 'StorageBusy', 'FilterBusy'].includes(error.code);
            ENat.notice('#en-error', busy ? 'warning' : 'danger', 'Refresh failed: ' + error.message + '.'
                + (lastRead ? ' Historical data from ' + lastRead + '. Current status unknown.' : ''));
            if (!busy && error.code !== 'StateInvalid' && $('#enat').is('[data-maintain="1"]')) {
                $('#en-error .alert').append(' ', $('<a class="alert-link" href="/ui/external_nat/index/maintenance">Check setup in Maintenance</a>'));
            }
        }
    }
    const update = ENat.poll(15, refresh, document.getElementById('en-auto'));
    $('#en-refresh').on('click', update);
    $(document).on('enat-stopping enat-disabled', event => {
        generation++;
        stopping = event.type === 'enat-stopping';
        $('#en-gateway-summary').text('Protection may have changed. Refresh status.');
        $('#en-status-data').empty();
        lastRead = undefined;
        $('#en-read').text('Status unknown');
        if (!stopping) update();
    });
});
