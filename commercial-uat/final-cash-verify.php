<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.host')!=='127.0.0.1'||config('database.connections.pgsql.database')!=='uat_pneu_browser')throw new RuntimeException('Isolated browser DB required');
$site=App\Models\Site::where('code','M01')->firstOrFail();
$counts=Illuminate\Support\Facades\DB::table('cash_continuity_counts')->where('site_id',$site->id)->orderBy('id')->get();
$adjustments=Illuminate\Support\Facades\DB::table('cash_continuity_adjustments')->where('site_id',$site->id)->get();
$cash=app(App\Services\Money\CashRegister::class);
if($counts->count()!==2||$adjustments->count()!==1||(int)$counts[0]->counted_cents!==19000||(int)$counts[1]->counted_cents!==14000||(int)$counts[1]->supersedes_id!==(int)$counts[0]->id||(int)$adjustments[0]->signed_cents!==-1000||(int)$adjustments[0]->count_id!==(int)$counts[1]->id||$cash->summary($site)['expected']!==14000||$cash->day($site)->isClosed())throw new RuntimeException('Cash invariants failed');
echo json_encode(['id'=>'PM-recount-browser-db','status'=>'PASS','counts'=>2,'adjustments'=>1,'expectedCents'=>14000,'hardClosed'=>false]).PHP_EOL;
