<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One encrypted module credential.
 *
 * The value is encrypted by the model cast and is never rendered back. A row
 * exists only for a credential field stored outside the standard server
 * columns (password, access_hash, username).
 */
class ModuleCredential extends Model
{
    protected $table = 'module_credentials';

    protected $fillable = [
        'owner_type', 'owner_id', 'module', 'key', 'value',
    ];

    protected $hidden = [
        'value',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
            'owner_id' => 'integer',
        ];
    }
}
