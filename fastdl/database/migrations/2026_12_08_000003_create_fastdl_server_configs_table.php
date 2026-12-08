<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fastdl_server_configs', function (Blueprint $table) {
            $table->increments('id');

            $table->unsignedInteger('server_id')->unique();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();

            $table->unsignedInteger('storage_target_id')->nullable();
            $table->foreign('storage_target_id')->references('id')->on('fastdl_storage_targets')->nullOnDelete();

            $table->string('profile')->nullable();
            $table->json('includes');
            $table->json('excludes');
            $table->string('delete_mode')->default('mirror');
            $table->boolean('upload_plain')->default(false);

            // Phase 2 options, stored now so the schema does not change again. Both default to off.
            $table->boolean('write_resource_list')->default(false);
            $table->boolean('set_download_url')->default(false);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fastdl_server_configs');
    }
};
