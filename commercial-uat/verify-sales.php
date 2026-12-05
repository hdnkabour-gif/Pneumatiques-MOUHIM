<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.host')!=='127.0.0.1'||config('database.connections.pgsql.database')!=='uat_pneu_browser')throw new RuntimeException('Isolated DB required');
$site=App\Models\Site::where('code','M01')->firstOrFail();$p=App\Models\Product::where('name','TEST Pneu Browser')->firstOrFail();
$sales=App\Models\Sale::where('kind','invoice')->where('status','confirmed')->get();
$stock=App\Models\StockLevel::where('site_id',$site->id)->where('product_id',$p->id)->firstOrFail();
if($sales->count()!==2||$sales->sum('total_ttc_cents')!==100000||$sales->sum('paid_cents')!==100000||(int)$stock->quantity!==8)throw new RuntimeException('Ledger mismatch');
echo json_encode(['id'=>'PM22-ledger','status'=>'PASS','sales'=>2,'totalCents'=>100000,'paidCents'=>100000,'stock'=>8]).PHP_EOL;
