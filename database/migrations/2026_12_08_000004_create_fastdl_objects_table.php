<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The manifest: one row per object a server uploaded. Sync only ever deletes keys listed here.
     */
    public function up(): void
    {
        Schema::create('fastdl_objects', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedInteger('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();

            $table->unsignedInteger('storage_target_id');
            $table->foreign('storage_target_id')->references('id')->on('fastdl_storage_targets')->cascadeOnDelete();

            $table->string('object_key', 700);
            $table->string('source_path', 700);
            $table->unsignedBigInteger('source_size');
            $table->unsignedBigInteger('source_mtime');
            $table->unsignedBigInteger('stored_size')->default(0);
            $table->timestamp('uploaded_at')->nullable();

            $table->unique(['server_id', 'storage_target_id', 'object_key'], 'fastdl_objects_unique');
            $table->index(['storage_target_id', 'object_key'], 'fastdl_objects_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fastdl_objects');
    }
};
