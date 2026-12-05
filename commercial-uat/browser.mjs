import assert from 'node:assert/strict';
import {readFileSync,appendFileSync} from 'node:fs';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url),{chromium}=require('playwright');
const users=JSON.parse(readFileSync(process.env.UAT_CREDENTIAL_FILE,'utf8'));
const dir=process.env.UAT_ARTIFACT_DIR;let browser;
const record=r=>{appendFileSync(`${dir}/browser.jsonl`,JSON.stringify({...r,at:new Date().toISOString()})+'\n');console.log(JSON.stringify(r));};
try{
 browser=await chromium.launch({headless:true});const page=await browser.newPage();const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',route=>new URL(route.request().url()).hostname==='127.0.0.1'?route.continue():route.abort());
 await page.goto('http://127.0.0.1:3311/admin/login');await page.locator('input[type=email]').fill(users.seller.email);await page.locator('input[type=password]').fill(users.seller.password);await page.locator('button[type=submit]').click();await page.waitForURL('**/admin/vente');await page.locator('main').waitFor();
 for(const [lang,width] of [['ar',390]]){
  await page.setViewportSize({width,height:900});await page.goto('http://127.0.0.1:3311/admin/vente');await page.goto('http://127.0.0.1:3311/locale/'+lang,{referer:'http://127.0.0.1:3311/admin/vente'});await page.goto('http://127.0.0.1:3311/admin/vente');
  await page.locator('input[wire\\:model\\.live\\.debounce\\.300ms="search"]').fill('2055516');
  const item=page.locator('button[wire\\:click="addProduct('+users.productId+')"]').first();await item.waitFor();await item.click();
  const amount=page.locator('input[wire\\:model\\.blur="payments.0.amount"]');await amount.waitFor();await page.waitForFunction(()=>Array.from(document.querySelectorAll('input')).some(x=>x.getAttribute('wire:model.blur')==='payments.0.amount'&&x.value==='500.00'));
  const confirm=page.locator('button[wire\\:click="confirm"]');await confirm.click();await page.locator('.pm-good').waitFor({timeout:30000});
  const pdf=page.locator('.pm-good a').first();const href=await pdf.getAttribute('href');const res=await page.request.get(new URL(href,page.url()).href);assert.equal(res.status(),200);assert.ok((res.headers()['content-type']||'').includes('application/pdf'));assert.equal((await res.body()).subarray(0,4).toString(),'%PDF');
  const layout=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir}));assert.ok(layout.scroll<=width+1,JSON.stringify(layout));assert.equal(layout.dir,lang==='ar'?'rtl':'ltr');
  await page.screenshot({path:dir+'/sale-'+lang+'.png',fullPage:true});record({id:'PM22-sale-'+lang,status:'PASS',evidence:{actualSearchCartPayment:true,pdf200:true,layout}});
 }
 assert.equal(errors.length,0);
}catch(e){record({id:'PM-22-browser',status:'FAIL',error:e.message});process.exitCode=1;}finally{await browser?.close();}
