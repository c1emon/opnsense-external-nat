$(function () {
    const {api, notice} = ENat;
    const result = '#en-setup-result';
    let revision = null, generation = 0;
    function reset() {
        revision = null;
        $('#en-register,#en-apply,#en-init').prop('disabled', true);
        $('#en-fresh').prop('checked', false);
        $('#en-revision,#en-registration,#en-hooks,#en-independent,#en-interface-name,#en-protected,#en-availability').text('Unknown');
    }
    async function run(action, body) {
        const ticket = ++generation;
        document.dispatchEvent(new Event('enat-configuring'));
        reset();
        $('#en-check,#en-fresh').prop('disabled', true);
        ENat.syncControls();
        notice(result, 'info', 'Checking deployment…');
        let message = '';
        try {
            if (action) {
                const reply = await api('maintenance/' + action, body);
                if (action === 'reload') {
                    message = reply.reloadConfirmed === true ? 'Reload acknowledged. ' : 'Reload outcome unknown. ';
                } else {
                    message = action === 'initialize' ? 'Storage initialized. ' : 'Registration saved. ';
                }
            }
            if (ticket !== generation) return;
            let info;
            // The native reload can wake the inspector before releasing the filter lock.
            // Retry only verification after a busy response. Never resubmit the reload.
            const delays = action === 'reload' ? [750, 1500] : [];
            while (ticket === generation) {
                try {
                    info = await api('maintenance/verify', {});
                    break;
                } catch (error) {
                    if (ticket !== generation) return;
                    if (error.status !== 503 || !delays.length) throw error;
                    notice(result, 'info', message + 'Waiting to verify firewall integration…');
                    await new Promise(resolve => setTimeout(resolve, delays.shift()));
                }
            }
            if (ticket !== generation) return;
            if (!ENat.validRevision(info.revision)
                || typeof info.registerAnchors !== 'boolean') throw Error('Incomplete verification');
            revision = info.revision;
            $('#en-new').prop('hidden', true);
            $('#en-revision').text(revision);
            $('#en-registration').text(info.registerAnchors ? 'Registered' : 'Not registered');
            $('#en-hooks').text(info.anchors || 'Unknown');
            const verified = info.registerAnchors && info.anchors === 'Verified';
            const calls = info.independentCalls;
            $('#en-independent').text(verified && calls &&
                [calls.rdr, calls.filter].every(n => Number.isSafeInteger(n) && n >= 0)
                ? calls.rdr + ' RDR, ' + calls.filter + ' filter' : 'Not verified');
            $('#en-interface-name').text(info.interface || 'Unknown');
            $('#en-protected').text(info.protected === false ? 'No active block' : 'Blocked or unknown');
            $('#en-availability').text(info.registerAnchors ? 'Reserved' :
                info.nameAvailable === true ? 'Available' : 'Occupied or unknown');
            $('#en-register').prop('disabled', info.registerAnchors || info.nameAvailable !== true || info.protected !== false);
            $('#en-apply').prop('disabled', !info.registerAnchors || info.anchors !== 'Mismatch' || info.protected !== false);
            document.dispatchEvent(new Event('enat-setup'));
            notice(result, verified ? 'success' : 'warning', message + (verified ? 'Both External NAT hooks and managed rules verified.'
                : info.registerAnchors ? 'Mount not verified. Confirm ownership and outstanding changes before any global reload.'
                : 'Reserve the external-nat anchor and its tags before registration. Registration does not reload the firewall.'));
        } catch (err) {
            if (ticket !== generation) return;
            if (action === 'reload' && err.status === 409 && ['AlreadyMounted', 'MountUnconfirmed'].includes(err.message)) {
                const reason = err.message === 'AlreadyMounted' ? 'Already mounted.' : 'Mount state unknown.';
                notice(result, 'warning', reason + ' No global reload requested. Verify integration again.');
            } else {
                notice(result, 'danger', message + err.message + '. Outcome unconfirmed. Verify again before repeating any action. Do not recreate missing storage.');
            }
        } finally {
            $('#en-check,#en-fresh').prop('disabled', false);
            ENat.syncControls();
        }
    }
    $(document).on('enat-maintaining enat-stopping enat-disabled', () => {
        generation++;
        reset();
        notice(result, 'warning', 'Protection may have changed. Verify integration again.');
    });
    $('#en-fresh').on('change', function () { $('#en-init').prop('disabled', !this.checked); });
    $('#en-init').on('click', () => run('initialize', {confirmNew:true}));
    $('#en-register').on('click', () => run('register', {revision}));
    $('#en-check').on('click', () => run());
    $('#en-apply').on('click', () => {
        if (confirm('Reload the global OPNsense firewall? Other pending rules may also take effect.')) {
            run('reload', {revision, confirmGlobal:true});
        }
    });
});
