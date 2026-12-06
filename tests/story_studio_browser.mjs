import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const browser=await chromium.launch({headless:true});
const origin='http://127.0.0.1:8082';
try{
    for(const viewport of [{width:360,height:800},{width:718,height:875},{width:768,height:1024},{width:1440,height:900}]){
        const context=await browser.newContext({viewport,reducedMotion:'reduce',colorScheme:viewport.width===718?'dark':'light'});
        const page=await context.newPage();
        const errors=[];page.on('pageerror',error=>errors.push(String(error)));
        await page.goto(origin+'/create_story.php');
        await page.locator('#cookie-reject').click();
        assert.equal(await page.locator('#cookie-banner').isVisible(),false);
        assert.equal(await page.locator('.game-mode-card').count(),6);
        for(const mode of ['classic','decision','reverse','dice','secret','emotion']){
            const card=page.locator('.game-mode-card').filter({has:page.locator('input[value="'+mode+'"]')});
            await card.click();assert.equal(await card.locator('input').isChecked(),true);
            assert.equal(await page.locator('#preview-game').textContent(),await card.locator('strong').textContent());
            assert.equal(await page.locator('#decision-quorum-field').isVisible(),mode==='decision');
        }
        assert(await page.locator('.game-mode-card').evaluateAll(cards=>cards.every(card=>{
            const outer=card.getBoundingClientRect();
            return Array.from(card.querySelectorAll('strong,small')).every(el=>{const r=el.getBoundingClientRect();return r.right<=outer.right+1&&r.left>=outer.left-1&&el.scrollWidth<=el.clientWidth+1;});
        })),'Game card text overflow at '+viewport.width);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Creation page overflow '+viewport.width);
        assert(!(await context.cookies()).some(c=>c.name==='gg_reading_v1'||c.name==='gg_speed_v1'));
        await page.goto(origin+'/index.php');
        assert.equal(await page.locator('#cookie-banner').isVisible(),false);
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
        assert(!(await context.cookies()).some(c=>c.name==='gg_reading_v1'));
        await page.reload();assert.equal(await page.locator('#reading-book').getAttribute('data-reading-size'),'normal');
        await page.locator('#cookie-settings').click();await page.locator('#cookie-accept').click();
        await page.locator('[data-reading-size="large"]').click();
        assert((await context.cookies()).some(c=>c.name==='gg_reading_v1'&&c.value==='large'));
        await page.reload();assert.equal(await page.locator('#reading-book').getAttribute('data-reading-size'),'large');
        const otherTab=await context.newPage();await otherTab.goto(origin+'/index.php');
        await otherTab.locator('#cookie-settings').click();await otherTab.locator('#cookie-reject').click();
        await otherTab.close();await page.bringToFront();
        await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
        assert(!(await context.cookies()).some(c=>c.name==='gg_reading_v1'||c.name==='gg_speed_v1'));
        assert.equal(await page.locator('#reading-book').getAttribute('data-reading-size'),'normal');
        await page.locator('a[href="#reading-text"]').click();
        assert.equal(await page.locator('#reading-text').isVisible(),true);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Finale overflow '+viewport.width);
        assert.deepEqual(errors,[]);
        await context.close();
        console.log('Responsive creation, cookie choices and Story Studio Chromium: '+viewport.width+'×'+viewport.height+' passed');
    }
}finally{await browser.close();}
