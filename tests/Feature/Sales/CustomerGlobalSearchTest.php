<?php

use App\Enums\CustomerType;
use App\Enums\RoleName;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use Filament\Facades\Filament;

/*
| UI check of the integrated release image (NEXUS #25, 01/12/2026): the top-bar search (§5 "barre de
| recherche unique") answered HTTP 500 (SQLSTATE HY093) for every term reaching the customers. Filament
| applies its own name constraint, with its bindings, before modifyGlobalSearchQuery(); the resource
| cleared the conditions but not their bindings. The customer rules now replace Filament's constraint
| (same rules as the sale screen). Synthetic data only.
*/

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(userWithRole(RoleName::Seller, 'M01'));

    $garage = Customer::query()->create(['type' => CustomerType::Company, 'name' => 'TEST Garage Synthétique',
        'phone' => '0600000123', 'ice' => '000000000000099', 'is_active' => true]);
    $garage->vehicles()->create(['plate' => '12345-A-6']);
    Customer::query()->create(['type' => CustomerType::Individual, 'name' => 'TEST Autre Client', 'phone' => '0611111111', 'is_active' => true]);
});

function topBarCustomerTitles(string $search): array
{
    return CustomerResource::getGlobalSearchResults($search)->map(fn ($result) => (string) $result->title)->values()->all();
}

it('finds a customer from the top-bar search by name, phone in any format, ICE and plate', function (string $search) {
    expect(topBarCustomerTitles($search))->toBe(['TEST Garage Synthétique']);
})->with([
    'name, one word' => 'garage',
    'name, two words' => 'Garage Synth',
    'phone with spaces' => '06 00 00 01 23',
    'phone in international format' => '+212600000123',
    'ICE' => '000000000000099',
    'plate written differently' => '12345 A 6',
]);

it('returns nothing, without an error, for a term that matches no customer', function () {
    expect(topBarCustomerTitles('zzz-aucun-client'))->toBe([]);
});
