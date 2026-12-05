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
 for(const [lang,width] of [['fr',1440],['fr',390],['ar',390]]){
  await page.setViewportSize({width,height:900});await page.goto(`http://127.0.0.1:3311/locale/${lang}`);const response=await page.goto('http://127.0.0.1:3311/admin/vente');assert.equal(response?.status(),200);assert.equal(new URL(page.url()).pathname,'/admin/vente');await page.locator('main').waitFor();await page.screenshot({path:`${dir}/pneu-${lang}-${width}.png`,fullPage:true});const layout=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,lang:document.documentElement.lang,dir:document.documentElement.dir}));assert.ok(layout.scroll<=width+1,JSON.stringify(layout));assert.equal(layout.dir,lang==='ar'?'rtl':'ltr');record({id:`PM-22-browser-${lang}-${width}`,status:'PASS',scope:'UI smoke',evidence:layout});
 }
 const denied=await page.goto('http://127.0.0.1:3311/admin/users');assert.equal(denied.status(),403);record({id:'PM-01-browser-seller-admin',status:'PASS',scope:'UI HTTP',evidence:{status:403}});
 assert.equal(errors.length,0);
}catch(e){record({id:'PM-22-browser',status:'FAIL',error:e.message});process.exitCode=1;}finally{await browser?.close();}
