<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Server extends Model {
    use HasFactory;

    protected $fillable = ["name", "hostname", "ip_address", "max_accounts", "type", "username", "password", "access_hash", "port", "active", "disabled", "nameserver1", "nameserver2", "nameserver3", "nameserver4", "nameserver5", "settings"];
    protected $hidden = ["password", "access_hash"];
    protected function casts(): array { return ["active" => "boolean", "disabled" => "boolean", "password" => "encrypted", "access_hash" => "encrypted", "settings" => "array"]; }

    /** One of the type-specific settings, or the default when it is not set. */
    public function setting(string $key, mixed $default = null): mixed
    {
        $value = ($this->settings ?? [])[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }

    public function groups() { return $this->belongsToMany(ServerGroup::class, "server_group_server"); }

    /**
     * A server's module credentials are kept apart from it (module_credentials,
     * encrypted, no foreign key). They go with the server rather than stay
     * behind as secrets nothing points at.
     */
    protected static function booted(): void
    {
        static::deleted(function (Server $server) {
            ModuleCredential::query()->where('owner_type', 'server')->where('owner_id', $server->id)->delete();
        });
    }
}
