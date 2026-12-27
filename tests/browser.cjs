// Optional browser regression tests. Run a local PHP server before this script.
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const { chromium, firefox, webkit } = require('playwright');
const source = require('../data/order.json');
const root = new URL(process.argv[2] || 'http://127.0.0.1:8763/');
const browserType = {chromium, firefox, webkit}[process.env.ENGINE || 'chromium'];
const widths = [320, 360, 375, 390, 412, 511, 620, 730, 731, 768, 940, 941, 980, 1024, 1101, 1280, 1440];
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
  const issues = await page.evaluate(() => {
    const bad = [];
    const width = document.documentElement.clientWidth;
    if (document.documentElement.scrollWidth > width+1) bad.push('page overflow');
    for (const el of document.querySelectorAll('h1,h2,.bar,.title-row,[open] summary,.stage-menu,.payer-detail,.filter,.amount,.button,.steps,.steps li,.shipment,.shipments,.list-total,.eta-selection,th,td')) {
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

async function download(page) {
  const next=page.waitForEvent('download',{timeout:8000});
  await page.locator('.download').click();
  const file=await next;
  verify(file.suggestedFilename() === source.invoice.number+'.pdf','PDF name');
  const bytes=await fs.readFile(await file.path());
  const original=await fs.readFile(path.join(__dirname,'..','data','invoice-demo.pdf'));
  verify(bytes.equals(original), 'Downloaded PDF must equal the original file');
  verify(await text(page.locator('.payment'))==='Не оплачен','Download must not change payment');
}

async function table(page, expected, stage='issued') {
  const next=page.waitForEvent('download',{timeout:8000});
  await page.locator('.table-download').click();
  const file=await next;
  verify(file.suggestedFilename().startsWith('order-'+source.number+'-'+stage+'-'),'CSV filename');
  const csv=await fs.readFile(await file.path(),'utf8');
  verify(csv.startsWith('\uFEFFЗаявка;'), 'UTF-8 BOM for spreadsheets');
  const lines=csv.trim().split('\r\n').slice(1);
  verify(lines.length===expected.length,'CSV respects selection');
  lines.forEach((line,i)=>{
    const item=source.items[expected[i]-1];
    const fields=line.split(';').map(value=>value.replace(/^"|"$/g,''));
    verify(fields[1]===String(item.id) && fields[2]===item.clientName,'CSV request '+item.id);
    const ready=stage==='issued' ? item.status==='matched' : stage==='matching' && item.id<=3;
    if (ready) {
      verify(fields[3]===item.supplierName && fields[4]===item.supplierSku, 'Supplier and SKU');
      verify(Math.round(Number(fields[8].replace(',','.'))*100)===item.lineTotalKopecks,'Line sum');
      verify(fields[11]===(stage==='issued'?source.invoice.number:''),'Invoice by stage');
    } else {
      verify([3,4,7,8,9,11].every(n=>fields[n]==='') && fields[10]==='В подборе','No fictitious data in CSV');
    }
  });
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
  verify(await text(page.locator('#status'))==='Отгрузка после оплаты','Shipment summary');
  verify((await text(page.locator('.list-note'))).includes('Подобрано 9 из 10 позиций'), 'Offer count');
  verify((await text(page.locator('.steps [aria-current]'))).includes('Счёт готов'), 'Invoice issued');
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
  await table(page,source.items.map(row=>row.id));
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
    verify((await text(page.locator('[data-summary="filtered"] strong')))==='131 786 ₽','Filtered invoice total');
    await page.locator('[data-filter="pending"]').click();
    verify(await page.locator('tbody tr:visible').count()===1 && await page.locator('#item-10').isVisible(),'Jump to pending');
    verify(await page.locator('.list-total:visible').count()===0, 'Pending has no fictitious total');
    await layout(page,'pending '+width);
    await snap(page,'pending-'+width);
    await table(page,[10]);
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
      await table(page,Array.from({length:n},(_,i)=>i+first));
      await page.locator('.eta-selection button').click();
      verify(await page.locator('tbody tr:visible').count()===10,'All goods after ETA reset');
      verify(await page.locator('.eta-selection').isHidden(),'Active filter cleared');
    }
    await download(page);
    for(const stage of ['received','matching','issued']) {
      await page.locator('.stage-button').click();
      await page.locator('.stage-menu a').nth(['received','matching','issued'].indexOf(stage)).click();
      await page.waitForLoadState('load');
      await page.evaluate(()=>document.fonts.ready);
      await layout(page,stage+' '+width);
      const n={received:0,matching:3,issued:9}[stage];
      verify(await page.locator('.steps [aria-current="step"]').count()===1,'One current stage');
      verify(await page.locator('.steps .passed').count()==={received:0,matching:1,issued:2}[stage],'Prior milestones');
      verify(await page.locator('.sum').count()===n, 'Sum fields '+stage);
      verify(await page.locator('.download').count()===(n===9?1:0),'PDF by stage');
      verify(await page.locator('.payment').count()===(n===9?1:0),'Payment by stage');
      if (n===3) verify((await text(page.locator('.amount strong')))==='50 184 ₽','Partial result');
      if (n===0) verify(!/₽/.test(await text(page.locator('main'))), 'No zero rubles');
      if (stage!=='issued') {
        await snap(page,stage+'-'+width);
        if (width===390) await table(page,source.items.map(it=>it.id),stage);
      }
    }
  }
  verify(!errors.length, 'Page errors: '+errors.join(', '));
  const nojs=await browser.newPage({javaScriptEnabled:false,acceptDownloads:true});
  await nojs.goto(root.href);
  verify(await nojs.locator('tbody tr:visible').count()===10,'Server rendered');
  await download(nojs);
  await nojs.close();
  await page.route('**/invoice.php', route=>route.fulfill({status:503,body:'unavailable'}));
  await page.locator('.download').click();
  await page.locator('.download-error').waitFor({state:'visible'});
  verify((await text(page.locator('.download-error'))).includes('ещё раз'),'Retry explanation');
  await page.unroute('**/invoice.php');
  await download(page);
  verify(await page.locator('.download-error').isHidden(),'Recovered');
  console.log('OK: '+checks+' browser checks, '+widths.length+' widths, '+browserType.name());
}
(async () => {
  const browser = await browserType.launch({headless:true});
  try {await run(browser)} finally {await browser.close()}
})().catch(error=>{console.error(error);process.exitCode=1});
