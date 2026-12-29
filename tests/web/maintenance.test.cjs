const test = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

const status = {revision:'7', pending:false, disabling:false, emergencyDisabled:true, retiring:false,
    saveFailed:false, policyUnreadable:false, risks:{Withdraw:0}, orphanCount:0, incidents:[], rollbackId:null};
const response = {accepted:true, revision:'8', protection:{complete:true, emergencyDisabled:true, retiring:false}, risks:[]};
const mapping = {mappingId:'m'.repeat(128), family:'IPv4', protocol:'TCP', mode:'DNAT', addressType:'Dynamic',
    interface:'wan', externalPort:8010, targetAddress:'192.0.2.3', targetPort:80};
const row = {phase:'Stopped', mappingVersion:'2', mapping:{...mapping, externalAddress:'', metadata:{owner:'<img>'}}};

test('retirement needs confirmed absence of device events and rollback after each refresh', async t => {
    let current = status;
    const page = await open(t, 'maintenance', path => {
        assert.equal(path, 'management/status');
        return current;
    });
    await page.check('#en-retire-consent');
    for (const change of [{incidents:[{eventId:'pending'}]}, {rollbackId:'old'}, {incidents:null}, {rollbackId:undefined}]) {
        current = {...status, ...change};
        await page.click('#en-review');
        await page.waitForSelector('#en-maint fieldset:enabled');
        assert.match(await page.innerText('#en-state'), /Permanent retirement disables Resume/);
        assert.ok(await page.isDisabled('#en-retire-consent'));
        assert.ok(await page.isDisabled('#en-retire'));
    }
    current = status;
    await page.click('#en-review');
    await page.waitForSelector('#en-retire-consent:enabled');
    assert.ok(await page.isDisabled('#en-retire'));
});

test('cleanup binds a single reread declaration, isolation consent and revision on mobile', async t => {
    const writes = [];
    let stale = true;
    const page = await open(t, 'maintenance', (path, body) => {
        if (path === 'management/status') return status;
        if (path === 'management/mappings') {
            assert.deepEqual(body, {search:'m', page:1, size:10});
            return {revision:'7', rows:[row, {...row,phase:'Active'}], total:2, page:1};
        }
        if (path === 'management/detail') {
            assert.deepEqual(body,{revision:'7',mappingId:mapping.mappingId});
            return {revision:'7', row:stale ? {...row, mappingVersion:'3'} : row};
        }
        if (path === 'maintenance/cleanup') {
            writes.push(body);
            return response;
        }
    });
    await page.setViewportSize({width:320,height:740});
    await page.fill('#en-search','m');
    const review = async () => {
        await page.click('#en-find button');
        await page.click('#en-options button');
        await page.waitForSelector('#en-maint fieldset:enabled');
    };
    await review();
    assert.match(await page.innerText('#en-state'), /Identity or revision changed/);
    assert.equal(await page.locator('#en-selected input').count(),0);
    stale = false;
    await page.click('#en-review');
    await review();
    assert.ok(await page.locator('#en-options button').last().isDisabled());
    assert.ok(await page.isDisabled('#en-selected button'));
    assert.equal(await page.locator('img').count(),0);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.check('#en-selected input');
    page.once('dialog', d => d.dismiss());
    await page.click('#en-selected button');
    assert.equal(writes.length,0);
    page.once('dialog', d => d.accept());
    await page.click('#en-selected button');
    await page.waitForSelector('#en-maint fieldset:enabled');
    assert.deepEqual(writes,[{expectedRevision:'7',mappingVersion:'2',mapping}]);
    assert.match(await page.innerText('#en-action-result'),/No unresolved risks reported/);
});

test('disable invalidates consent, retry reports risks, uncertain enable requires fresh read, retirement is separate', async t => {
    const writes = [];
    const page = await open(t, 'maintenance', (path, body) => {
        if (path === 'management/status') return status;
        writes.push([path,body]);
        if (path === 'maintenance/retry') return {revision:'07', risks:[
            {scope:'Mappings',reason:'PendingOperation',mappingIds:['old']},
            {scope:'Gateway',reason:'EvidenceIncomplete',mappingIds:[],deviations:[{address:'<img src=x>'}]}
        ]};
        if (path === 'maintenance/enable') throw Object.assign(Error('Timeout'),{status:504});
        if (path === 'maintenance/retire') return {...response,protection:{...response.protection, retiring:true}};
    });
    page.on('dialog', d => d.accept());
    await page.check('#en-retire-consent');
    await page.evaluate(() => document.dispatchEvent(new Event('enat-disabled')));
    assert.ok(await page.isDisabled('#en-retire'));
    await page.evaluate(() => document.dispatchEvent(new Event('enat-setup')));
    await page.click('#en-retry');
    await page.waitForSelector('#en-maint fieldset:enabled');
    assert.match(await page.innerText('#en-action-result'),/PendingOperation · old/);
    assert.match(await page.innerText('#en-action-result .alert-warning'),/Revision: Unknown/);
    await page.click('#en-action-result summary');
    assert.match(await page.innerText('#en-action-result details pre'), /<img src=x>/);
    assert.equal(await page.locator('#en-action-result img').count(), 0);
    await page.click('#en-review');
    await page.click('#en-enable');
    await page.waitForSelector('#en-maint fieldset:enabled');
    assert.match(await page.innerText('#en-action-result'),/Outcome unknown/);
    assert.ok(await page.isDisabled('#en-enable'));
    await page.click('#en-review');
    await page.check('#en-retire-consent');
    await page.click('#en-retire');
    await page.waitForSelector('#en-maint fieldset:enabled');
    assert.deepEqual(writes, [['maintenance/retry',{}], ['maintenance/enable',{expectedRevision:'7'}],
        ['maintenance/retire',{expectedRevision:'7',confirmRetire:true}]]);
});

test('maintenance invalidates the separate integration check and blocks overlapping actions', async t => {
    let started;
    const pending = new Promise(resolve => { started = resolve; });
    const page = await open(t, 'maintenance', path => {
        if (path === 'management/status') return status;
        if (path === 'maintenance/verify') return {revision:'7',registerAnchors:true,anchors:'Mismatch',protected:false};
        if (path === 'maintenance/retry') return new Promise(resolve => started(resolve));
    }, {fragments:['setup','maintenance'],scripts:['maintenance','setup']});
    page.on('dialog', dialog => dialog.accept());
    await page.waitForSelector('#en-new', {state:'hidden'});
    assert.match(await page.innerText('#en-maint .panel-default:has(#en-retire) .panel-heading'), /Permanent action/);
    await page.click('#en-check');
    await page.waitForSelector('#en-apply:enabled');
    await page.click('#en-retry');
    await page.waitForSelector('#en-setup[inert]');
    assert.ok(await page.isDisabled('#en-apply'));
    assert.equal(await page.innerText('#en-protected'), 'Unknown');
    const finish = await pending;
    finish(response);
    await page.waitForSelector('#en-setup:not([inert])');
    assert.ok(await page.isDisabled('#en-apply'));
});

for (const late of [false, true]) {
    test('enable receipt arriving ' + (late ? 'after' : 'before') + ' disable is historical', async t => {
        const enable = Promise.withResolvers();
        const page = await open(t, 'maintenance', path => {
            if (path === 'management/status') return status;
            if (path === 'maintenance/enable') return enable.promise;
            if (path === 'maintenance/disable') return {...response, revision:'9'};
        }, {fragments:['setup','maintenance'], scripts:['maintenance','setup'], emergency:true, summary:true});
        page.on('dialog', dialog => dialog.accept());
        await page.click('#en-enable');
        await page.waitForSelector('#en-maint fieldset:disabled');
        const finish = () => enable.resolve({...response, protection:{complete:true, emergencyDisabled:false}});
        if (!late) {
            finish();
            await page.waitForSelector('#en-action-result .alert-info');
        }
        await page.click('#en-stop');
        await page.waitForSelector('#en-stop-result .alert-success');
        if (late) finish();
        await page.waitForSelector('#en-maint fieldset:enabled');
        assert.match(await page.innerText('#en-stop-result'), /Disable persisted.*Revision 9/);
        assert.match(await page.innerText('#en-action-result'), /Historical receipt only/);
        assert.ok(await page.isHidden('#en-action-result .alert-info'));
        assert.ok(await page.isDisabled('#en-enable'));
        await page.click('#en-action-result summary');
        assert.match(await page.innerText('#en-action-result'), /Revision: 8.*Emergency disabled: No/);
    });
}

test('enable archives the earlier emergency disable receipt before the response', async t => {
    const enable = Promise.withResolvers();
    let stopped = false;
    const page = await open(t, 'maintenance', path => {
        if (path === 'management/status') return {...status, revision:stopped ? '8' : '7', emergencyDisabled:stopped};
        if (path === 'maintenance/disable') { stopped = true; return response; }
        if (path === 'maintenance/enable') return enable.promise;
    }, {fragments:['setup','maintenance'], scripts:['maintenance','setup'], emergency:true, summary:true});
    page.on('dialog', dialog => dialog.accept());
    await page.click('#en-stop');
    await page.waitForSelector('#en-stop-result .alert-success');
    await page.click('#en-review');
    await page.click('#en-enable');
    await page.waitForSelector('#en-action-result .alert-warning');
    assert.ok(await page.isHidden('#en-stop-result .alert-success'));
    enable.resolve({...response, revision:'9', protection:{complete:true, emergencyDisabled:false}});
    await page.waitForSelector('#en-action-result .alert-info');
    assert.match(await page.innerText('#en-action-result'), /Revision: 9.*Emergency disabled: No/);
    assert.match(await page.innerText('#en-stop-result'), /Historical receipt only/);
    assert.ok(await page.isHidden('#en-stop-result .alert-success'));
    await page.click('#en-stop-result summary');
    assert.match(await page.innerText('#en-stop-result'), /Disable persisted.*Revision 8/);
});
