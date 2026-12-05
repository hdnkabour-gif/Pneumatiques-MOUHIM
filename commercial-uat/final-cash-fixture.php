<?php
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.host')!=='127.0.0.1'||config('database.connections.pgsql.database')!=='uat_pneu_browser')throw new RuntimeException('Isolated browser DB required');
Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
Illuminate\Support\Facades\Artisan::call('db:seed',['--class'=>Database\Seeders\DatabaseSeeder::class,'--force'=>true]);
$site=App\Models\Site::where('code','M01')->firstOrFail();$users=[];
foreach([App\Enums\RoleName::Seller,App\Enums\RoleName::Owner,App\Enums\RoleName::SiteManager] as $role){$password=bin2hex(random_bytes(20)).'Aa9!';$email=$role->value.'@browser-uat.test';App\Models\User::factory()->role($role)->forSites($site)->create(['name'=>'TEST Browser '.$role->value,'email'=>$email,'password'=>Illuminate\Support\Facades\Hash::make($password)]);$users[$role->value]=['email'=>$email,'password'=>$password];}
$owner=App\Models\User::where('email',App\Enums\RoleName::Owner->value.'@browser-uat.test')->firstOrFail();
$manager=App\Models\User::where('email',App\Enums\RoleName::SiteManager->value.'@browser-uat.test')->firstOrFail();
$seller=App\Models\User::where('email',App\Enums\RoleName::Seller->value.'@browser-uat.test')->firstOrFail();
$manager->update(['default_site_id'=>$site->id]);
$continuous=app(App\Services\Money\ContinuousCash::class);
$continuous->configure($site,'manual',$owner);
$continuous->initialize($site,20000,'TEST opening',$manager);
$continuous->count($site,19000,'TEST first shortage',$manager);
app(App\Services\Money\CashRegister::class)->addExpense($site,['category'=>'other','amount_cents'=>5000,'description'=>'TEST after count'],$seller);
$users['manager']=$users[App\Enums\RoleName::SiteManager->value];
$path=getenv('UAT_CREDENTIAL_FILE');if(!$path)throw new RuntimeException('Credential path required');file_put_contents($path,json_encode($users));chmod($path,0600);
echo "Synthetic browser users created; credentials excluded from artifacts.\n";
