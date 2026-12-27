// Optional browser regression tests. Run a local PHP server before this script.
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, firefox, webkit } = require('playwright');
const source = require('../data/order.json');
const archive = require('../data/history/history.json');
const stages=['received','matching','issued','packing','partial','shipped','delivered'];
const root = new URL(process.argv[2] || 'http://127.0.0.1:8763/');
const browserType = {chromium, firefox, webkit}[process.env.ENGINE || 'chromium'];
const widths = [320, 360, 375, 390, 412, 511, 620, 650, 651, 730, 731, 768, 940, 941, 980, 1024, 1101, 1280, 1440];
const compact = value => value.replace(/\s+/g,' ').trim();
const text = async loc => compact(await loc.innerText());
const screenshots = process.env.SHOTS;
let checks = 0;
const verify = (ok, message) => {assert.ok(ok,message);checks++};

async function snap(page, name, fullPage = false) {
  if (!screenshots) return;
  await fs.mkdir(screenshots, {recursive:true});
  await page.screenshot({path:path.join(screenshots,name + '.png'),fullPage});
}
async function layout(page, label) {
  await page.waitForLoadState('load');
  await page.evaluate(()=>document.fonts.ready);
  const issues = await page.evaluate(() => {
    const bad = [];
    const width = document.documentElement.clientWidth;
    if (document.documentElement.scrollWidth > width+1) bad.push('page overflow');
    const milestones = Array.from(document.querySelectorAll('.steps li'), li=>li.offsetTop);
    if (milestones.length) {
      const expected = matchMedia('(max-width:650px)').matches ? [3,3] : [6];
      const groups = Array.from(new Set(milestones), top=>milestones.filter(y=>y===top).length);
      if (groups.join()!==expected.join()) bad.push(['step rows',groups]);
    }
    for (const el of document.querySelectorAll('h1,h2,.bar,.title-row,.overview,.back-link,.request-entry,.request-data,.past-order,.open-past,.past-file,.steps time,.payment-state,.download-note,.invoice-core,[open] summary,.stage-menu,.payer-detail,.filter,.amount,.button,.steps,.steps li,.shipment,.shipments,.list-total,.eta-selection,th,td')) {
      const r=el.getBoundingClientRect();
      if (!r.width || !r.height || el.closest('.sr')) continue;
      if (el.closest('thead') && innerWidth <= 940) continue;
      if (r.x < -1 || r.right > width+1 || el.scrollWidth > el.clientWidth+2) {
        bad.push([el.className || el.tagName,el.textContent.trim().slice(0,20),Math.round(r.x),Math.round(r.right),el.scrollWidth-el.clientWidth]);
      }
    }
    for (const tr of document.querySelectorAll('tbody tr:not([hidden])')) {
      const cells = [...tr.children].map(c=>c.getBoundingClientRect());
      cells.forEach((rect,i)=>cells.slice(i+1).forEach((other,j)=>{
        if (Math.min(rect.right,other.right)-Math.max(rect.left,other.left)>1 &&
            Math.min(rect.bottom,other.bottom)-Math.max(rect.top,other.top)>1) bad.push([tr.id,i,j,'collision']);
      }));
    }
    return bad;
  });
  verify(!issues.length, label+' '+JSON.stringify(issues.slice(0,6)));
}

async function download(page, paid=false) {
  const next=page.waitForEvent('download',{timeout:8000});
  await page.locator('.download').click();
  const file=await next;
  verify(file.suggestedFilename() === source.invoice.number+'.pdf','PDF name');
  const bytes=await fs.readFile(await file.path());
  const original=await fs.readFile(path.join(__dirname,'..','data','invoice-demo.pdf'));
  verify(bytes.equals(original), 'Downloaded PDF must equal the original file');
  verify((await text(page.locator('.payment'))).toLowerCase()===(paid?'оплачен':'не оплачен'),'Download must not change payment');
}

async function listing(page, stage, width) {
  await page.locator('.back-link').click();
  await page.waitForLoadState('load');
  verify(await text(page.locator('h1')) === 'Мои заявки','List heading');
  verify(await page.locator('.request-entry').count()===1,'One current request');
  verify((await text(page.locator('.open-order'))).includes(source.number),'Request in list');
  verify(await page.locator('.download').count()===(stages.indexOf(stage)>=2?1:0),'Document in requests');
  verify(await page.locator('.past-order').count()===3, 'Three separate archive documents');
  const label = {issued:'Счёт на 9 из 10',received:'Заявка принята',matching:'Подбор',
    packing:'Комплектация',partial:'Частично отгружено',shipped:'Отгружено по счёту',delivered:'Товар получен'}[stage];
  verify((await text(page.locator('.request-entry'))).includes(label),'Stage in list');
  verify(await page.locator('[data-list="current"] .followup-entry').count()===(stages.indexOf(stage)>2?1:0),'Follow-up only after payment');
  await layout(page,'list '+stage+' '+width);
  if (stage==='issued') {
    await snap(page,'requests-'+width);
    await download(page);
    await page.locator('.download-note').waitFor({state:'visible'});
    await layout(page,'list note '+width);
  }
  await page.locator('.open-order').click();
  await page.waitForLoadState('load');
  verify(new URL(page.url()).searchParams.get('stage')===(stage==='issued'?null:stage),'List preserves the stage');
}
async function archiveCheck(page,width) {
  await page.locator('.back-link').click();
  await page.waitForLoadState('load');
  await layout(page, 'history '+width);
  for (const [index,past] of archive.entries()) {
    const row=page.locator('.past-order').nth(index);
    verify((await text(row)).includes(past.number),'Order number in history');
    verify((await text(row)).includes('Счёт оплачен') && (await text(row)).includes('Товар получен'),'History state');
    const original=await fs.readFile(path.join(__dirname,'..','data','history',past.invoice.number+'.pdf'));
    const checkFile=async link=>{
      const next=page.waitForEvent('download',{timeout:8000});
      await link.click();
      const file=await next;
      verify(file.suggestedFilename()===past.invoice.number+'.pdf','Archive filename');
      verify((await fs.readFile(await file.path())).equals(original),'Correct archive PDF');
    };
    await checkFile(row.locator('.past-file'));
    await row.locator('.open-past').click();
    await page.waitForLoadState('load');
    await layout(page,'archive '+past.number+' '+width);
    verify((await text(page.locator('h1'))).includes(past.number),'Archive detail heading');
    verify(await text(page.locator('.payment'))==='Оплачен','Archive payment');
    verify(await page.locator('.steps time').count()===6, 'Archive dates');
    verify(await page.locator('tbody tr').count()===past.items.length,'Archive contents');
    verify(await page.locator('.stage-selector').count()===0,'Archive is immutable');
    verify(await page.locator('.dispatch-date').count()===past.items.length,'All shipped');
    verify(await text(page.locator('.list-total:visible strong'))===await text(page.locator('.amount strong')), 'Archive total matches invoice');
    verify(Number((await text(page.locator('.amount strong'))).replace(/[^0-9]/g,''))*100===past.totalKopecks,'Archive invoice amount');
    if (!index) await snap(page,'archive-'+width);
    await checkFile(page.locator('.download'));
    await page.locator('.back-link').click();
    await page.waitForLoadState('load');
  }
  await page.locator('.open-order').click();
  await page.waitForLoadState('load');
  verify(await text(page.locator('.payment'))==='Не оплачен', 'Return to original order');
}
async function run(browser) {
  const page=await browser.newPage({locale:'ru-RU',acceptDownloads:true});
  const errors=[];
  page.on('pageerror', e => errors.push(e.message));
  page.on('response', r=>{if(r.status()>=400) errors.push(r.status()+' '+r.url())});
  page.setDefaultTimeout(5000);
  const response=await page.goto(root.href);
  verify(response.ok(),'Root must open');
  await page.evaluate(()=>document.fonts.ready);
  verify((await text(page.locator('h1'))).includes(source.number),'Order number');
  verify(!response.headers()['content-disposition'],'HTML is a page');
  verify(await page.locator('a[download]').count()===1 && await page.locator('a[href*="table.php"]').count()===0, 'PDF only');
  verify((await page.locator('tbody tr').first().getAttribute('id'))==='item-10','Pending line first');
  verify((await text(page.locator('.amount'))).includes('9 из 10'), 'Invoice scope');
  verify(await page.locator('.download-note').isHidden(), 'Download hint on demand');
  verify(await page.locator('.steps time').count()===3, 'Three example dates');
  verify(await page.locator('.steps .step-marker').count()===0, 'No numbered or checked badges');
  verify(await page.locator('.steps li').count()===6, 'Six buyer-facing milestones');
  verify(await page.locator('.stage-menu a').count()===7, 'All demo states reachable');
  verify(!/Даты этапов приведены для примера|Учебный счёт оплачивать не нужно|Учебные реквизиты|Скачать таблицу/.test(await page.locator('body').textContent()), 'No obsolete instructions');
  verify(await text(page.locator('#status'))==='Отгрузка после оплаты','Shipment summary');
  verify((await text(page.locator('.list-note'))).includes('В счёт она не входит.'), 'The unpriced item is excluded');
  verify((await text(page.locator('.list-note'))).includes('1 позиция в подборе'), 'One pending line is explicit');
  verify((await text(page.locator('.steps [aria-current]'))).includes('Счёт на 9 из 10'), 'Invoice covers part of the order');
  verify((await text(page.locator('.amount strong')))==='131 786 ₽','Invoice amount');
  verify(await page.locator('tbody tr').count()===10, 'Ten rows');
  for(const item of source.items) {
    const line=page.locator('#item-'+item.id);
    verify((await text(line.locator('.client'))).includes(item.clientName),'Requested item '+item.id);
    verify((await text(line.locator('.qty')))===item.quantity+' '+item.unit, 'Qty '+item.id);
    if(item.status==='matched') {
      const offer=await text(line.locator('.offer'));
      verify(offer.includes(item.supplierName) && offer.includes(item.supplierSku),'Offer '+item.id);
      for(const field of ['price','sum']) {
        const amount=Number((await text(line.locator('.'+field))).replace(/[^\d]/g,''))*100;
        verify(amount===item[field==='price'?'unitPriceKopecks':'lineTotalKopecks'],field+' '+item.id);
      }
    } else {
      verify(await line.locator('.price,.sum').count()===0, 'No invented price');
      verify((await text(line)).includes('В счёт не входит'), 'Excluded from invoice');
    }
  }
  for(const width of widths) {
    await page.setViewportSize({width,height:width < 700 ? 844 : 900});
    await layout(page,'base '+width);
    await page.mouse.move(1,1);
    await page.evaluate(()=>{ document.activeElement?.blur(); window.scrollTo(0,0); });
    if([320,390,768,1280,1440].includes(width)) await snap(page,'buyer-'+width);
    if([390,1280].includes(width)) await snap(page,'full-'+width,true);
    await page.locator('.payer summary').click();
    await layout(page,'payer '+width);
    if(width===390) await snap(page,'payer-390');
    if([320,1280].includes(width)){
      const payer=await text(page.locator('.payer-detail'));
      for(const field of ['name','inn','kpp','address','email']) verify(payer.includes(source.payer[field]),field);
    }
    await page.keyboard.press('Escape');
    await page.locator('.stage-button').click();
    await layout(page, 'menu '+width);
    if(width===390) await snap(page,'stages-390');
    await page.keyboard.press('Escape');
  }
  for(const width of [390,1280]) {
    await page.setViewportSize({width,height:844});
    await page.locator('[data-filter="invoiced"]').click();
    verify(await page.locator('tbody tr:visible').count()===9, 'Filter invoice');
    const ids = await page.locator('tbody tr:visible').evaluateAll(rows=>rows.map(row=>row.id));
    verify(ids.join()===source.items.slice(0,9).map(it=>'item-'+it.id).join(), 'Invoice order');
    verify((await text(page.locator('[data-summary="filtered"] strong')))==='131 786 ₽','Filtered invoice total');
    await page.locator('[data-filter="pending"]').click();
    verify(await page.locator('tbody tr:visible').count()===1 && await page.locator('#item-10').isVisible(),'Jump to pending');
    verify(await page.locator('.list-total:visible').count()===0, 'Pending has no fictitious total');
    await layout(page,'pending '+width);
    await snap(page,'pending-'+width);
    await page.locator('[data-filter="all"]').click();
    verify(await page.locator('tbody tr:visible').count()===10,'Restore');
    for(const [idx,n,amount,first] of [[0,7,'65 844 ₽',1],[1,2,'65 942 ₽',8]]) {
      await page.locator('.shipment').nth(idx).click();
      verify(await page.locator('tbody tr:visible').count()===n, 'ETA row count');
      verify(await page.locator('#item-'+first).isVisible(), 'ETA product');
      verify((await text(page.locator('[data-summary="filtered"] strong')))===amount, 'Subtotal for shipping interval');
      verify((await text(page.locator('.amount strong')))==='131 786 ₽','PDF total is fixed');
      await layout(page, 'interval '+idx);
      if(idx===1) await snap(page,'eta-'+width);
      await page.locator('.eta-selection button').click();
      verify(await page.locator('tbody tr:visible').count()===10,'All goods after ETA reset');
      verify(await page.locator('.eta-selection').isHidden(),'Active filter cleared');
    }
    await download(page);
    await page.locator('.download-note').waitFor({state:'visible'});
    const hint = await text(page.locator('.download-note'));
    verify(hint.includes(source.items[9].clientName) && hint.includes('4 шт.') && hint.includes('не входит'), 'Excluded product in hint');
    await layout(page,'download notice '+width);
    await snap(page,'download-'+width);
    await page.locator('.show-pending').click();
    verify(await page.locator('tbody tr:visible').count()===1 && await page.locator('#item-10').isVisible(), 'Link from invoice');
    await page.locator('[data-filter="all"]').click();
    for(const stage of stages) {
      await page.locator('.stage-button').click();
      await page.locator('.stage-menu a').nth(stages.indexOf(stage)).click();
      await page.waitForLoadState('load');
      await page.evaluate(()=>document.fonts.ready);
      await layout(page,stage+' '+width);
      const n={received:0,matching:3}[stage] ?? 9;
      const reached=[1,2,3,4,5,5,6][stages.indexOf(stage)];
      verify(await page.locator('.steps [aria-current="step"]').count()===1,'One current stage for '+stage+' at '+page.url());
      verify(await page.locator('.steps .passed').count()===reached-1,'Prior milestones');
      verify(await page.locator('.steps time').count()===reached,'Dates only for reached stages');
      verify((await text(page.locator('.steps li').nth(1))).includes('Подбор'),'Stable name');
      verify(await page.locator('.steps .later time').count()===0, 'No promised dates');
      verify(await page.locator('.sum').count()===n, 'Sum fields '+stage);
      verify(await page.locator('.download').count()===(n===9?1:0),'PDF by stage');
      verify(await page.locator('.payment').count()===(n===9?1:0),'Payment by stage');
      if (n===3) verify((await text(page.locator('.amount strong')))==='50 184 ₽','Partial result');
      if (n===0) verify(!/₽/.test(await text(page.locator('main'))), 'No zero rubles');
      if (stages.indexOf(stage)>2) {
        const sent={packing:0,partial:7,shipped:9,delivered:9}[stage];
        verify(await text(page.locator('.payment'))==='Оплачен','Separate payment status');
        verify(await page.locator('.dispatch-date').count()===sent,'Sent rows '+stage);
        verify(await page.locator('tbody tr').count()===9 && !await page.locator('#item-10').count(),'Only paid products remain');
        verify((await text(page.locator('.transfer-link'))).includes('853933-1'),'Linked request for unpaid goods');
        if (stage==='partial') {
          await download(page,true);
          await page.locator('.shipment').first().click();
          verify(await page.locator('tbody tr:visible').count()===7,'First dispatch');
          verify((await text(page.locator('.eta-selection'))).includes('Отгружено'), 'Shipment time for first group');
          await page.locator('.eta-selection button').click();
        }
      }
      if (stage!=='issued') {
        await page.evaluate(()=>window.scrollTo(0,0));
        await snap(page,stage+'-'+width);
        if(n===3) {
          verify(await page.locator('tbody tr').first().getAttribute('id')==='item-4','Pending lines before offers');
          await page.locator('[data-filter="pending"]').click();
          verify(await page.locator('tbody tr:visible').count()===7,'Remaining seven lines');
          await page.locator('[data-filter="matched"]').click();
          verify(await page.locator('tbody tr:visible').count()===3,'First three offers');
        }
      }
      await listing(page,stage,width);
    }
    await page.locator('.latest').click();
    await page.waitForLoadState('load');
    await archiveCheck(page,width);
  }
  await page.setViewportSize({width:320,height:780});
  await page.locator('.back-link').click();
  await page.waitForURL(/page=requests/);
  await layout(page,'narrow list');
  await download(page);
  await page.locator('.show-pending').click();
  await page.waitForURL(/#item-10$/);
  verify(await page.locator('#item-10').isVisible(), 'Direct link from the PDF note in requests');
  await page.locator('[data-filter="pending"]').focus();
  await page.keyboard.press('Space');
  verify(await page.locator('tbody tr:visible').count()===1, 'Space activates pending filter');
  await page.locator('[data-filter="all"]').focus();
  await page.keyboard.press('Enter');
  verify(await page.locator('tbody tr:visible').count()===10, 'Enter restores the list');
  verify(!errors.length, 'Page errors: '+errors.join(', '));
  const nojs=await browser.newPage({javaScriptEnabled:false,acceptDownloads:true});
  await nojs.goto(root.href);
  await nojs.locator('.back-link').click();
  await nojs.locator('.open-order').click();
  verify(await nojs.locator('.steps time').count()===3, 'List and dates without JS');
  verify(await nojs.locator('tbody tr:visible').count()===10,'Server rendered');
  await download(nojs);
  await nojs.close();
  await page.route('**/invoice.php', route=>route.fulfill({status:503,body:'unavailable'}));
  await page.locator('.download').click();
  await page.locator('.download-error').waitFor({state:'visible'});
  verify((await text(page.locator('.download-error'))).includes('ещё раз'),'Retry explanation');
  verify(await page.locator('.download-note').isHidden(),'No success note on error');
  await page.unroute('**/invoice.php');
  await download(page);
  verify(await page.locator('.download-error').isHidden(),'Recovered');
  console.log('OK: '+checks+' browser checks, '+widths.length+' widths, '+browserType.name());
}
(async () => {
  const browser = await browserType.launch({headless:true});
  try {await run(browser)} finally {await browser.close()}
})().catch(error=>{console.error(error);process.exitCode=1});
