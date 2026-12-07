<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\ApiCredential;
use App\Models\Client;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use Illuminate\Support\Str;

/*
 * Client custom fields through the API: written by updateclient (as WHMCS
 * sends them, or as JSON, by id or by name) and read back by
 * getclientsdetails. A field that does not exist, or a value its type
 * refuses, stops the whole update.
 */

function cfApiHeaders(): array
{
    $role = AdminRole::where('is_full_admin', true)->first() ?? AdminRole::factory()->fullAdmin()->create();
    $admin = Admin::factory()->create(['role_id' => $role->id]);
    $secret = Str::random(64);
    $cred = ApiCredential::create(['admin_id' => $admin->id, 'identifier' => Str::random(32), 'secret' => ApiCredential::hashSecret($secret), 'description' => 't', 'active' => true]);

    return ['X-API-Key' => $cred->identifier, 'X-API-Secret' => $secret, 'Accept' => 'application/json'];
}

function cfField(string $name, string $type = 'text', string $options = ''): CustomField
{
    return CustomField::create(['type' => 'client', 'rel_id' => 0, 'field_name' => $name, 'field_type' => $type, 'field_options' => $options]);
}

test('fields are written as WHMCS sends them and by name, and read back', function () {
    $poRef = cfField('Purchase order reference');
    $department = cfField('Department');
    $client = Client::factory()->create();
    CustomFieldValue::create(['field_id' => $poRef->id, 'rel_id' => $client->id, 'value' => 'PO-0001']);
    $h = cfApiHeaders();

    $this->withHeaders($h)->post('/api/v1/updateclient', [
        'clientid' => $client->id, 'customfields' => base64_encode(serialize([$poRef->id => 'PO-0002'])),
    ])->assertOk();
    $this->withHeaders($h)->post('/api/v1/updateclient', [
        'clientid' => $client->id, 'customfields' => json_encode(['Department' => 'Accounts']),
    ])->assertOk();

    expect($poRef->valueFor($client->id))->toBe('PO-0002')
        ->and($department->valueFor($client->id))->toBe('Accounts');

    $this->withHeaders($h)->get('/api/v1/getclientsdetails?clientid='.$client->id)->assertOk()
        ->assertJsonFragment(['id' => $department->id, 'name' => 'Department', 'value' => 'Accounts']);

    $this->withHeaders($h)->post('/api/v1/updateclient', ['clientid' => $client->id, 'customfields' => ['Department' => '']])->assertOk();
    expect($department->valueFor($client->id))->toBeNull();
});

test('an unknown field or a refused value changes nothing at all', function () {
    $choice = cfField('Customer type', 'select', "Business\nPrivate");
    $client = Client::factory()->create(['company_name' => 'Example Ltd']);
    $h = cfApiHeaders();

    $this->withHeaders($h)->post('/api/v1/updateclient', [
        'clientid' => $client->id, 'companyname' => 'Other Ltd', 'customfields' => json_encode(['No such field' => 'x']),
    ])->assertStatus(422);
    $this->withHeaders($h)->post('/api/v1/updateclient', [
        'clientid' => $client->id, 'companyname' => 'Other Ltd', 'customfields' => json_encode([$choice->id => 'Charity']),
    ])->assertStatus(422);

    expect($client->fresh()->company_name)->toBe('Example Ltd')
        ->and($choice->valueFor($client->id))->toBeNull();
});

test('a serialised object is never brought to life', function () {
    cfField('Department');
    $client = Client::factory()->create();

    $this->withHeaders(cfApiHeaders())->post('/api/v1/updateclient', [
        'clientid' => $client->id, 'customfields' => base64_encode(serialize(new ArrayObject(['Department' => 'Accounts']))),
    ])->assertStatus(422);
});

test('a customfields string too long to be honest is refused before it is decoded', function () {
    cfField('Department');
    $client = Client::factory()->create();
    $tooLong = base64_encode(serialize(['Department' => str_repeat('a', 60000)]));

    $this->withHeaders(cfApiHeaders())->post('/api/v1/updateclient', [
        'clientid' => $client->id, 'customfields' => $tooLong,
    ])->assertStatus(422)->assertJsonFragment(['message' => 'customfields is longer than 65536 characters.']);

    expect(CustomFieldValue::where('rel_id', $client->id)->count())->toBe(0);
});
