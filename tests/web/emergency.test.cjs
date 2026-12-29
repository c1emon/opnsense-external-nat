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
            risks:attempts === 2 ? [{reason:'PendingOperation', mappingIds:['m'.repeat(128)]}] : []};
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
    await page.setViewportSize({width:360,height:800});
    await click(true,'.alert-warning:text("Disable persisted")');
    assert.match(await page.textContent('#en-stop-result'), /remaining risks/);
    assert.ok((await page.innerText('#en-stop-result')).includes('m'.repeat(128)));
    assert.ok(await page.locator('#en-stop-result').evaluate(el => el.scrollWidth <= el.clientWidth));
    await click(true,'.alert-success');
    assert.equal(attempts,3);
});

for (const name of ['settings', 'mappings']) {
    test(name + ' ignores a delayed header snapshot after emergency disable', {timeout:15000}, async t => {
        const started = Promise.withResolvers();
        const snapshot = Promise.withResolvers();
        const page = await open(t, name, path => {
            if (path === 'management/status') {
                started.resolve();
                return snapshot.promise;
            }
            if (path === 'settings/get') return {configuration:{revision:'7',maxMappings:3,maxEndpoints:5,rules:[],sharing:[]},
                usedMappings:0,usedEndpoints:0};
            if (path === 'management/mappings') return {revision:'7',rows:[],total:0,page:1,size:25};
            if (path === 'maintenance/disable') return {accepted:true,revision:'8',risks:[],
                protection:{emergencyDisabled:true,complete:true}};
        }, {emergency:true,summary:true});
        await started.promise;
        page.once('dialog', dialog => dialog.accept());
        await page.click('#en-stop');
        await page.waitForSelector('#en-stop-result .alert-success');
        snapshot.resolve({revision:'7',health:'Healthy'});
        await page.waitForFunction(() => $.active === 0);
        assert.equal(await page.innerText('#en-gateway-summary'), 'Protection may have changed. Refresh status.');
    });
}

for (const delayed of ['settings/preflight', 'settings/commit', 'management/verify']) {
    test('stop supersedes ' + delayed + ' while preserving the draft or receipt', {timeout:15000}, async t => {
        const started = Promise.withResolvers(), resume = Promise.withResolvers();
        const settings = delayed.startsWith('settings/');
        const config = {revision:'7', interface:'wan', maxMappings:4, maxEndpoints:4, rules:[], sharing:[],
            stabilitySeconds:60, inspectionMinutes:1};
        const impact = {affected:[], stopped:[], withdrawals:[], rebindRequired:false};
        const page = await open(t, settings ? 'settings' : 'mappings', async path => {
            if (path === delayed) {
                started.resolve();
                await resume.promise;
            }
            if (path === 'settings/get') return {configuration:config, usedMappings:0, usedEndpoints:0};
            if (path === 'settings/preflight') return {revision:'7', ...impact};
            if (path === 'settings/commit') return {revision:'8', committed:true, withdrawalCheck:'NotRun', risks:[], ...impact};
            if (path === 'management/mappings') return {revision:'7',rows:[],total:0,page:1,size:25};
            if (path === 'management/verify') return {revision:'7',fresh:true, complete:true,checkedAt:1770000000,containment:'None'};
            if (path === 'maintenance/disable') return {accepted:true,revision:'9',risks:[],
                protection:{emergencyDisabled:true,complete:true}};
        }, {emergency:true});
        if (settings) {
            await page.fill('#en-interval','5');
            await page.click('#en-check');
            if (delayed === 'settings/commit') await page.click('#en-review button');
        } else {
            await page.click('#en-verify');
        }
        await started.promise;
        page.once('dialog', dialog => dialog.accept());
        await page.click('#en-stop');
        await page.waitForSelector('#en-stop-result .alert-success');
        resume.resolve();
        await page.waitForFunction(() => $.active === 0);
        if (settings) {
            assert.equal(await page.inputValue('#en-interval'), '5');
            assert.equal(await page.locator('#en-review button').count(), 0);
            assert.ok(await page.isDisabled('#en-check'));
            assert.match(await page.innerText('#en-state'), /Reload required/);
        }
        if (delayed !== 'settings/preflight') {
            const receipt = page.locator(settings ? '#en-result' : '#en-verified');
            assert.match(await receipt.innerText(), /Historical receipt only/);
            assert.doesNotMatch(await receipt.innerText(), /Committed|Sample complete/);
            assert.match(await receipt.textContent(), /Committed|Sample complete/);
        }
    });
}

test('disable shows gateway deviations as text and requires a valid revision for success', async t => {
    let risks = [{scope:'Gateway', reason:'EvidenceIncomplete', deviations:[{address:'<img src=x>'}]}];
    const page = await open(t, 'setup', () => ({accepted:true, revision:8,
        protection:{emergencyDisabled:true, complete:true}, risks}), {emergency:true});
    page.on('dialog', dialog => dialog.accept());
    await page.click('#en-stop');
    await page.click('#en-stop-result summary');
    assert.match(await page.innerText('#en-stop-result details pre'), /<img src=x>/);
    assert.equal(await page.locator('#en-stop-result img').count(), 0);
    risks = [];
    await page.click('#en-stop');
    await page.waitForSelector('#en-stop-result .alert-warning:text("Revision unavailable")');
    assert.equal(await page.locator('#en-stop-result details').count(), 0);
});
