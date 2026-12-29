(() => {
    // Emergency stop stays independent even when a maintenance request is waiting.
    function syncControls() {
        const stopping = $('#en-stop').prop('disabled') === true;
        $('#en-setup').prop('inert', stopping || $('#en-maint fieldset').prop('disabled') === true);
        $('#en-maint').prop('inert', stopping || $('#en-setup #en-check').prop('disabled') === true);
    }
    function archiveReceipt(result) {
        if (!result.children().length || result.children('details').length) return;
        const receipt = result.children().detach();
        result.append($('<details>', {class: 'alert alert-warning'}).append(
            $('<summary>').text('Historical receipt only. Protection may have changed. Refresh status.'), receipt));
    }

    Object.assign(ENat, {syncControls, archiveReceipt});
})();

$(function () {
    $('#en-stop').on('click', async function () {
        if (!confirm('Disable the entire gateway and withdraw all managed entries? Re-enabling will not restore stopped mappings.')) return;
        this.disabled = true;
        ENat.syncControls();
        document.dispatchEvent(new Event('enat-stopping'));
        const target = '#en-stop-result';
        ENat.notice(target, 'warning', 'Emergency disable requested. Persistence and withdrawal are not yet confirmed.');
        try {
            const data = await ENat.api('maintenance/disable', {});
            const persisted = data.accepted === true && data.protection?.emergencyDisabled === true;
            const revisionKnown = ENat.validRevision(data.revision);
            const clear = revisionKnown && persisted && data.protection.complete === true
                && Array.isArray(data.risks) && !data.risks.length;
            ENat.notice(target, clear ? 'success' : 'warning', (persisted ? 'Disable persisted. ' : 'Disable unconfirmed. ')
                + 'Stop marker published: ' + ENat.yes(data.markerPublished)
                + '. Withdrawal: ' + (clear ? 'No pending risks reported.' : 'Check remaining risks and isolate the gateway if needed.')
                + ' Revision ' + (revisionKnown ? data.revision : 'unavailable') + '.');
            ENat.renderRisks(target, 'Remaining risks', data.risks);
        } catch (error) {
            ENat.notice(target, 'danger', error.message + '. Disable outcome unknown. Check locally and isolate if necessary.');
            try {
                const state = await ENat.api('management/status');
                $(target).append($('<p>').text('Read back · Disable pending: ' + ENat.yes(state.disabling)
                    + ' · Disabled: ' + ENat.yes(state.emergencyDisabled) + ' · Withdrawal unconfirmed.'));
            } catch {
                $(target).append($('<p>').text('Status unavailable. Check the appliance console.'));
            }
        } finally {
            this.disabled = false;
            ENat.syncControls();
            $('#en-gateway-summary').text('Protection may have changed. Refresh status.');
            document.dispatchEvent(new Event('enat-disabled'));
        }
    });
});
