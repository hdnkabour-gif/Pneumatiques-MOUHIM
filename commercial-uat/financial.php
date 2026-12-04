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
$evidence=__DIR__.'/evidence/pneu-financial-20261204.jsonl';
function scenario($id,$fn){global $evidence;try{$result=['id'=>$id,'status'=>'PASS','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'evidence'=>$fn()];}catch(Throwable $e){$result=['id'=>$id,'status'=>'FAIL','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'error'=>$e->getMessage()];file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";throw $e;}file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";}
Artisan::call('migrate',['--force'=>true]);
Artisan::call('db:seed',['--class'=>Database\Seeders\DatabaseSeeder::class,'--force'=>true]);
app(InvoiceNumberingApproval::class)->approve(null);
$site=Site::where('code','M01')->firstOrFail();
$owner=User::factory()->role(RoleName::Owner)->forSites($site)->create(['name'=>'TEST UAT Owner','email'=>'owner@commercial-uat.test','password'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$seller=User::factory()->role(RoleName::Seller)->forSites($site)->create(['name'=>'TEST UAT Seller','email'=>'seller@commercial-uat.test','password'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT)]);
$other=Site::where('code','M02')->firstOrFail();
scenario('PN-01-permissions',function()use($seller,$owner,$site,$other){check(!$seller->can(Permission::ApprovalsDecide->value),'Seller has approval');check($owner->can(Permission::ApprovalsDecide->value),'Owner approval missing');check(!$seller->canAccessSite($other),'Cross-site access');$c=Customer::factory()->create(['name'=>'TEST Unauthorized']);$before=$c->outstandingCents();try{app(CustomerAccountActions::class)->addOpeningBalance($c,10000,date('Y-m-d'),'TEST',$seller);throw new RuntimeException('Unauthorized action succeeded');}catch(BusinessRuleException $e){}check($c->fresh()->outstandingCents()===$before,'Unauthorized balance changed');return ['sellerApproval'=>false,'crossSite'=>false,'unauthorizedOpeningBalance'=>'rejected','balanceUnchanged'=>true,'UI'=>'NOT RUN'];});
$product=Product::factory()->tyre()->create(['name'=>'TEST UAT Tyre','price_retail_cents'=>50000,'price_pro_cents'=>50000]);
scenario('PN-02-opening-stock',function()use($product,$site,$owner){app(StockService::class)->receive($product,$site,10,30000,StockMovementType::PurchaseReceipt,$owner);check(StockLevel::where('product_id',$product->id)->where('site_id',$site->id)->firstOrFail()->quantity===10,'Stock not ten');return ['quantity'=>10];});
$cashCustomer=Customer::factory()->create(['name'=>'TEST Cash Customer']);
scenario('PN-03-cash-sale',function()use($product,$site,$seller,$cashCustomer){$draft=app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$cashCustomer->id,'lines'=>[['product_id'=>$product->id,'quantity'=>2]]],$seller);$sale=app(ConfirmSaleAction::class)->execute($draft,[['method'=>'cash','amount_cents'=>100000]],$seller);check($sale->total_ttc_cents===100000,'Total');check($sale->credit_cents===0,'Credit');check(StockLevel::where('product_id',$product->id)->where('site_id',$site->id)->firstOrFail()->quantity===8,'Stock');return ['totalCents'=>100000,'creditCents'=>0,'stock'=>8];});
$creditCustomer=Customer::factory()->create(['name'=>'TEST Credit Customer','credit_limit_cents'=>150000]);
scenario('PN-04-credit-sale',function()use($product,$site,$seller,$creditCustomer){$count=Payment::count();$draft=app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$creditCustomer->id,'lines'=>[['product_id'=>$product->id,'quantity'=>2]]],$seller);app(ConfirmSaleAction::class)->execute($draft,[],$seller);check($creditCustomer->fresh()->outstandingCents()===100000,'Debt');check(Payment::count()===$count,'Credit sale cash movement');return ['debtCents'=>100000,'newPayments'=>0];});
scenario('PN-05-partial-receipts',function()use($creditCustomer,$site,$seller){app(CustomerAccountActions::class)->receive($creditCustomer,$site,['method'=>'cash','amount_cents'=>30000],$seller);check($creditCustomer->fresh()->outstandingCents()===70000,'First debt');app(CustomerAccountActions::class)->receive($creditCustomer,$site,['method'=>'cash','amount_cents'=>70000],$seller);check($creditCustomer->fresh()->outstandingCents()===0,'Final debt');return ['paymentsCents'=>[30000,70000],'debtAfterFirst'=>70000,'debtAfterSecond'=>0];});
scenario('PN-07-receipt-replay',function()use($product,$site,$seller){$c=Customer::factory()->create(['name'=>'TEST Idempotency','credit_limit_cents'=>100000]);$draft=app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$c->id,'lines'=>[['product_id'=>$product->id,'quantity'=>1]]],$seller);app(ConfirmSaleAction::class)->execute($draft,[],$seller);$input=['method'=>'cash','amount_cents'=>20000,'idempotency_key'=>'UAT-RECEIPT-20261204'];$a=app(CustomerAccountActions::class)->receive($c,$site,$input,$seller);$b=app(CustomerAccountActions::class)->receive($c,$site,$input,$seller);check($a->id===$b->id,'Duplicate receipt');check(Payment::where('customer_id',$c->id)->count()===1,'Payment count');check($c->fresh()->outstandingCents()===30000,'Debt');return ['sameReceipt'=>true,'paymentCount'=>1,'debtCents'=>30000,'concurrentReplay'=>'NOT RUN'];});
