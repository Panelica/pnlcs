<?php

use App\Models\Server;
use App\Services\ServerAccountSync;

/*
 * accounts() promises "the same shape whatever the module", but modules
 * disagree on one key: some report the account owner as "owner", others
 * (Virtualmin's listAccounts) as "username" and say nothing about creation.
 * The owner fell through to an empty string, blanking the sync page's owner
 * column, and modules that know listAccountDetails() were the only ones
 * immune. The mapping now falls back owner -> username and leaves created
 * null when the module does not know it.
 */

test('accounts() maps owner from owner or username, and created stays null when unknown', function () {
    $server = Server::factory()->create();
    $sync = app(ServerAccountSync::class);

    $module = new class
    {
        public function listAccounts(object $server): array
        {
            return [
                ['id' => '1', 'domain' => 'one.example', 'username' => 'one-user', 'email' => 'one@example.com', 'status' => 'active'],
                ['id' => '2', 'domain' => 'two.example', 'owner' => 'two-owner', 'email' => '', 'created' => '2026-01-01'],
            ];
        }
    };

    $accounts = $sync->accounts($server, $module);

    expect($accounts)->toHaveCount(2)
        ->and($accounts[0]['owner'])->toBe('one-user')
        ->and($accounts[0]['created'])->toBeNull()
        ->and($accounts[1]['owner'])->toBe('two-owner')
        ->and($accounts[1]['created'])->toBe('2026-01-01');
});

test('accounts() prefers listAccountDetails() when the module offers it', function () {
    $server = Server::factory()->create();
    $sync = app(ServerAccountSync::class);

    $module = new class
    {
        public function listAccounts(object $server): array
        {
            return [['id' => 'x', 'domain' => 'never-read.example']];
        }

        public function listAccountDetails(object $server): array
        {
            return [['id' => '1', 'domain' => 'rich.example', 'owner' => 'rich-owner', 'email' => '', 'status' => 'active', 'plan' => null, 'created' => '2026-02-02', 'kind' => 'account']];
        }
    };

    expect($sync->accounts($server, $module))->toBe([[
        'id' => '1', 'domain' => 'rich.example', 'owner' => 'rich-owner', 'email' => '',
        'status' => 'active', 'plan' => null, 'created' => '2026-02-02', 'kind' => 'account',
    ]]);
});
