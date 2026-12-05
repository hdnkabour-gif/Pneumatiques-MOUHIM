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
$evidence=__DIR__.'/evidence/pneu-receipt-race-20261204.jsonl';
function scenario($id,$fn){global $evidence;try{$result=['id'=>$id,'status'=>'PASS','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'evidence'=>$fn()];}catch(Throwable $e){$result=['id'=>$id,'status'=>'FAIL','scope'=>'Laravel actions + PostgreSQL','at'=>gmdate('c'),'error'=>$e->getMessage()];file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";throw $e;}file_put_contents($evidence,json_encode($result)."\n",FILE_APPEND|LOCK_EX);echo json_encode($result)."\n";}

$site=Site::where('code','M01')->firstOrFail();$owner=User::where('email','owner@commercial-uat.test')->firstOrFail();$seller=User::where('email','seller@commercial-uat.test')->firstOrFail();
scenario('PN-07-concurrent-receipt-replay',function()use($site,$owner,$seller){$c=Customer::factory()->create(['name'=>'TEST Concurrent Receipt']);app(CustomerAccountActions::class)->addOpeningBalance($c,50000,date('Y-m-d'),'TEST debt',$owner);$start=microtime(true)+2;$processes=[];for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,'-c',getenv('PHPRC'),__DIR__.'/receipt-child.php',(string)$c->id,(string)$site->id,(string)$seller->id,(string)$start],[1=>['pipe','w'],2=>['pipe','w']],$pipes);$processes[]=[$p,$pipes];}$ids=[];foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);check(proc_close($p)===0,'Receipt child failed');$ids[]=json_decode($out,true,512,JSON_THROW_ON_ERROR)['paymentId'];}check($ids[0]===$ids[1],'Two receipt IDs');check(Payment::where('customer_id',$c->id)->count()===1,'Two payments');check($c->fresh()->outstandingCents()===30000,'Debt');return ['concurrentRequests'=>2,'sameReceipt'=>true,'paymentRows'=>1,'debtBeforeCents'=>50000,'debtAfterCents'=>30000];});
