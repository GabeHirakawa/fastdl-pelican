<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fastdl_runs', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->unsignedInteger('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();

            $table->unsignedInteger('storage_target_id')->nullable();
            $table->foreign('storage_target_id')->references('id')->on('fastdl_storage_targets')->nullOnDelete();

            $table->unsignedInteger('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();

            $table->string('trigger')->default('manual');
            $table->string('mode');
            $table->string('status');
            $table->boolean('dry_run')->default(false);
            $table->boolean('deletions_confirmed')->default(false);

            // A snapshot of everything the plan depends on, so edits during a run cannot change it.
            $table->json('settings');

            $table->unsignedInteger('count_new')->default(0);
            $table->unsignedInteger('count_changed')->default(0);
            $table->unsignedInteger('count_unchanged')->default(0);
            $table->unsignedInteger('count_delete')->default(0);
            $table->unsignedInteger('count_skipped')->default(0);
            $table->unsignedInteger('count_uploaded')->default(0);
            $table->unsignedInteger('count_failed')->default(0);
            $table->unsignedInteger('count_deleted')->default(0);
            $table->unsignedBigInteger('bytes_planned')->default(0);
            $table->unsignedBigInteger('bytes_uploaded')->default(0);

            $table->text('message')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['server_id', 'status']);
        });

        Schema::create('fastdl_scan_files', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('run_id');
            $table->foreign('run_id')->references('id')->on('fastdl_runs')->cascadeOnDelete();
            $table->string('path', 700);
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('mtime');
        });

        Schema::create('fastdl_run_entries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('run_id');
            $table->foreign('run_id')->references('id')->on('fastdl_runs')->cascadeOnDelete();

            $table->string('action');
            $table->string('state')->default('pending');
            $table->string('object_key', 700);
            $table->string('source_path', 700)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('mtime')->default(0);
            $table->unsignedBigInteger('stored_size')->default(0);
            $table->string('reason')->nullable();
            $table->string('upload_id')->nullable();
            $table->text('error')->nullable();

            $table->index(['run_id', 'action', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fastdl_run_entries');
        Schema::dropIfExists('fastdl_scan_files');
        Schema::dropIfExists('fastdl_runs');
    }
};
