<?php

namespace GabeHirakawa\Fastdl\Models;

use App\Models\Server;
use GabeHirakawa\Fastdl\Enums\DeleteMode;
use GabeHirakawa\Fastdl\Sync\Selection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property Server $server
 * @property ?int $storage_target_id
 * @property ?StorageTarget $storageTarget
 * @property ?string $profile
 * @property string[] $includes
 * @property string[] $excludes
 * @property DeleteMode $delete_mode
 * @property bool $upload_plain
 * @property bool $write_resource_list
 * @property bool $set_download_url
 * @property ?int $sync_interval_minutes
 * @property ?string $resource_list_hash
 * @property ?string $download_url_written
 * @property ?string $resource_list_path
 * @property ?string $download_url_path
 */
class ServerConfig extends Model
{
    protected $table = 'fastdl_server_configs';

    protected $fillable = [
        'server_id', 'storage_target_id', 'profile', 'includes', 'excludes', 'delete_mode',
        'upload_plain', 'write_resource_list', 'set_download_url', 'sync_interval_minutes',
    ];

    protected $attributes = [
        'includes' => '[]',
        'excludes' => '[]',
        'delete_mode' => 'mirror',
        'upload_plain' => false,
        'write_resource_list' => false,
        'set_download_url' => false,
    ];

    protected function casts(): array
    {
        return [
            'includes' => 'array',
            'excludes' => 'array',
            'delete_mode' => DeleteMode::class,
            'upload_plain' => 'boolean',
            'write_resource_list' => 'boolean',
            'set_download_url' => 'boolean',
            'sync_interval_minutes' => 'integer',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function storageTarget(): BelongsTo
    {
        return $this->belongsTo(StorageTarget::class, 'storage_target_id');
    }

    public function selection(): Selection
    {
        return new Selection($this->includes ?? [], $this->excludes ?? []);
    }

    public function applySelection(Selection $selection): void
    {
        $this->includes = $selection->includes();
        $this->excludes = $selection->excludes();
    }

    public static function forServer(Server $server): self
    {
        return self::query()->firstOrNew(['server_id' => $server->id]);
    }
}
