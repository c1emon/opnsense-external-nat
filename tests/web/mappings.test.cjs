const {test} = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

const host = '2001:db8:aaaa:bbbb:cccc:dddd:eeee:';
const sample = {revision: '7', fresh: true, checkedAt: 1770000000};
const entry = (id, result) => ({
    address: host + id, category: 'GlobalUnicast', endpointVersion: id, reasons: [],
    commit: {result, appliedAt: result === 'Succeeded' ? '2026-01-01T00:00:00Z' : null},
    runtime: {result: result === 'Succeeded' ? 'Match' : 'Missing', checkedAt: '2026-02-02T02:40:00Z'}
});
const row = {
    mapping: {mappingId: 'multi', metadata: {owner: '<img src=x>'}, interface: 'wan', family: 'IPv6',
        protocol: 'TCP', addressType: 'Dynamic', mode: 'DNAT', externalPort: 443, targetAddress: host + '1234', targetPort: 8443},
    mappingVersion: '5', baseRevision: '4', phase: 'Active', reasons: [], deviations: [], restrictions: [],
    risks: ['Waiting'], endpoints: [entry('1111', 'Succeeded'), entry('2222', 'Failed')], waiting: []
};
const waiting = {...row, mapping: {...row.mapping, mappingId: 'waiting'}, endpoints: [],
    waiting: [{address: host + '1234', reason: 'CapacityExceeded'}]};
const stopped = {...row, mapping: {...row.mapping, mappingId: 'stopped'}, phase: 'Stopped', risks: ['Withdraw'],
    restrictions: ['Incident'], withdraw: true,
    deviations: [{address:null,externalPort:null,protocol:'TCP',targetAddress:host+'1',targetPort:443,
        endpointVersion:'7',withdrawal:'Pending'}], endpoints: [{...row.endpoints[0], withdraw: true, retry: {failures: 2, due: 1770000030}}]};
const response = (rows, overrides) => ({...sample, rows: rows.map(({endpoints,...r})=>({...r,endpointCount:endpoints.length})), total: rows.length, page: 1, size: 25, ...overrides});

test('logical declarations, per-address evidence, withdrawal and live PF remain distinct on narrow screens', async t => {
    const rows = [row, waiting, stopped];
    let checks = 0;
    const page = await open(t, 'mappings', (path, body) => {
        if (path === 'management/verify') {
            if (++checks === 2) throw Object.assign(Error('Busy'), {status: 503});
            return {...sample, complete: true, containment: 'None'};
        }
        if (path === 'management/mappings') return response(rows);
        if (path === 'management/detail' && body.revision === '7') {
            return {...sample, row: rows.find(r => r.mapping.mappingId === body.mappingId)};
        }
    });
    await page.waitForSelector('#en-rows button');
    assert.match(await page.textContent('#en-count'), /3 declarations/);
    assert.equal(await page.locator('#en-rows img').count(), 0);
    await page.setViewportSize({width: 360, height: 780});
    for (const [name, expected] of [['multi', /Succeeded.*Match.*2222.*Failed.*Missing/],
        ['waiting', /No recorded endpoint attempt.*CapacityExceeded/], ['stopped', /Incident.*Withdrawal retry.*failures 2/]]) {
        await page.getByRole('button', {name: '+ ' + name}).click();
        await page.waitForSelector('#en-rows button[aria-expanded=true]:text("' + name + '")');
        assert.match(await page.textContent('.en-detail'), expected);
        assert.equal(await page.evaluate(() => document.body.scrollWidth <= innerWidth), true);
    }
    assert.equal(checks, 0);
    await page.click('#en-verify');
    await page.waitForSelector('#en-verified .alert-info:text("Sample complete")');
    await page.click('#en-verify');
    await page.waitForSelector('#en-verified .alert-danger:text("Busy")');
    assert.match(await page.textContent('.en-detail'), /failures 2/);
});

test('mapping and endpoint recovery retries do not imply pending withdrawal', async t => {
    const recovering = {...row, withdraw: false, retry: {failures: 1, due: 1770000030},
        endpoints: [{...row.endpoints[1], withdraw: false, retry: {failures: 3, due: 1770000040}}]};
    const page = await open(t, 'mappings', path => {
        if (path === 'management/mappings') return response([recovering]);
        if (path === 'management/detail') return {...sample, row: recovering};
    });
    await page.click('#en-rows button');
    const detail = await page.textContent('.en-detail');
    assert.doesNotMatch(detail, /Pending|Withdrawal retry/);
    assert.match(detail, /Recovery retry.*failures 1.*Recovery retry.*failures 3/);
});

test('hiding the page cancels queued verification with auto refresh off', async t => {
    let release, checks = 0, lists = 0;
    const block = new Promise(resolve => { release = resolve; });
    const page = await open(t, 'mappings', async path => {
        if (path === 'management/verify') {
            checks++;
            return {...sample, complete: true, containment: 'None'};
        }
        if (path === 'management/mappings') {
            if (++lists === 2) await block;
            return response([row]);
        }
    });
    await page.uncheck('#en-auto');
    await page.waitForSelector('#en-rows button');
    await page.selectOption('select[name=family]', 'IPv6');
    assert.equal(await page.isDisabled('#en-rows button'), true);
    await page.click('#en-verify');
    assert.equal(await page.isDisabled('#en-verify'), true);
    const visibility = hidden => page.evaluate(value => {
        Object.defineProperty(document, 'hidden', {value, configurable: true});
        document.dispatchEvent(new Event('visibilitychange'));
    }, hidden);
    await visibility(true);
    release();
    await page.waitForFunction(() => !window.jQuery.active);
    await visibility(false);
    assert.equal(await page.isEnabled('#en-verify'), true);
    assert.match(await page.textContent('#en-verified'), /canceled/);
    assert.match(await page.textContent('#en-list-error'), /historical.*filters/);
    assert.equal(await page.isEnabled('#en-rows button'), true);
    await page.click('#en-refresh');
    await page.waitForFunction(() => !window.jQuery.active);
    assert.equal(lists, 3);
    assert.equal(await page.textContent('#en-list-error'), '');
    assert.equal(checks, 0);
    await page.click('#en-verify');
    await page.waitForSelector('#en-verified .alert-info:text("Sample complete")');
    assert.equal(checks, 1);
});

test('a delayed filter result stays historical across a tab switch with polling off', async t => {
    const delayed = Promise.withResolvers();
    const calls = [];
    const page = await open(t, 'mappings', (path, body) => {
        assert.equal(path, 'management/mappings');
        calls.push(body);
        if (calls.length === 2) return delayed.promise;
        return response(body.search ? [waiting] : [row]);
    });
    await page.waitForSelector('#en-rows button');
    await page.uncheck('#en-auto');
    await page.fill('#en-search', 'waiting');
    await page.press('#en-search', 'Enter');
    await page.waitForSelector('#en-rows button:disabled');
    await page.evaluate(() => {
        for (const value of [true, false]) {
            Object.defineProperty(document, 'hidden', {value, configurable: true});
            document.dispatchEvent(new Event('visibilitychange'));
        }
    });
    delayed.resolve(response([stopped]));
    await page.waitForFunction(() => !$.active);
    assert.equal(calls.length, 2);
    assert.match(await page.textContent('#en-list-error'), /historical.*filters/);
    assert.match(await page.textContent('#en-rows'), /multi/);
    await page.click('#en-refresh');
    await page.waitForSelector('#en-rows button:text("waiting")');
    assert.equal(await page.textContent('#en-list-error'), '');
});

test('verification invalidates the gateway summary and supersedes late status reads', {timeout:15000}, async t => {
    const started = Promise.withResolvers(), old = Promise.withResolvers(), verification = Promise.withResolvers();
    const nextStatus = Promise.withResolvers(), statusRequested = Promise.withResolvers();
    let reads = 0, lists = 0;
    const page = await open(t, 'mappings', path => {
        if (path === 'management/mappings') {
            lists++;
            return response([row]);
        }
        if (path === 'management/verify') return verification.promise;
        if (path === 'management/status') {
            if (++reads === 1) {
                started.resolve();
                return old.promise;
            }
            statusRequested.resolve();
            return nextStatus.promise;
        }
    }, {summary:true});
    await started.promise;
    await page.uncheck('#en-auto');
    await page.click('#en-verify');
    await page.waitForSelector('#en-gateway-summary:text("Protection may have changed")');
    verification.resolve({...sample, complete:false, containment:'Pending'});
    await page.waitForSelector('#en-verified .alert-warning:text("Pending")');
    await statusRequested.promise;
    assert.equal(lists, 1);
    nextStatus.resolve({health:'Degraded', incidents:['Conflict']});
    await page.waitForSelector('#en-gateway-summary:text("Incident")');
    old.resolve({health:'Healthy'});
    await page.waitForFunction(() => !$.active);
    assert.equal(reads, 2);
    assert.equal(lists, 2);
    assert.match(await page.textContent('#en-gateway-summary'), /Degraded.*Incident/);
});

test('emergency disable while hidden leaves the old list marked historical', async t => {
    const page = await open(t, 'mappings', () => response([row]));
    await page.waitForSelector('#en-rows button');
    await page.uncheck('#en-auto');
    await page.evaluate(() => {
        document.dispatchEvent(new Event('enat-stopping'));
        Object.defineProperty(document, 'hidden', {value:true, configurable:true});
        document.dispatchEvent(new Event('visibilitychange'));
        document.dispatchEvent(new Event('enat-disabled'));
        Object.defineProperty(document, 'hidden', {value:false, configurable:true});
        document.dispatchEvent(new Event('visibilitychange'));
    });
    assert.match(await page.innerText('#en-list-error'), /historical/);
    await page.click('#en-refresh');
    await page.waitForSelector('#en-list-error:empty', {state:'attached'});
});

test('filters supersede delayed results, page and expansion survive polling, failures retain timestamp', async t => {
    const calls = [];
    let release, fail = false;
    const block = new Promise(resolve => { release = resolve; });
    const page = await open(t, 'mappings', async (path, body) => {
        if (path === 'management/detail') return {...sample, row, revision: '8'};
        if (path !== 'management/mappings') return;
        calls.push(body);
        if (calls.length === 1) {
            await block;
            return response([waiting]);
        }
        if (fail) throw Object.assign(Error('Unavailable'), {status: 503});
        return response([row], {total: 26, page: body.page, revision: body.page === 2 ? '8' : '7'});
    });
    await page.waitForSelector('select[name=sort]');
    await page.clock.install();
    await page.fill('#en-search', 'wan');
    await page.selectOption('select[name=sort]', 'owner');
    await page.selectOption('select[name=risk]', 'Waiting');
    release();
    await page.waitForSelector('#en-rows button:text("multi")');
    assert.equal(calls.length, 2);
    assert.equal(calls[1].sort, 'owner');
    assert.equal(calls[1].search, 'wan');
    assert.equal(calls[1].risk, 'Waiting');
    await page.click('#en-next');
    await page.waitForSelector('#en-revision .alert');
    await page.click('#en-rows button');
    await page.waitForSelector('.en-detail');
    const count = calls.length;
    await page.clock.fastForward(30100);
    await page.waitForFunction(() => !window.jQuery.active);
    assert.equal(calls.length, count + 1);
    assert.equal(calls.at(-1).page, 2);
    assert.equal(await page.locator('.en-detail').count(), 1);
    await page.uncheck('#en-auto');
    await page.clock.fastForward(61000);
    assert.equal(calls.length, count + 1);
    const timestamp = await page.textContent('#en-asof');
    fail = true;
    await page.selectOption('select[name=family]', 'IPv6');
    await page.waitForSelector('#en-list-error .alert-danger');
    assert.equal(await page.textContent('#en-asof'), timestamp);
    assert.equal(await page.isEnabled('#en-prev'), true);
    assert.equal(await page.isEnabled('#en-rows button'), true);
    assert.equal(await page.locator('.en-detail').count(), 1);
});

test('stale details cannot be attached to another revision', async t => {
    let calls = 0;
    const page = await open(t, 'mappings', path => {
        if (path === 'management/mappings') {
            calls++;
            return response([row], {revision: String(calls)});
        }
        if (path === 'management/detail') return {...sample, row, revision: '1'};
    });
    await page.waitForSelector('#en-rows button');
    await page.click('#en-refresh');
    await page.waitForSelector('#en-asof:text("Revision 2")');
    await page.click('#en-rows button');
    await page.waitForSelector('#en-list-error .alert-danger:text("Detail changed")');
    assert.equal(await page.locator('.en-detail').count(), 0);
    assert.match(await page.textContent('#en-asof'), /Revision 2/);
});

test('same revision cannot mix distinct observation batches', async t => {
    const page = await open(t, 'mappings', path => path === 'management/mappings'
        ? response([row], {sampleId:'22'}) : {...sample,row,sampleId:'23'});
    await page.click('#en-rows button');
    await page.waitForSelector('#en-list-error .alert-danger:text("Detail changed")');
    assert.equal(await page.locator('.en-detail').count(), 0);
});

test('Status links preselect only supported mapping filters', async t => {
    const calls = [];
    const page = await open(t,'mappings',(path,body) => {
        calls.push(body);
        return response([]);
    },{query:'?risk=Withdraw&phase=bad&sort=other'});
    await page.waitForSelector('#en-count:text("0 declarations")');
    assert.deepEqual(calls,[{page:1,size:25,risk:'Withdraw'}]);
    assert.equal(await page.inputValue('select[name=risk]'),'Withdraw');
});

test('desktop declaration summary occupies one row', async t => {
    const page = await open(t,'mappings',() => response([row]));
    await page.waitForSelector('.en-summary');
    const offsets = await page.locator('.en-summary > div').evaluateAll(nodes => nodes.map(el => el.offsetTop));
    assert.equal(offsets.length,4);
    assert.equal(new Set(offsets).size,1);
});
