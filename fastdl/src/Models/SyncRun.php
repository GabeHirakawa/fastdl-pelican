<?php

namespace GabeHirakawa\Fastdl\Models;

use App\Models\Server;
use App\Models\User;
use GabeHirakawa\Fastdl\Enums\RunMode;
use GabeHirakawa\Fastdl\Enums\RunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property Server $server
 * @property ?int $storage_target_id
 * @property ?StorageTarget $storageTarget
 * @property ?int $user_id
 * @property ?User $user
 * @property string $trigger
 * @property RunMode $mode
 * @property RunStatus $status
 * @property bool $dry_run
 * @property bool $deletions_confirmed
 * @property array<string, mixed> $settings
 * @property int $count_new
 * @property int $count_changed
 * @property int $count_unchanged
 * @property int $count_delete
 * @property int $count_skipped
 * @property int $count_uploaded
 * @property int $count_failed
 * @property int $count_deleted
 * @property int $bytes_planned
 * @property int $bytes_uploaded
 * @property ?string $message
 * @property ?Carbon $claimed_at
 * @property ?Carbon $last_activity_at
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property Carbon $created_at
 */
class SyncRun extends Model
{
    protected $table = 'fastdl_runs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'mode' => RunMode::class,
            'status' => RunStatus::class,
            'dry_run' => 'boolean',
            'deletions_confirmed' => 'boolean',
            'settings' => 'array',
            'bytes_planned' => 'integer',
            'bytes_uploaded' => 'integer',
            'claimed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(SyncRunEntry::class, 'run_id');
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function plannedUploads(): int
    {
        return $this->count_new + $this->count_changed;
    }

    public function touchActivity(): void
    {
        $this->last_activity_at = now();
    }
}
