const {test} = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

const sample = {
    revision: '12', interface: 'wan', registerAnchors: true, authorized: true,
    health:'Degraded', combinations:['IPv6/DNAT/TCP/Dynamic'], deviceCombinations:['IPv6/DNAT/TCP/Dynamic'],
    pluginVersion: '0.9', platformVersion: '26.1', compatibility: 'Full',
    profiles: [{family:'IPv6', mode:'DNAT', protocol:'TCP', addressType:'Dynamic', multipleExternalEntries:['Shared']}],
    usage: {mappings:1, endpoints:3}, maxMappings:10, maxEndpoints:24,
    inspectionMinutes: 30, inspection: {checkedAt:'2026-01-02T01:00:00Z', lastSuccess:'2026-01-01T00:30:00Z',
        failure:'EvidenceIncomplete', pfUnavailable:true},
    risks:{Withdraw:0, Unknown:0, Restricted:0, Waiting:0, Deviation:0}, orphanCount:0,
    incidents:[], fresh:true, mounted:true, checkedAt:1770000000, source:'Inspection',
    runtime:{Match:2, Missing:1}, lastAccess:null, nextRetry:null
};
const read = (page, label) => page.getByText(label, {exact:true}).locator('+ dd').innerText();

test('priority, unassociated events, safe text, restricted links and narrow screens', async t => {
    const page = await open(t,'status',(path,body) => {
        assert.equal(path,'management/status');
        assert.equal(body,undefined);
        return {...sample, incidents:[{eventId:'a'.repeat(32), reason:'PortViolation', mappingIds:[], at:null}],
            policyUnreadable:true, saveFailed:true, rollbackId:'b'.repeat(32), emergencyDisabled:true,
            pending:true, retiring:true, orphanCount:3, risks:{...sample.risks, Withdraw:1},
            compatibility:'Unsupported', authorized:false, profiles:[], interface:'<img src=x>',
            deviceCombinations:[], combinations:[], maxMappings:0, maxEndpoints:2};
    });
    await page.setViewportSize({width:320,height:800});
    await page.getByText('Policy unreadable', {exact:true}).waitFor();
    const text = await page.locator('.list-group').innerText();
    let previous = -1;
    for (const label of ['Policy unreadable','Save failed','Rollback protection','PortViolation','a'.repeat(32),
        'Time: Unknown · Mapping IDs: Unknown','Emergency disabled','Retiring','Pending changes',
        'Unassociated entries','Withdraw · mappings: 1','Unsupported','No local authorization',
        'Mapping limit is zero','Endpoint usage exceeds limit']) {
        const index = text.indexOf(label);
        assert.ok(index > previous,label);
        previous = index;
    }
    assert.equal(await page.locator('img').count(),0);
    assert.equal(await page.locator('a[href$="maintenance"],a[href$="settings"]').count(),0);
    assert.ok(await page.locator('a[href="/ui/external_nat/index/mappings?risk=Withdraw"]').count());
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth),320);
    await page.evaluate(() => $('main').attr({id:'enat','data-maintain':1,'data-settings':1}).length);
    await page.click('#en-refresh');
    await page.locator('a[href$="maintenance"]').first().waitFor();
    await page.locator('a[href$="settings"]').first().waitFor();
});

test('saved observations, API access, inspections and page refresh are independent', async t => {
    let calls = 0;
    const page = await open(t,'status',() => {
        if (++calls === 1) return sample;
        if (calls === 2) throw Object.assign(Error('StateBusy'),{status:503});
        return {...sample, fresh:false, usage:null, mounted:null, runtime:null, lastAccess:1770000000};
    });
    await page.getByText('Mounted',{exact:true}).waitFor();
    const header = page.locator('#en-gateway-summary.text-muted');
    assert.match(await header.innerText(), /External NAT 0\.9 · OPNsense 26\.1 · Full · Degraded · Read /);
    assert.equal(await read(page,'Mappings used / limit'),'1 / 10');
    assert.equal(await read(page,'Health'),'Degraded');
    assert.equal(await read(page,'Device combinations'),'IPv6/DNAT/TCP/Dynamic');
    assert.equal(await read(page,'Locally authorized combinations'),'IPv6/DNAT/TCP/Dynamic');
    assert.equal(await read(page,'Endpoints used / limit'),'3 / 24');
    assert.equal(await read(page,'Advertised profiles'),'IPv6/DNAT/TCP/Dynamic (multiple entries: Shared)');
    assert.equal(await read(page,'Matching endpoints'),'2');
    assert.equal(await page.getByText('Mismatched endpoints', {exact:true}).count(), 0);
    assert.equal(await read(page,'Gateway API access'),'Unknown · Caller unknown');
    assert.equal(await read(page,'Inspection failure'),'EvidenceIncomplete');
    const last = await read(page,'Last successful inspection');
    assert.notEqual(last,'Unknown');
    assert.notEqual(last,await read(page,'Last inspection attempt'));
    await page.uncheck('#en-auto');
    await page.clock.install();
    await page.clock.fastForward(31000);
    assert.equal(calls,1);
    await page.click('#en-refresh');
    await page.getByText(/External NAT is busy.*Retry shortly.*Historical data/).waitFor();
    assert.match(await header.innerText(), /summary unavailable/);
    assert.equal(await read(page,'Last successful inspection'),last);
    assert.equal(await read(page,'Matching endpoints'),'2');
    await page.check('#en-auto');
    await page.getByText('Freshness',{exact:true}).locator('+ dd').filter({hasText:'Historical'}).waitFor();
    assert.equal(await page.locator('#en-error').innerText(),'');
    assert.match(await header.innerText(), /External NAT 0\.9/);
    assert.equal(await read(page,'Observed attachment'),'Unknown');
    assert.equal(await read(page,'Matching endpoints'),'Unknown');
    assert.equal(await read(page,'Endpoints used / limit'),'Unknown / 24');
    assert.equal(await read(page,'Gateway API access'),await read(page,'Sample time') + ' · Caller unknown');
    await page.clock.fastForward(14000);
    assert.equal(calls,3);
    const response = page.waitForResponse('**/management/status');
    await page.clock.fastForward(1100);
    await response;
    assert.equal(calls,4);
});

test('initial read failure leaves occupancy unknown and offers setup only to maintainers', async t => {
    const page = await open(t,'status',() => { throw Object.assign(Error('Unavailable'),{status:503}); });
    await page.getByText('Status unknown').waitFor();
    assert.equal(await page.locator('#en-status-data').innerText(),'');
    assert.equal(await page.locator('#en-error a').count(),0);
    await page.evaluate(() => $('main').attr({id:'enat','data-maintain':1}).length);
    await page.click('#en-refresh');
    await page.locator('#en-error a[href$="maintenance"]').waitFor();
});

test('contention and invalid storage get different advice without exposing raw failures', async t => {
    let code = 'StorageBusy';
    const page = await open(t,'status',() => { throw Object.assign(Error(code),{status:503}); }, {maintain:true});
    const error = page.locator('#en-error');
    await error.getByText(/database is busy/).waitFor();
    assert.doesNotMatch(await error.innerText(), /Maintenance|storage and permissions/i);
    code = 'StateInvalid';
    await page.click('#en-refresh');
    await error.getByText(/Stop changes and verify storage and protection/).waitFor();
    assert.equal(await error.locator('a').count(),0);
    code = 'unexpected diagnostic';
    await page.click('#en-refresh');
    await error.getByText(/Evidence incomplete/).waitFor();
    assert.doesNotMatch(await error.innerText(), /unexpected diagnostic/);
});

test('a fresh manual PF observation cannot certify background inspection freshness', async t => {
    const page = await open(t,'status',() => ({...sample, health:'Unknown', source:'Manual',
        inspection:{...sample.inspection, failure:null, fresh:false, pfUnavailable:null, intervalMinutes:1}}));
    await page.getByText('Inspection overdue or unconfirmed',{exact:true}).waitFor();
    assert.equal(await read(page,'Inspection freshness'),'Historical');
    assert.equal(await read(page,'Configured interval (min)'),'30');
    assert.equal(await read(page,'Inspection interval (min)'),'1');
    assert.equal(await read(page,'Freshness'),'Current at page refresh');
    assert.equal(await read(page,'PF unavailable'),'Unknown');
});

test('refresh cannot replace the protection warning during emergency disable', async t => {
    let calls = 0;
    const page = await open(t, 'status', () => ({...sample, emergencyDisabled: ++calls > 1}));
    await page.waitForSelector('#en-status-data dl');
    await page.evaluate(() => document.dispatchEvent(new Event('enat-stopping')));
    await page.click('#en-refresh');
    await page.waitForFunction(() => !window.jQuery.active);
    assert.equal(calls, 1);
    assert.match(await page.innerText('#en-gateway-summary'), /Protection may have changed/);
    await page.evaluate(() => document.dispatchEvent(new Event('enat-disabled')));
    await page.waitForSelector('#en-status-data dl');
    assert.equal(calls, 2);
    assert.match(await page.innerText('#en-gateway-summary'), /Degraded · Disabled · Read/);
});

test('an earlier status response cannot overwrite an emergency stop', async t => {
    let ready;
    const first = new Promise(resolve => { ready = resolve; });
    const page = await open(t, 'status', () => new Promise(resolve => ready(resolve)));
    const release = await first;
    const second = new Promise(resolve => { ready = resolve; });
    await page.evaluate(() => document.dispatchEvent(new Event('enat-disabled')));
    release(sample);
    const finish = await second;
    assert.equal(await page.innerText('#en-status-data'), '');
    assert.match(await page.innerText('#en-gateway-summary'), /Protection may have changed/);
    finish({...sample, emergencyDisabled:true});
    await page.waitForSelector('#en-status-data dl');
    assert.match(await page.innerText('#en-gateway-summary'), /Degraded · Disabled · Read/);
});

test('refresh distinguishes historical coverage, untested versions, incompatibility and missing metadata', async t => {
    const baseline = {...sample, platformVersion:'26.7', platformCoverage:'baseline',
        platformBaseline:'OPNsense 26.7 CE Nano amd64'};
    let current = baseline;
    const page = await open(t, 'status', () => current);
    const alerts = page.locator('.list-group');
    await page.getByText('Version matches the historical lab baseline').waitFor();
    assert.match(await read(page,'Historical lab baseline'), /26\.7 CE Nano amd64.*do not establish coverage/);
    current = {...baseline, platformVersion:'27.1', platformCoverage:'unlisted'};
    await page.click('#en-refresh');
    await alerts.getByText('Untested OPNsense version · 27.1').waitFor();
    assert.match(await alerts.innerText(), /Assess this version before use.*26\.7 CE Nano amd64/);
    assert.equal(await read(page,'Compatibility'), 'Full');
    assert.equal(await read(page,'OPNsense'), '27.1');
    assert.match(await read(page,'Advertised profiles'), /Shared/);
    current = {...current, platformCoverage:'incompatible', compatibility:'Unsupported', profiles:[], deviceCombinations:[]};
    await page.click('#en-refresh');
    await alerts.getByText('Incompatible product or architecture').waitFor();
    assert.doesNotMatch(await alerts.innerText(), /Untested/);
    current = {...current, platformCoverage:'unavailable', compatibility:null, platformVersion:null, pluginVersion:null};
    await page.click('#en-refresh');
    await alerts.getByText('Product metadata unavailable').waitFor();
    assert.equal(await read(page,'Compatibility'), 'Unknown');
    assert.equal(await read(page,'OPNsense'), 'Unknown');
    assert.equal(await read(page,'Advertised profiles'), 'None');
    assert.doesNotMatch(await page.innerText('#en-gateway-summary'), /27\.1|Full|Unsupported/);
    current = baseline;
    await page.click('#en-refresh');
    await page.getByText('Version matches the historical lab baseline').waitFor();
    assert.doesNotMatch(await alerts.innerText(), /Untested|Incompatible|metadata unavailable/);
});
