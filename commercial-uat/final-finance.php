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
$evidence=__DIR__.'/evidence/pneu-final-finance-20261204.jsonl';
function scenario($id,$fn){global $evidence;try{$result=['id'=>$id,'status'=>'PASS','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'evidence'=>$fn()];}catch(Throwable $e){$result=['id'=>$id,'status'=>'FAIL','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'error'=>$e->getMessage()];file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";throw $e;}file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";}

$site=Site::where('code','M01')->firstOrFail();$seller=User::where('email','seller@commercial-uat.test')->firstOrFail();$owner=User::where('email','owner@commercial-uat.test')->firstOrFail();
function race($sales,$seller){$start=microtime(true)+2;$processes=[];foreach($sales as $sale){$p=proc_open([PHP_BINARY,'-c',getenv('PHPRC'),__DIR__.'/confirm-child.php',(string)$sale->id,(string)$seller->id,(string)$start],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$processes[]=[$p,$pipes];}$results=[];foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);$exit=proc_close($p);check($exit===0,'Child process failed');$results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);}return $results;}
function draft($product,$customer,$site,$seller){return app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$customer->id,'lines'=>[['product_id'=>$product->id,'quantity'=>1]]],$seller);}

scenario('PN-06-exact-900-plus-200',function()use($site,$seller){$c=Customer::where('name','TEST Credit Race')->firstOrFail();check($c->outstandingCents()===90000,'Prerequisite debt');$p=Product::where('name','TEST Race Tyre')->firstOrFail();$p->update(['price_retail_cents'=>20000,'price_pro_cents'=>20000]);$before=app(StockService::class)->quantityAt($p,$site);$r=race([draft($p,$c,$site,$seller),draft($p,$c,$site,$seller)],$seller);check(collect($r)->where('exception','ApprovalRequiredException')->count()===2,'Both must require approval');check($c->fresh()->outstandingCents()===90000,'Debt changed');check(app(StockService::class)->quantityAt($p,$site)===$before,'Stock changed');return ['limitCents'=>100000,'initialDebtCents'=>90000,'concurrentAttemptCents'=>[20000,20000],'approvalRequired'=>2,'finalDebtCents'=>90000,'stockUnchanged'=>true];});
scenario('PN-13-specific-used-tyre-sale',function()use($site,$seller){$actions=app(App\Actions\UsedTyres\UsedTyreActions::class);$tyre=$actions->register(App\Models\UsedTyre::factory()->make(['dot_week'=>12,'dot_year'=>2025])->getAttributes(),$site,App\Enums\UsedTyreOrigin::Supplier,$seller);$checks=collect(App\Enums\UsedTyreCheck::cases())->mapWithKeys(fn($c)=>[$c->value=>true])->all();$actions->inspect($tyre,$checks,$seller,50,'TEST passed');$c=Customer::factory()->create(['name'=>'TEST Used Tyre Customer']);$draft=app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$c->id,'lines'=>[['used_tyre_id'=>$tyre->id]]],$seller);$sale=app(ConfirmSaleAction::class)->execute($draft,[['method'=>'cash','amount_cents'=>$draft->total_ttc_cents]],$seller);check($sale->lines()->firstOrFail()->used_tyre_id===$tyre->id,'Identity lost');check($tyre->fresh()->status===App\Enums\UsedTyreStatus::Sold,'Not sold');try{app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$c->id,'lines'=>[['used_tyre_id'=>$tyre->id]]],$seller);throw new RuntimeException('Sold tyre reusable');}catch(BusinessRuleException $e){}check($tyre->fresh()->dot_week===12&&$tyre->fresh()->dot_year===2025,'DOT changed');return ['specificIdentityPreserved'=>true,'dotWeek'=>12,'dotYear'=>2025,'sold'=>true,'secondSaleBlocked'=>true];});
