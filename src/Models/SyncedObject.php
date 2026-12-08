<?php

namespace GabeHirakawa\Fastdl\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One manifest row: an object this server put in the bucket.
 *
 * @property int $id
 * @property int $server_id
 * @property int $storage_target_id
 * @property string $object_key
 * @property string $source_path
 * @property int $source_size
 * @property int $source_mtime
 * @property int $stored_size
 */
class SyncedObject extends Model
{
    public $timestamps = false;

    protected $table = 'fastdl_objects';

    protected $fillable = [
        'server_id', 'storage_target_id', 'object_key', 'source_path', 'source_size', 'source_mtime', 'stored_size', 'uploaded_at',
    ];

    protected function casts(): array
    {
        return [
            'source_size' => 'integer',
            'source_mtime' => 'integer',
            'stored_size' => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }
}
