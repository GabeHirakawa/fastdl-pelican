<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fastdl_agents', function (Blueprint $table) {
            $table->increments('id');

            $table->unsignedInteger('node_id')->unique();
            $table->foreign('node_id')->references('id')->on('nodes')->cascadeOnDelete();

            // Tokens look like "fdl_<token_id>.<secret>". Only a hash of the secret is stored.
            $table->string('token_id', 32)->unique();
            $table->string('token_hash', 64);

            $table->string('version')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fastdl_agents');
    }
};
