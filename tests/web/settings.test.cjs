const {test} = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

const policy = {
    revision: '7', interface: 'wan', maxMappings: 3, maxEndpoints: 5,
    stabilitySeconds: 60, inspectionMinutes: 1, sharing: [],
    rules: [
        {name: '<img src=x>', enabled: true, families: ['IPv4', 'IPv6'], modes: ['DNAT'],
            addressTypes: ['Static', 'Dynamic'], protocols: ['TCP'], addressCategories: ['GlobalUnicast'], externalPorts: ['443']},
        {name: 'Direct', enabled: true, families: ['IPv6'], modes: ['Firewall'],
            addressTypes: ['Direct'], protocols: ['UDP'], addressCategories: ['GlobalUnicast'],
            targetCIDRs: ['2001:db8::/64'], externalPorts: ['443'], targetPorts: ['443']}
    ]
};
const impact = {affected: ['test-id'], stopped: ['test-id'], withdrawals: ['test-id'], rebindRequired: null};
const snapshot = configuration => ({configuration, registerAnchors: true, usedMappings: 1, usedEndpoints: 2});

test('read-only access displays the policy without enabling edits or writes', async t => {
    const calls = [];
    const page = await open(t, 'settings', path => {
        calls.push(path);
        return snapshot(policy);
    }, {readOnly:true});
    await page.waitForSelector('#en-rule-1');
    assert.equal(await page.inputValue('#en-rule-1'), 'Direct');
    assert.match(await page.innerText('#en-state'), /Read-only/);
    for (const selector of ['#en-rule-1', '#en-interval', '#en-add', '#en-check']) {
        assert.equal(await page.isDisabled(selector), true);
    }
    assert.equal(await page.locator('#en-review button').count(), 0);
    assert.deepEqual(calls, ['settings/get']);
});

test('native text controls and grid columns fit the settings panels', async t => {
    const page = await open(t, 'settings', () => snapshot(policy));
    await page.waitForSelector('#en-rule-1');
    assert.equal(await page.locator('#en-settings input:not([type])').count(), 0);
    await page.addStyleTag({content:'.row {margin-inline:-19px}'});
    for (const width of [1200, 360]) {
        await page.setViewportSize({width, height:800});
        assert(await page.locator('#en-settings .panel, #en-rules .well').evaluateAll(
            panels => panels.every(panel => panel.scrollWidth <= panel.clientWidth)));
    }
});

test('policy editor preserves grants and explicit sharing, invalidates review and reports committed risks', async t => {
    let current = policy;
    const posts = [];
    const page = await open(t, 'settings', (path, body) => {
        if (path === 'settings/get') return snapshot(current);
        posts.push({path, body});
        if (path === 'settings/preflight') return {revision: '7', ...impact};
        if (path === 'settings/commit') {
            current = {...body, revision: '8'};
            return {committed: true, revision: '8', ...impact, rebindRequired:true, withdrawalCheck:'Unconfirmed', risks: [{scope: 'Mappings', reason: 'PendingOperation',
                mappingIds: ['test-id']}, {scope:'Gateway', reason:'PendingOperation', deviations:[{address:'<img src=x>'}]}],
                recalculation: {error:'EvidenceIncomplete'}};
        }
    });
    await page.waitForSelector('#en-rule-1');
    assert.equal(await page.isEditable('#en-interface'), false);
    await page.fill('#en-mappings', '0');
    await page.fill('#en-wait', '0');
    await page.click('#en-check');
    assert.equal(posts.length, 0);
    await page.fill('#en-wait', '120');
    await page.fill('#en-rule-0', 'Safe <img src=x>');
    await page.check('[aria-label="IPv4 · Static · TCP Addresses"]');
    await page.check('[aria-label="IPv4 · Static · TCP Ports"]');
    await page.click('#en-check');
    await page.waitForSelector('#en-review button');
    assert.equal(await page.locator('#en-review img').count(), 0);
    assert.match(await page.innerText('#en-review'), /test-id/);
    assert.match(await page.innerText('#en-review'), /Determined after withdrawal/);
    await page.fill('#en-interval', '5');
    assert.equal(await page.locator('#en-review button').count(), 0);
    await page.click('#en-check');
    await page.click('#en-review button');
    await page.getByText('Revision 8', {exact: true}).waitFor();
    assert.match(await page.innerText('#en-result'), /Committed.*8/);
    assert.match(await page.innerText('#en-result'), /PendingOperation/);
    assert.match(await page.innerText('#en-result'), /EvidenceIncomplete/);
    await page.click('#en-result summary');
    assert.match(await page.innerText('#en-result details pre'), /<img src=x>/);
    assert.equal(await page.locator('#en-result img').count(), 0);
    assert.deepEqual(posts.map(p => p.path), ['settings/preflight', 'settings/preflight', 'settings/commit']);
    assert.deepEqual(posts[1].body, posts[2].body);
    assert.deepEqual(posts[2].body, {...policy, maxMappings: 0, stabilitySeconds: 120, inspectionMinutes: 5,
        rules: [{...policy.rules[0], name: 'Safe <img src=x>'}, policy.rules[1]],
        sharing: [{family: 'IPv4', addressType: 'Static', protocol: 'TCP', mode: 'DNAT', multipleExternalEntries: ['Addresses', 'Ports']}]});
});

for (const [status, message] of [[409, 'StaleRevision'], [503, 'EvidenceIncomplete']]) {
    test('read back and keep draft without replay after ' + message, async t => {
        let reads = 0, commits = 0;
        const page = await open(t, 'settings', path => {
            if (path === 'settings/get') return snapshot({...policy, revision: String(7 + reads++)});
            if (path === 'settings/preflight') return {revision: '7', ...impact};
            if (path === 'settings/commit') {
                commits++;
                throw Object.assign(new Error(message), {status});
            }
        });
        await page.fill('#en-interval', '10');
        await page.click('#en-check');
        await page.click('#en-review button');
        await page.waitForSelector('#en-error table');
        assert.equal(await page.inputValue('#en-interval'), '10');
        assert.equal(await page.isDisabled('#en-check'), true);
        assert.equal(commits, 1);
        assert.equal(reads, 2);
        page.once('dialog', dialog => dialog.accept());
        await page.click('#en-reload');
        await page.getByText('Revision 9', {exact: true}).waitFor();
        assert.equal(await page.inputValue('#en-interval'), '1');
    });
}

test('empty policy, adding and removing a rule, and rejected profile on a narrow screen', async t => {
    const page = await open(t, 'settings', path => {
        if (path === 'settings/get') return {configuration: {...policy, rules: [], maxMappings: 0, maxEndpoints: 0},
            usedMappings: 0, usedEndpoints: 0, registerAnchors: false};
        if (path === 'settings/preflight') throw Object.assign(new Error('Invalid profile combination'), {status: 400});
    });
    await page.setViewportSize({width: 390, height: 844});
    await page.click('#en-add');
    assert.equal(await page.isEditable('#en-interface'), true);
    await page.fill('#en-rule-0', 'New');
    await page.fill('#en-externalPorts-0', '80, 443-445');
    await page.check('[aria-label="Firewall"]');
    await page.click('#en-check');
    await page.getByText('Invalid profile combination').waitFor();
    assert.equal(await page.locator('#en-review button').count(), 0);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
    await page.getByText('Remove rule').click();
    assert.equal(await page.isDisabled('#en-check'), true);
});

test('interval change without candidates distinguishes skipped checks from verification', async t => {
    let current = policy;
    const impact = {affected:[], stopped:[], withdrawals:[], rebindRequired:false};
    const page = await open(t, 'settings', (path, body) => {
        if (path === 'settings/get') return snapshot(current);
        if (path === 'settings/preflight') return {revision:'7', ...impact};
        if (path === 'settings/commit') {
            current = {...body, revision:'8'};
            return {committed:true, revision:'8', ...impact, withdrawalCheck:'NotRun', risks:[]};
        }
    });
    await page.waitForSelector('#en-rule-1');
    await page.fill('#en-interval','5');
    await page.click('#en-check');
    await page.waitForSelector('#en-review button');
    assert.match(await page.innerText('#en-review'), /Recalculation expected: No/);
    await page.click('#en-review button');
    await page.getByText('Revision 8', {exact:true}).waitFor();
    assert.match(await page.innerText('#en-result'), /Withdrawal PF check: Not run/);
    assert.match(await page.innerText('#en-result'), /Recalculation not requested/);
    assert.ok(await page.locator('#en-result.alert-success').count());
});

test('confirmed commit without a revision preserves risks and requires explicit reload', async t => {
    let current = policy, commits = 0;
    const page = await open(t, 'settings', (path, body) => {
        if (path === 'settings/get') return snapshot(current);
        if (path === 'settings/preflight') return {revision:'7', ...impact};
        if (path === 'settings/commit') {
            commits++;
            current = {...body, revision:'8'};
            return {committed:true, revision:null, ...impact, withdrawalCheck:'Unconfirmed',
                risks:[{scope:'Mappings', reason:'PendingOperation', mappingIds:['test-id']}]};
        }
    });
    await page.fill('#en-interval', '5');
    await page.click('#en-check');
    await page.click('#en-review button');
    await page.getByText('Reload required', {exact:true}).waitFor();
    const receipt = await page.innerText('#en-result.alert-warning');
    assert.match(receipt, /Committed · Revision unavailable/);
    assert.match(receipt, /PendingOperation · test-id/);
    assert.match(receipt, /Do not repeat the commit/);
    assert.doesNotMatch(await page.innerText('#en-error'), /outcome unknown/);
    assert.equal(await page.isDisabled('#en-interval'), true);
    page.once('dialog', dialog => dialog.accept());
    await page.click('#en-reload');
    await page.getByText('Revision 8', {exact:true}).waitFor();
    assert.equal(await page.isEditable('#en-interval'), true);
    assert.equal(commits, 1);
});

test('a second commit archives the previous success before the response arrives', async t => {
    let current = policy, signalRequest, release;
    const requested = new Promise(resolve => { signalRequest = resolve; });
    const response = new Promise(resolve => { release = resolve; });
    const page = await open(t, 'settings', (path, body) => {
        if (path === 'settings/get') return snapshot(current);
        if (path === 'settings/preflight') return {revision:current.revision, ...impact};
        if (path === 'settings/commit') {
            if (current.revision === '8') {
                signalRequest();
                return response.then(() => { throw Object.assign(new Error('EvidenceIncomplete'), {status:503}); });
            }
            current = {...body, revision:'8'};
            return {committed:true, revision:'8', ...impact, rebindRequired:false, withdrawalCheck:'Checked', risks:[]};
        }
    });
    for (const interval of ['5', '10']) {
        await page.fill('#en-interval', interval);
        await page.click('#en-check');
        await page.click('#en-review button');
        if (interval === '5') await page.waitForSelector('#en-result.alert-success');
    }
    await page.waitForSelector('#en-result details summary');
    assert.equal(await page.locator('#en-result.alert-success').count(), 0);
    await requested;
    release();
    await page.waitForSelector('#en-error table');
    assert.match(await page.textContent('#en-result details'), /Committed · Revision 8/);
});

test('a numeric policy revision never unlocks the editor', async t => {
    const page = await open(t, 'settings', () => snapshot({...policy, revision:7}));
    await page.waitForSelector('#en-error p:text("Unknown revision")');
    assert.ok(await page.isDisabled('#en-interval'));
    assert.ok(await page.isDisabled('#en-check'));
});
