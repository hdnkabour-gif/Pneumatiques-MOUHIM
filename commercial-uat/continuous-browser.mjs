import assert from 'node:assert/strict';
import {readFileSync,appendFileSync,writeFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url),{chromium}=require('playwright');
const users=JSON.parse(readFileSync(process.env.UAT_CREDENTIAL_FILE,'utf8'));
const dir=process.env.UAT_ARTIFACT_DIR;let browser;
const origin='http://127.0.0.1:3311';
const record=r=>{appendFileSync(dir+'/browser.jsonl',JSON.stringify({...r,at:new Date().toISOString()})+'\n');console.log(JSON.stringify(r));};
const db=()=>JSON.parse(execFileSync('php',['commercial-uat/continuous-browser-fixture.php','verify'],{encoding:'utf8'}));
try{
  browser=await chromium.launch({headless:true});
  const login=async(user,width)=>{
    const page=await browser.newPage({viewport:{width,height:900}});
    await page.route('**/*',route=>new URL(route.request().url()).hostname==='127.0.0.1'?route.continue():route.abort());
    await page.goto(origin+'/admin/login');await page.locator('input[type=email]').fill(user.email);await page.locator('input[type=password]').fill(user.password);await page.locator('button[type=submit]').click();
    await page.locator('input[type=password]').waitFor({state:'detached'});await page.locator('main').waitFor();return page;
  };
  const manager=await login(users.manager,1440);
  const response=await manager.goto(origin+users.cashPath);assert.equal(response.status(),200);
  await manager.getByText('Caisse continue',{exact:true}).waitFor();
  await manager.getByRole('button',{name:'Enregistrer le comptage physique',exact:true}).click();
  const modal=manager.locator('[data-fi-modal-id]').filter({hasText:'Montant compté'}).filter({has:manager.locator('input')});
  const amount=modal.locator('input:not([type=hidden]):visible').first();
  try {
    await amount.waitFor({state:'visible',timeout:10000});
  } catch(e) {
    await manager.screenshot({path:dir+'/count-dialog-diagnostic.png',fullPage:true});
    console.log('COUNT_DIALOG_DIAGNOSTIC', JSON.stringify(await manager.locator('[data-fi-modal-id]').evaluateAll(es=>es.map(e=>({open:e.className,display:getComputedStyle(e).display,visibility:getComputedStyle(e).visibility,text:e.innerText.slice(0,300),inputs:[...e.querySelectorAll('input')].map(x=>({type:x.type,visible:!!x.getClientRects().length}))})))));
    throw e;
  }
  await amount.fill('200');
  await modal.locator('button[type=submit]:visible').click();
  await amount.waitFor({state:'hidden'});
  await manager.getByText(/Dernier comptage/).waitFor();
  let state=db();assert.equal(state.counted,20000);assert.equal(state.difference,0);assert.equal(state.closed,false);
  await manager.screenshot({path:dir+'/cash-count-fr.png',fullPage:true});
  record({id:'PM15-continuous-manager-count-browser',status:'PASS',scope:'real Chromium Filament form + PostgreSQL',evidence:{counted:state.counted,difference:state.difference,closed:state.closed}});
  await manager.close();
  const seller=await login(users.seller,390);
  await seller.goto(origin+'/locale/ar');await seller.goto(origin+'/admin/vente');
  await seller.locator('xpath=//input[@*[name()="wire:model.live.debounce.300ms"]="search"]').fill('2055516');
  await seller.locator('xpath=//button[@*[name()="wire:click"]="addProduct('+users.productId+')"]').click();
  await seller.locator('xpath=//button[@*[name()="wire:click"]="setQuantity(0, 2)"]').first().click();
  await seller.locator('.pm-qty span').filter({hasText:/^2$/}).waitFor();
  await seller.locator('xpath=//button[@*[name()="wire:click"]="confirm"]').click();
  await seller.locator('.pm-good').waitFor();
  state=db();assert.equal(state.invoiceCount,1);assert.equal(state.invoice.ttc,100000);assert.equal(state.invoice.paid,100000);assert.equal(state.invoice.ht+state.invoice.vat,100000);assert.equal(state.stock,8);assert.equal(state.summary.expected,120000);assert.equal(state.closed,false);
  const pdfUrl=await seller.locator('.pm-good a[target="_blank"]').first().getAttribute('href');
  const pdf=await seller.request.get(pdfUrl);assert.equal(pdf.status(),200);assert.match(pdf.headers()['content-type'],/application\/pdf/);const bytes=await pdf.body();assert.equal(bytes.subarray(0,4).toString(),'%PDF');writeFileSync(dir+'/synthetic-invoice.pdf',bytes);
  const layout=await seller.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir}));assert.equal(layout.dir,'rtl');assert.ok(layout.scroll<=layout.width+1,JSON.stringify(layout));
  await seller.screenshot({path:dir+'/sale-completed-ar.png',fullPage:true});
  record({id:'PM22-sale-after-count-browser',status:'PASS',scope:'real Chromium sale/search/cart/invoice and PostgreSQL',evidence:{invoiceCount:1,ttc:state.invoice.ttc,ht:state.invoice.ht,vat:state.invoice.vat,paid:state.invoice.paid,stock:state.stock,expectedCash:state.summary.expected,cashClosed:false,pdfBytes:bytes.length,layout,visualPdf:'PENDING'}});
}catch(e){record({id:'PM-continuous-browser',status:'FAIL',error:String(e.message).slice(0,1000)});process.exitCode=1;}finally{await browser?.close();}
