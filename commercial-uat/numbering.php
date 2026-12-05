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
check(getenv('DB_DATABASE')==='uat_pneu_numbering' && getenv('DB_HOST')==='127.0.0.1','Isolated DB required');
$app=require __DIR__.'/../bootstrap/app.php';
$storage=getenv('UAT_STORAGE_DIR');check(str_contains($storage,'/runtime/uat-'),'Isolated storage required');
foreach(['app/private','app/public','app/documents','framework/cache/data','framework/sessions','framework/views','logs'] as $p)if(!is_dir($storage.'/'.$p))mkdir($storage.'/'.$p,0700,true);
$app->useStoragePath($storage);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'pgsql','mail.default'=>'array','queue.default'=>'sync','cache.default'=>'array','filesystems.default'=>'local','session.driver'=>'array']);
$evidence=__DIR__.'/evidence/pneu-numbering-20261204.jsonl';
function scenario($id,$fn){global $evidence;try{$result=['id'=>$id,'status'=>'PASS','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'evidence'=>$fn()];}catch(Throwable $e){$result=['id'=>$id,'status'=>'FAIL','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'error'=>$e->getMessage()];file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";throw $e;}file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";}

Artisan::call('migrate',['--force'=>true]);Artisan::call('db:seed',['--class'=>Database\Seeders\DatabaseSeeder::class,'--force'=>true]);$site=Site::where('code','M01')->firstOrFail();$owner=User::factory()->role(RoleName::Owner)->forSites($site)->create(['name'=>'TEST Numbering','email'=>'numbering@commercial-uat.test']);
scenario('PN-17-first-invoice-approval',function()use($site,$owner){$approval=app(InvoiceNumberingApproval::class);check($approval->problem()!==null,'Unapproved initial series accepted');$product=Product::factory()->service()->create(['name'=>'TEST Numbering Service','price_retail_cents'=>10000]);$c=Customer::factory()->create(['name'=>'TEST Numbering Customer']);$draft=app(SaveSaleDraftAction::class)->execute(['site_id'=>$site->id,'customer_id'=>$c->id,'lines'=>[['product_id'=>$product->id,'quantity'=>1]]],$owner);try{app(ConfirmSaleAction::class)->execute($draft,[['method'=>'cash','amount_cents'=>10000]],$owner);throw new RuntimeException('First unapproved invoice accepted');}catch(BusinessRuleException $e){}check(Payment::count()===0,'Payment before numbering approval');check($draft->fresh()->isDraft(),'Draft mutated');$next=$approval->nextInvoiceNumber();$approval->approve($owner,$next);$invoice=app(ConfirmSaleAction::class)->execute($draft,[['method'=>'cash','amount_cents'=>10000]],$owner);check($invoice->number===$next,'Approved number mismatch');return ['unapprovedBlocked'=>true,'noPrematurePayment'=>true,'approvedNumberIssued'=>true];});
