<?php

namespace GabeHirakawa\Fastdl\Models;

use App\Models\User;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ?int $owner_id
 * @property ?User $owner
 * @property string $name
 * @property ?string $endpoint
 * @property string $region
 * @property string $bucket
 * @property string $access_key
 * @property string $secret_key
 * @property bool $path_style
 * @property string $public_url
 * @property string $key_layout
 * @property ?string $cache_control
 * @property ?Carbon $verified_at
 */
class StorageTarget extends Model
{
    protected $table = 'fastdl_storage_targets';

    protected $fillable = [
        'owner_id', 'name', 'endpoint', 'region', 'bucket', 'access_key', 'secret_key',
        'path_style', 'public_url', 'key_layout', 'cache_control', 'verified_at',
    ];

    protected $hidden = ['access_key', 'secret_key'];

    protected $attributes = [
        'region' => 'us-east-1',
        'path_style' => false,
        'key_layout' => KeyLayout::SHARED,
    ];

    protected function casts(): array
    {
        return [
            'access_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'path_style' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function serverConfigs(): HasMany
    {
        return $this->hasMany(ServerConfig::class, 'storage_target_id');
    }

    public function isShared(): bool
    {
        return $this->owner_id === null;
    }

    /**
     * Storage a server may use: shared storage plus anything the server's owner added.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUsableBy(Builder $query, int $serverOwnerId): void
    {
        $query->where(fn (Builder $inner) => $inner->whereNull('owner_id')->orWhere('owner_id', $serverOwnerId));
    }

    public function displayName(): string
    {
        return $this->isShared() ? trans('fastdl::strings.storage.shared_name', ['name' => $this->name]) : $this->name;
    }
}
