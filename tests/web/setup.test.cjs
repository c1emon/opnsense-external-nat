const test = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

test('fresh setup requires consent, separate registration, reload and verification', async t => {
    let registered = false, loaded = false, reloads = 0;
    const page = await open(t,'setup', (route, body) => {
        if (route === 'maintenance/initialize') {
            assert.deepEqual(body,{confirmNew:true});
            return {configuration:{revision:'0'},registerAnchors:false};
        }
        if (route === 'maintenance/register') {
            assert.deepEqual(body,{revision:'0'});
            registered = true;
            return {revision:'1',registerAnchors:true};
        }
        if (route === 'maintenance/reload') {
            assert.deepEqual(body,{revision:'1',confirmGlobal:true});
            reloads++;
            loaded = true;
            return {reloadConfirmed:true};
        }
        if (route === 'maintenance/verify') return {registerAnchors:registered, revision:registered?'1':'0',
            interface:'wan', protected:false, nameAvailable:true, anchors:loaded?'Verified':'Mismatch'};
    });
    assert(await page.isVisible('#en-new:has(~ .panel #en-check) summary'));
    await page.click('summary');
    assert(await page.isDisabled('#en-init'));
    await page.check('#en-fresh');
    await page.click('#en-init');
    await page.waitForSelector('#en-setup-result :text("Storage initialized")');
    assert(await page.isHidden('#en-new'));
    await page.click('#en-register');
    page.once('dialog',d=>d.dismiss());
    await page.click('#en-apply');
    assert.equal(reloads,0);
    page.once('dialog',d=>d.accept());
    await page.click('#en-apply');
    await page.waitForSelector('#en-hooks:text("Verified")');
    assert.equal(reloads,1);
});

test('independent calls are informational and counts expire on failed verification', async t => {
    let success = true;
    const page = await open(t,'setup', () => {
        if (!success) throw Object.assign(Error('EvidenceIncomplete'), {status:503});
        return {revision:'4',registerAnchors:true,protected:false,anchors:'Verified',independentCalls:{rdr:1,filter:2}};
    });
    await page.click('#en-check');
    await page.waitForSelector('#en-independent:text("1 RDR, 2 filter")');
    assert(await page.isDisabled('#en-apply'));
    assert.match(await page.innerText('#en-setup-result'), /managed rules verified/);
    success = false;
    await page.click('#en-check');
    await page.waitForSelector('#en-setup-result .alert-danger');
    assert.equal(await page.innerText('#en-independent'), 'Unknown');
    assert(await page.isDisabled('#en-apply'));
});

test('unknown registration evidence is never a reload invitation', async t => {
    const page = await open(t,'setup', () => ({revision:'4',registerAnchors:true,protected:false,anchors:'Unknown',
        independentCalls:{rdr:1,filter:2}}));
    await page.click('#en-check');
    await page.waitForSelector('#en-revision:text("4")');
    assert.equal(await page.innerText('#en-independent'), 'Not verified');
    assert(await page.isDisabled('#en-apply'));
});

test('a stale reload confirmation explains that the hooks have already been repaired', async t => {
    const page = await open(t,'setup', route => {
        if (route === 'maintenance/verify') return {revision:'4',registerAnchors:true,protected:false,anchors:'Mismatch'};
        if (route === 'maintenance/reload') throw Object.assign(Error('AlreadyMounted'), {status:409});
    });
    await page.click('#en-check');
    page.once('dialog', d => d.accept());
    await page.click('#en-apply');
    await page.waitForSelector('#en-setup-result .alert-warning:text("Already mounted")');
    assert.match(await page.innerText('#en-setup-result'), /No global reload requested/);
    assert(await page.isDisabled('#en-apply'));
});

test('a busy verification after a reload only repeats verification', async t => {
    const calls = [];
    const page = await open(t,'setup', route => {
        calls.push(route);
        if (route === 'maintenance/reload') return {reloadConfirmed:true};
        if (calls.length === 3) throw Object.assign(Error('EvidenceIncomplete'), {status:503});
        return {revision:'1',registerAnchors:true,protected:false,anchors:calls.length === 1 ? 'Mismatch' : 'Verified'};
    });
    await page.click('#en-check');
    page.once('dialog', d => d.accept());
    await page.click('#en-apply');
    await page.waitForSelector('#en-hooks:text("Verified")');
    assert.deepEqual(calls, ['maintenance/verify','maintenance/reload','maintenance/verify','maintenance/verify']);
    assert.match(await page.innerText('#en-setup-result'), /Reload acknowledged/);
});

test('a late busy verification cannot overwrite the emergency stop notice', {timeout:15000}, async t => {
    const started = Promise.withResolvers(), release = Promise.withResolvers();
    let loaded = false;
    const page = await open(t,'setup', async route => {
        if (route === 'maintenance/reload') {
            loaded = true;
            return {reloadConfirmed:true};
        }
        if (!loaded) return {revision:'1',registerAnchors:true,protected:false,anchors:'Mismatch'};
        started.resolve();
        await release.promise;
        throw Object.assign(Error('EvidenceIncomplete'), {status:503});
    });
    await page.click('#en-check');
    page.once('dialog', d => d.accept());
    await page.click('#en-apply');
    await started.promise;
    await page.evaluate(() => document.dispatchEvent(new Event('enat-stopping')));
    release.resolve();
    await page.waitForSelector('#en-check:enabled');
    assert.match(await page.innerText('#en-setup-result'), /Protection may have changed/);
    assert.ok(await page.isDisabled('#en-apply'));
});
