<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.host')!=='127.0.0.1'||config('database.connections.pgsql.database')!=='uat_pneu_browser')throw new RuntimeException('Isolated DB required');
$site=App\Models\Site::where('code','M01')->firstOrFail();$p=App\Models\Product::where('name','TEST Pneu Browser')->firstOrFail();
$sales=App\Models\Sale::where('kind','invoice')->where('status','confirmed')->get();
$stock=App\Models\StockLevel::where('site_id',$site->id)->where('product_id',$p->id)->firstOrFail();
if($sales->count()!==1||$sales->sum('total_ttc_cents')!==50000||$sales->sum('paid_cents')!==50000||(int)$stock->quantity!==9)throw new RuntimeException('Ledger mismatch');
echo json_encode(['id'=>'PM22-ledger','status'=>'PASS','sales'=>1,'totalCents'=>50000,'paidCents'=>50000,'stock'=>9]).PHP_EOL;
