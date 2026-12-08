<?php

use App\Models\RegistrarSettings;
use App\Services\Module\ModuleRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * domains/available.json is served by its own host in production, and takes
 * domain-name and tlds as plain (repeatable) parameters. Sent to httpapi.com
 * as domain-name[0] / tlds[0], every searched name came back as registered.
 * An answer that does not say free or registered is no answer, so the lookup
 * can fall back to the registry.
 */
function resellerClubAvailability(string $testMode = '0'): array
{
    RegistrarSettings::updateOrCreate(
        ['registrar' => 'resellerclub', 'setting' => 'test_mode'],
        ['value' => $testMode]
    );

    return app(ModuleRegistry::class)->getRegistrarModule('ResellerClub')->checkAvailability('freename.com');
}

test('availability is asked on the host and with the parameters the API takes', function (string $testMode, string $host) {
    Http::fake(['*' => Http::response(['freename.com' => ['status' => 'available']], 200)]);

    $result = resellerClubAvailability($testMode);

    expect($result['available'])->toBeTrue()
        ->and($result)->not->toHaveKey('error');
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), "https://{$host}/api/domains/available.json?")
        && str_contains($request->url(), 'domain-name=freename&tlds=com&'));
})->with([
    'production' => ['0', 'domaincheck.httpapi.com'],
    'test mode' => ['1', 'test.httpapi.com'],
]);

test('a registered name is reported as taken', function (string $status) {
    Http::fake(['*' => Http::response(['freename.com' => ['status' => $status]], 200)]);

    $result = resellerClubAvailability();

    expect($result['available'])->toBeFalse()
        ->and($result)->not->toHaveKey('error');
})->with(['regthroughus', 'regthroughothers']);

test('a lookup the API did not answer is an error, not a registration', function (array $body, int $code) {
    Http::fake(['*' => Http::response($body, $code)]);

    $result = resellerClubAvailability();

    expect($result['available'])->toBeFalse()
        ->and($result['error'] ?? null)->not->toBeEmpty();
})->with([
    'HTTP failure' => [[], 500],
    'API error' => [['status' => 'ERROR', 'message' => 'Access Denied'], 200],
    'unknown status' => [['freename.com' => ['status' => 'unknown']], 200],
    'name missing from the answer' => [[], 200],
]);
