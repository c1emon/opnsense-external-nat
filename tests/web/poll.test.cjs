const test = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./fixture.cjs');

test('polling coalesces overlapping refreshes and suspends hidden or unchecked views', async t => {
    const page = await open(t,'setup',()=>{}, {scripts:[]});
    await page.clock.install();
    await page.evaluate(() => {
        const toggle = $('<input type="checkbox" checked>').appendTo('body');
        let hidden = false;
        Object.defineProperty(document, 'hidden', {get:()=>hidden});
        window.change = (value, checked) => {
            hidden = value;
            if (checked === undefined) document.dispatchEvent(new Event('visibilitychange'));
            else toggle.prop('checked',checked).trigger('change');
        };
        window.calls = 0;
        window.refresh = ENat.poll(30, async () => {
            if (++window.calls === 1) await new Promise(resolve => { window.finish = resolve; });
        },toggle[0]);
    });
    await page.evaluate(() => { refresh(); refresh(); });
    assert.equal(await page.evaluate(()=>calls),1);
    await page.evaluate(()=>finish());
    assert.equal(await page.evaluate(()=>calls),2);
    await page.clock.fastForward(31000);
    assert.equal(await page.evaluate(()=>calls),3);
    await page.evaluate(()=>change(true));
    await page.clock.fastForward(31000);
    assert.equal(await page.evaluate(()=>calls),3);
    await page.evaluate(()=>change(false));
    await page.evaluate(()=>change(false,false));
    await page.clock.fastForward(31000);
    assert.equal(await page.evaluate(()=>calls),4);
});
