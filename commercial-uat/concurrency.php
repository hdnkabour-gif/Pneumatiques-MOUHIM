<?php
require __DIR__.'/../vendor/autoload.php';
use App\Models\{User,Site,Customer,Product,StockLevel,Payment,Sale};
use App\Enums\{RoleName,StockMovementType,Permission};
use App\Actions\Sales\{SaveSaleDraftAction,ConfirmSaleAction};
use App\Actions\Money\CustomerAccountActions;
use App\Services\Stock\StockService;
use App\Services\InvoiceNumberingApproval;
use Illuminate\Support\Facades\Artisan;
use App\Exceptions\BusinessRuleException;
function check($condition,$message){if(!$condition)throw new RuntimeException($message);}
check(getenv('DB_DATABASE')==='uat_pneu_commercial' && getenv('DB_HOST')==='127.0.0.1','Isolated DB required');
$app=require __DIR__.'/../bootstrap/app.php';
$storage=getenv('UAT_STORAGE_DIR');check(str_contains($storage,'/runtime/uat-'),'Isolated storage required');
foreach(['app/private','app/public','app/documents','framework/cache/data','framework/sessions','framework/views','logs'] as $p)if(!is_dir($storage.'/'.$p))mkdir($storage.'/'.$p,0700,true);
$app->useStoragePath($storage);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'pgsql','mail.default'=>'array','queue.default'=>'sync','cache.default'=>'array','filesystems.default'=>'local','session.driver'=>'array']);
$evidence=__DIR__.'/evidence/pneu-concurrency-20261204.jsonl';
function scenario($id,$fn){global $evidence;try{$result=['id'=>$id,'status'=>'PASS','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'evidence'=>$fn()];}catch(Throwable $e){$result=['id'=>$id,'status'=>'FAIL','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'error'=>$e->getMessage()];file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";throw $e;}file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";}

$site=Site::where('code','M01')->firstOrFail();$seller=User::where('email','seller@commercial-uat.test')->firstOrFail();$owner=User::where('email','owner@commercial-uat.test')->firstOrFail();
function race($sales,$seller){$start=microtime(true)+2;$processes=[];foreach($sales as $sale){$p=proc_open([PHP_BINARY,'-c',getenv('PHPRC'),__DIR__.'/confirm-child.php',(string)$sale->id,(string)$seller->id,(string)$start],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$processes[]=[$p,$pipes];}$results=[];foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);$exit=proc_close($p);check($exit===0,'Child process failed');$results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);}return $results;}
function draft($product,$customer,$site,$seller){return app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$customer->id,'lines'=>[['product_id'=>$product->id,'quantity'=>1]]],$seller);}
scenario('PN-06-credit-ceiling-concurrent',function()use($site,$seller,$owner){$c=Customer::factory()->company(100000)->create(['name'=>'TEST Credit Race']);app(CustomerAccountActions::class)->addOpeningBalance($c,60000,date('Y-m-d'),'TEST opening debt',$owner);$p=Product::factory()->tyre()->create(['name'=>'TEST Race Tyre','price_retail_cents'=>30000,'price_pro_cents'=>30000]);app(StockService::class)->receive($p,$site,10,10000,StockMovementType::PurchaseReceipt,$owner);$r=race([draft($p,$c,$site,$seller),draft($p,$c,$site,$seller)],$seller);check(collect($r)->where('status','CONFIRMED')->count()===1,'Credit race did not admit exactly one');check(collect($r)->where('exception','ApprovalRequiredException')->count()===1,'Expected approval refusal');check($c->fresh()->outstandingCents()===90000,'Credit debt');return ['limitCents'=>100000,'initialDebtCents'=>60000,'concurrentSalesCents'=>[30000,30000],'confirmed'=>1,'approvalRequired'=>1,'finalDebtCents'=>90000];});
scenario('PN-08-last-unit-concurrent',function()use($site,$seller,$owner){$p=Product::factory()->tyre()->create(['name'=>'TEST Last Unit','price_retail_cents'=>50000,'price_pro_cents'=>50000]);app(StockService::class)->receive($p,$site,1,30000,StockMovementType::PurchaseReceipt,$owner);$a=Customer::factory()->company(100000)->create(['name'=>'TEST Last Unit A']);$b=Customer::factory()->company(100000)->create(['name'=>'TEST Last Unit B']);$r=race([draft($p,$a,$site,$seller),draft($p,$b,$site,$seller)],$seller);check(collect($r)->where('status','CONFIRMED')->count()===1,'Last unit sold twice');check(collect($r)->where('exception','InsufficientStockException')->count()===1,'Expected stock refusal');check(app(StockService::class)->quantityAt($p,$site)===0,'Stock not zero');return ['initialStock'=>1,'concurrentSales'=>2,'confirmed'=>1,'stockRefused'=>1,'finalStock'=>0];});
scenario('PN-12-transfer',function()use($owner){$a=Site::where('code','DEP')->firstOrFail();$b=Site::where('code','M01')->firstOrFail();$p=Product::factory()->tyre()->create(['name'=>'TEST Transfer']);app(StockService::class)->receive($p,$a,10,30000,StockMovementType::PurchaseReceipt,$owner);$t=app(App\Actions\Transfers\SendTransferAction::class)->execute($a,$b,[$p->id=>3],$owner);app(App\Actions\Transfers\ReceiveTransferAction::class)->execute($t,$owner);check(app(StockService::class)->quantityAt($p,$a)===7,'Source quantity');check(app(StockService::class)->quantityAt($p,$b)===3,'Destination quantity');return ['sourceBefore'=>10,'destinationBefore'=>0,'transferred'=>3,'sourceAfter'=>7,'destinationAfter'=>3];});
