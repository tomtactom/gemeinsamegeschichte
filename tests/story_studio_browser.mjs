import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const browser=await chromium.launch({headless:true});
const origin='http://127.0.0.1:8082';
try{
    for(const viewport of [{width:360,height:800},{width:768,height:1024},{width:1440,height:900}]){
        const context=await browser.newContext({viewport,reducedMotion:'reduce'});
        const page=await context.newPage();
        const errors=[];page.on('pageerror',error=>errors.push(String(error)));
        await page.goto(origin+'/index.php');
        const writing=page.locator('.story-card[data-story-status="ongoing"] h3 a').filter({hasText:'Offene Runde'}).first();
        const path=await writing.getAttribute('href');
        const done=await page.locator('.story-card[data-story-status="completed"] h3 a').first().getAttribute('href');
        assert(path&&done);
        await page.goto(new URL(path,origin).href);
        await page.locator('#story-studio[data-scene="writing"]').waitFor();
        await page.locator('#sentence').fill('Ein neuer Satz.');
        await page.locator('#sentence2').fill('Ein weiterer Satz.');
        assert.equal(await page.locator('#turn-submit').isEnabled(),true);
        assert.equal(await page.locator('.sentence-sheet[data-ready="true"]').count(),2);
        await page.locator('#studio-focus').click();
        assert.equal(await page.locator('#story-studio').getAttribute('data-focus'),'on');
        await page.keyboard.press('Escape');
        assert.equal(await page.locator('#story-studio').getAttribute('data-focus'),'off');
        assert.equal(await page.locator('#sentence').inputValue(),'Ein neuer Satz.');
        const layout=await page.locator('.studio-workspace').evaluate(el=>getComputedStyle(el).gridTemplateColumns.split(' ').length);
        assert.equal(layout,viewport.width>850?2:1);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Writing page overflow '+viewport.width);
        await page.goto(new URL(done,origin).href);
        await page.locator('#story-studio[data-scene="finale"]').waitFor();
        await page.locator('[data-reading-size="large"]').click();
        assert.equal(await page.locator('#reading-book').getAttribute('data-reading-size'),'large');
        await page.locator('a[href="#reading-text"]').click();
        assert.equal(await page.locator('#reading-text').isVisible(),true);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Finale overflow '+viewport.width);
        assert.deepEqual(errors,[]);
        await context.close();
        console.log('Story Studio real Chromium: '+viewport.width+'×'+viewport.height+' passed');
    }
}finally{await browser.close();}
