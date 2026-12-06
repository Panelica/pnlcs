<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\ApiCredential;
use App\Models\Product;
use App\Models\ProductGroup;
use Illuminate\Support\Str;

/*
 * addproduct takes "hidden", as WHMCS AddProduct does: a product made only to
 * bill what is already sold is kept out of the store from the start.
 */

function hiddenProductApiHeaders(): array
{
    $role = AdminRole::where('is_full_admin', true)->first() ?? AdminRole::factory()->fullAdmin()->create();
    $admin = Admin::factory()->create(['role_id' => $role->id]);
    $secret = Str::random(64);
    $cred = ApiCredential::create(['admin_id' => $admin->id, 'identifier' => Str::random(32), 'secret' => ApiCredential::hashSecret($secret), 'description' => 't', 'active' => true]);

    return ['X-API-Key' => $cred->identifier, 'X-API-Secret' => $secret, 'Accept' => 'application/json'];
}

test('addproduct can make a hidden product, kept out of the store', function () {
    $h = hiddenProductApiHeaders();
    $group = ProductGroup::factory()->create();

    $pid = $this->withHeaders($h)->post('/api/v1/addproduct', [
        'name' => 'Billing only', 'gid' => $group->id, 'type' => 'other', 'paytype' => 'recurring', 'hidden' => 1,
    ])->assertOk()->json('pid');
    $shown = $this->withHeaders($h)->post('/api/v1/addproduct', [
        'name' => 'On sale', 'gid' => $group->id, 'type' => 'other', 'paytype' => 'recurring',
    ])->assertOk()->json('pid');

    expect(Product::find($pid)->hidden)->toBeTrue()
        ->and(Product::find($shown)->hidden)->toBeFalse();
});

test('addproduct refuses a hidden value that is not a yes or no', function () {
    $this->withHeaders(hiddenProductApiHeaders())->post('/api/v1/addproduct', [
        'name' => 'Odd', 'gid' => ProductGroup::factory()->create()->id, 'type' => 'other', 'paytype' => 'recurring', 'hidden' => 'maybe',
    ])->assertStatus(422);

    expect(Product::where('name', 'Odd')->exists())->toBeFalse();
});
