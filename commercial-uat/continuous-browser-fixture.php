<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.host')!=='127.0.0.1'||config('database.connections.pgsql.database')!=='uat_pneu_browser')throw new RuntimeException('Isolated browser DB required');
if(($argv[1]??'')==='verify'){
    $site=App\Models\Site::where('code','M01')->firstOrFail();
    $sale=App\Models\Sale::query()->where('kind','invoice')->where('status','confirmed')->first();
    $p=App\Models\Product::query()->where('sku','UAT-PNEU-001')->firstOrFail();
    $cash=app(App\Services\Money\CashRegister::class);
    $count=Illuminate\Support\Facades\DB::table('cash_continuity_counts')->where('site_id',$site->id)->first();
    echo json_encode(['counted'=>$count?(int)$count->counted_cents:null,'difference'=>$count?(int)$count->difference_cents:null,'closed'=>$cash->day($site)->isClosed(),'summary'=>$cash->summary($site),'stock'=>app(App\Services\Stock\StockService::class)->quantityAt($p,$site),'invoice'=>$sale?['id'=>$sale->id,'number'=>$sale->number,'ttc'=>$sale->total_ttc_cents,'ht'=>$sale->total_ht_cents,'vat'=>$sale->total_vat_cents,'paid'=>$sale->paid_cents]:null,'invoiceCount'=>App\Models\Sale::query()->where('kind','invoice')->where('status','confirmed')->count()]);
    exit;
}
Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
Illuminate\Support\Facades\Artisan::call('db:seed',['--class'=>Database\Seeders\DatabaseSeeder::class,'--force'=>true]);
$empty=[];
foreach(['users','customers','sales','payments','stock_movements','expenses','cash_continuity_openings','cash_continuity_counts','cash_continuity_adjustments'] as $table){
    $empty[$table]=Illuminate\Support\Facades\DB::table($table)->count();
    if($empty[$table]!==0)throw new RuntimeException('Unexpected business seed in '.$table);
}
echo json_encode(['id'=>'PM-clean-reference-only','status'=>'PASS','scope'=>'fresh PostgreSQL 18 migrate + production-safe seeder before synthetic fixtures','evidence'=>$empty])."\n";
$site=App\Models\Site::where('code','M01')->firstOrFail();$users=[];$actors=[];
foreach([App\Enums\RoleName::Seller,App\Enums\RoleName::SiteManager,App\Enums\RoleName::Owner] as $role){
    $password=bin2hex(random_bytes(20)).'Aa9!';$email=$role->value.'@browser-uat.test';
    $actors[$role->value]=App\Models\User::factory()->role($role)->forSites($site)->create(['name'=>'TEST Browser '.$role->value,'email'=>$email,'password'=>Illuminate\Support\Facades\Hash::make($password),'default_site_id'=>$site->id,'locale'=>'fr']);
    $users[$role->value]=['email'=>$email,'password'=>$password];
}
$owner=$actors[App\Enums\RoleName::Owner->value];$manager=$actors[App\Enums\RoleName::SiteManager->value];
app(App\Services\InvoiceNumberingApproval::class)->approve(null);
$p=App\Models\Product::factory()->tyre()->create(['sku'=>'UAT-PNEU-001','price_retail_cents'=>50000]);
app(App\Actions\Stock\ReceiveStockAction::class)->execute($p,$site,10,30000,$owner,opening:true,reason:'TEST opening');
$cash=app(App\Services\Money\ContinuousCash::class);$cash->configure($site,'weekly',$owner);$cash->initialize($site,20000,'TEST opening balance',$manager);
$path=getenv('UAT_CREDENTIAL_FILE');if(!$path)throw new RuntimeException('Credential path required');
file_put_contents($path,json_encode(['seller'=>$users[App\Enums\RoleName::Seller->value],'manager'=>$users[App\Enums\RoleName::SiteManager->value],'productId'=>$p->id,'cashPath'=>parse_url(App\Filament\Pages\CashDesk::getUrl(),PHP_URL_PATH)]));chmod($path,0600);
echo "Synthetic browser fixture ready; credentials excluded from artifacts.\n";
