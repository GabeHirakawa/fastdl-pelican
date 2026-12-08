<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fastdl_storage_targets', function (Blueprint $table) {
            $table->increments('id');

            // null = shared storage managed by admins, otherwise the user who owns the credentials
            $table->unsignedInteger('owner_id')->nullable();
            $table->foreign('owner_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('name');
            $table->string('endpoint')->nullable();
            $table->string('region')->default('us-east-1');
            $table->string('bucket');
            $table->text('access_key');
            $table->text('secret_key');
            $table->boolean('path_style')->default(false);
            $table->string('public_url');
            $table->string('key_layout')->default('shared');
            $table->string('cache_control')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fastdl_storage_targets');
    }
};
