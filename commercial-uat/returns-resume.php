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
$evidence=__DIR__.'/evidence/pneu-returns-20261204.jsonl';
function scenario($id,$fn){global $evidence;try{$result=['id'=>$id,'status'=>'PASS','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'evidence'=>$fn()];}catch(Throwable $e){$result=['id'=>$id,'status'=>'FAIL','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'error'=>$e->getMessage()];file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";throw $e;}file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";}

$site=Site::where('code','M02')->firstOrFail();$owner=User::where('email','owner@commercial-uat.test')->firstOrFail();$product=Product::where('name','TEST Returns Tyre')->firstOrFail();$sale=Sale::where('site_id',$site->id)->where('kind','invoice')->firstOrFail();$register=app(App\Services\Money\CashRegister::class);
scenario('PN-16-closed-cash',function()use($register,$site,$owner){$count=App\Models\Expense::count();try{$register->addExpense($site,['amount_cents'=>1000,'category'=>'other','description'=>'TEST blocked expense','paid_in_cash'=>true],$owner);throw new RuntimeException('Closed cash accepted');}catch(BusinessRuleException $e){}check(App\Models\Expense::count()===$count,'Expense created');return ['expenseRejected'=>true,'expenseRowsUnchanged'=>true];});
scenario('PN-18-invoice-pdf',function()use($sale){$pdf=app(App\Services\Sales\SaleDocuments::class)->pdf($sale->fresh());check(str_starts_with($pdf,'%PDF'),'Invalid PDF');return ['validPdfHeader'=>true,'bytes'=>strlen($pdf),'visualReview'=>'NOT RUN'];});
$dep=Site::where('code','DEP')->firstOrFail();app(StockService::class)->receive($product,$dep,10,30000,StockMovementType::PurchaseReceipt,$owner);
scenario('PN-10-credit-return-after-partial-payment',function()use($dep,$owner,$product){$c=Customer::factory()->create(['name'=>'TEST Credit Return','credit_limit_cents'=>150000]);$draft=app(SaveSaleDraftAction::class)->execute(['site_id'=>$dep->id,'customer_id'=>$c->id,'lines'=>[['product_id'=>$product->id,'quantity'=>2]]],$owner);$invoice=app(ConfirmSaleAction::class)->execute($draft,[],$owner);app(CustomerAccountActions::class)->receive($c,$dep,['method'=>'cash','amount_cents'=>30000],$owner);$before=Payment::count();$line=$invoice->lines()->firstOrFail();app(App\Actions\Sales\CreateCreditNoteAction::class)->request($invoice,[$line->id=>['quantity'=>1,'restock'=>true]],App\Enums\RefundMethod::Account,'TEST credit return',$owner);check($c->fresh()->outstandingCents()===20000,'Debt must equal 1000-300-500');check(Payment::count()===$before,'Account return cash movement');return ['initialDebtCents'=>100000,'receiptCents'=>30000,'creditReturnCents'=>50000,'remainingDebtCents'=>20000,'newCashPayments'=>0];});
