<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.host')!=='127.0.0.1'||config('database.connections.pgsql.database')!=='uat_pneu_browser')throw new RuntimeException('Isolated browser DB required');
Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
Illuminate\Support\Facades\Artisan::call('db:seed',['--class'=>Database\Seeders\DatabaseSeeder::class,'--force'=>true]);
$site=App\Models\Site::where('code','M01')->firstOrFail();$users=[];
foreach([App\Enums\RoleName::Seller,App\Enums\RoleName::Owner] as $role){$password=bin2hex(random_bytes(20)).'Aa9!';$email=$role->value.'@browser-uat.test';App\Models\User::factory()->role($role)->forSites($site)->create(['name'=>'TEST Browser '.$role->value,'email'=>$email,'password'=>Illuminate\Support\Facades\Hash::make($password)]);$users[$role->value]=['email'=>$email,'password'=>$password];}
$seller=App\Models\User::where('email','seller@browser-uat.test')->firstOrFail();$seller->update(['default_site_id'=>$site->id]);
app(App\Services\InvoiceNumberingApproval::class)->approve(null);
$product=App\Models\Product::factory()->tyre()->create(['name'=>'TEST Pneu Browser','price_retail_cents'=>50000]);
app(App\Services\Stock\StockService::class)->receive($product,$site,10,30000);
$users['productId']=$product->id;
$path=getenv('UAT_CREDENTIAL_FILE');if(!$path)throw new RuntimeException('Credential path required');file_put_contents($path,json_encode($users));chmod($path,0600);
echo "Synthetic browser users created; credentials excluded from artifacts.\n";
