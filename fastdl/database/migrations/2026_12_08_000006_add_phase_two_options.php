<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fastdl_server_configs', function (Blueprint $table) {
            // Minutes between automatic syncs. Null turns the schedule off.
            $table->unsignedInteger('sync_interval_minutes')->nullable();

            // What the plugin last wrote into the server's own files, so it only
            // writes again when something changed and can clean up when switched off.
            $table->string('resource_list_hash', 64)->nullable();
            $table->string('download_url_written', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fastdl_server_configs', function (Blueprint $table) {
            $table->dropColumn(['sync_interval_minutes', 'resource_list_hash', 'download_url_written']);
        });
    }
};
