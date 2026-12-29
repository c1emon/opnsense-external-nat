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
    await page.click('summary');
    assert(await page.isDisabled('#en-init'));
    await page.check('#en-fresh');
    await page.click('#en-init');
    await page.click('#en-register');
    page.once('dialog',d=>d.dismiss());
    await page.click('#en-apply');
    assert.equal(reloads,0);
    page.once('dialog',d=>d.accept());
    await page.click('#en-apply');
    await page.waitForSelector('#en-hooks:text("Verified")');
    assert.equal(reloads,1);
});

test('unknown registration evidence is never a reload invitation', async t => {
    const page = await open(t,'setup', () => ({revision:'4',registerAnchors:true,protected:false,anchors:'Unknown'}));
    await page.click('#en-check');
    await page.waitForSelector('#en-revision:text("4")');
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
