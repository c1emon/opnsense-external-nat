// Static Volt fragments + simulated JSON endpoints. No appliance, session or network.
const {chromium} = require('playwright-core');
const fs = require('node:fs');
const path = require('node:path');
const src = path.resolve(__dirname, '../../net/external-nat/src');
const read = file => fs.readFileSync(file, 'utf8');
const fragment = name => read(src + '/opnsense/mvc/app/views/Clemon/ExternalNat/' + name + '.volt');
async function open(t, name, dispatch, options = {}) {
    const browser = await chromium.launch(process.env.CHROME_BIN ? {executablePath:process.env.CHROME_BIN}
        : fs.existsSync(chromium.executablePath()) ? {} : {channel:'chrome'});
    t.after(() => browser.close());
    const page = await browser.newPage({viewport:{width:1200,height:900}});
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    t.after(() => require('node:assert/strict').deepEqual(errors, []));
    await page.route('**/*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        if (url.origin !== 'http://local.test') return route.abort();
        if (req.isNavigationRequest()) return route.fulfill({contentType:'text/html',body:'<!doctype html><main class="container-fluid"></main>'});
        if (!url.pathname.startsWith('/api/external_nat/')) return route.abort();
        try {
            const body = req.postData() ? req.postDataJSON() : undefined;
            const json = await dispatch(url.pathname.slice('/api/external_nat/'.length), body, url.searchParams);
            if (json === undefined) throw Error('Unexpected route ' + url.pathname);
            await route.fulfill({json});
        } catch (e) {
            if (!e.status) errors.push(e.message);
            await route.fulfill({status:e.status || 500, json:{error:{code:e.message}}});
        }
    });
    await page.goto('http://local.test/' + (options.query || ''));
    await page.addStyleTag({content:read(require.resolve('bootstrap/dist/css/bootstrap.css'))});
    await page.addScriptTag({path:require.resolve('jquery')});
    await page.addScriptTag({path:require.resolve('bootstrap/dist/js/bootstrap.js')});
    const emergency = options.emergency ? fragment('index').split('\n')
        .filter(line => /id="en-stop(-result)?"/.test(line)).join('\n').replace(/\{\{ lang\._\('([^']+)'\) \}\}/g, '$1') : '';
    const summary = options.summary ? fragment('index').split('\n').find(line => line.includes('id="en-gateway-summary"')) : '';
    const html = emergency + summary + (options.fragments || [name]).map(fragment).join('\n');
    await page.locator('main').evaluate((m,h) => { m.innerHTML=h; }, html);
    for (const script of ['common', ...(options.scripts || [name])]) {
        await page.addScriptTag({path:src+'/opnsense/www/js/external_nat/'+script+'.js'});
    }
    return page;
}
module.exports = {open};
