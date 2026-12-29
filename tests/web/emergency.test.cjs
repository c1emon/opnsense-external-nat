const {test} = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

test('disable stays reachable without any status read, never replays and separates protection from risk', async t => {
    let attempts = 0;
    const page = await open(t,'setup',(path, body) => {
        if (path === 'management/status') return {disabling:true, emergencyDisabled:false};
        assert.equal(path,'maintenance/disable');
        assert.deepEqual(body,{});
        attempts++;
        if (attempts === 1) throw Object.assign(Error('EvidenceIncomplete'),{status:503});
        return {markerPublished:true,accepted:true, revision:'8', protection:{emergencyDisabled:true, complete:true},
            risks:attempts === 2 ? [{reason:'PendingOperation'}] : []};
    },{emergency:true});
    const click = async (ok, selector) => {
        page.once('dialog',d => ok ? d.accept() : d.dismiss());
        await page.click('#en-stop');
        if (selector) await page.waitForSelector('#en-stop-result ' + selector);
    };
    await click(false);
    assert.equal(attempts,0);
    await click(true,'p:text("Disable pending: Yes")');
    assert.equal(attempts,1);
    assert.match(await page.textContent('#en-stop-result'), /outcome unknown/);
    await click(true,'.alert-warning:text("Disable persisted")');
    assert.match(await page.textContent('#en-stop-result'), /remaining risks/);
    await click(true,'.alert-success');
    assert.equal(attempts,3);
});
