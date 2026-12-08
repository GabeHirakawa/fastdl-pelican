<?php

namespace GabeHirakawa\Fastdl\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $run_id
 * @property SyncRun $run
 * @property string $action
 * @property string $state
 * @property string $object_key
 * @property ?string $source_path
 * @property int $size
 * @property int $mtime
 * @property int $stored_size
 * @property ?string $reason
 * @property ?string $upload_id
 * @property ?string $error
 */
class SyncRunEntry extends Model
{
    public const STATE_PENDING = 'pending';

    public const STATE_LEASED = 'leased';

    public const STATE_DONE = 'done';

    public const STATE_FAILED = 'failed';

    public $timestamps = false;

    protected $table = 'fastdl_run_entries';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'mtime' => 'integer',
            'stored_size' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class, 'run_id');
    }
}
