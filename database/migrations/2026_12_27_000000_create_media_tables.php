<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamps();
        });
        Schema::create('originals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source_key', 64);
            $table->json('items');
            $table->unique(['user_id', 'source_key']);
            $table->timestamps();
        });
        Schema::create('resolutions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('provider', 32);
            $table->longText('items');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::create('downloads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('resolution_id');
            $table->string('platform', 32);
            $table->string('status', 16)->default('queued');
            $table->string('format', 8);
            $table->json('positions');
            $table->unsignedSmallInteger('processed')->default(0);
            $table->string('idempotency_key', 64)->nullable();
            $table->unique(['user_id', 'idempotency_key']);
            $table->string('filename')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->json('error')->nullable();
            $table->timestamp('expires_at')->index();
            $table->index(['user_id', 'created_at']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['downloads', 'resolutions', 'originals', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
