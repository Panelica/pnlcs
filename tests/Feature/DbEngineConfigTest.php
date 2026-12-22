<?php

/*
 * DB_ENGINE: the table engine for MySQL and MariaDB. Unset, the server's
 * default is used as before; a server that defaults to MyISAM fails the
 * migrations with "Specified key was too long" (1071) until it is InnoDB.
 */

function databaseConfigWithEngine(?string $engine): array
{
    if ($engine !== null) {
        putenv("DB_ENGINE={$engine}");
        $_ENV['DB_ENGINE'] = $_SERVER['DB_ENGINE'] = $engine;
    }

    try {
        return require config_path('database.php');
    } finally {
        putenv('DB_ENGINE');
        unset($_ENV['DB_ENGINE'], $_SERVER['DB_ENGINE']);
    }
}

test('without DB_ENGINE the server default engine is used, as before', function () {
    $config = databaseConfigWithEngine(null);

    expect($config['connections']['mysql']['engine'])->toBeNull()
        ->and($config['connections']['mariadb']['engine'])->toBeNull();
});

test('DB_ENGINE sets the engine for MySQL and MariaDB', function () {
    $config = databaseConfigWithEngine('InnoDB');

    expect($config['connections']['mysql']['engine'])->toBe('InnoDB')
        ->and($config['connections']['mariadb']['engine'])->toBe('InnoDB');
});

test('a blank DB_ENGINE is the same as none', function () {
    // "DB_ENGINE=" in .env: MySQL refuses the "engine = " it would send (1064).
    $config = databaseConfigWithEngine('');

    expect($config['connections']['mysql']['engine'])->toBeNull()
        ->and($config['connections']['mariadb']['engine'])->toBeNull();
});
