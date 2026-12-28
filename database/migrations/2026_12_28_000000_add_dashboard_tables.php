<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('downloads', function (Blueprint $table) {
            $table->string('quality', 5)->default('max');
        });

        Schema::create('operators', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });

        Schema::create('media_activity', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('channel', 12);
            $table->string('platform', 32);
            $table->string('status', 16);
            $table->string('failure', 64)->nullable();
            $table->string('delivery', 16)->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->timestamps();
            $table->index(['created_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('downloads', function (Blueprint $table) {
            $table->dropColumn('quality');
        });
        Schema::dropIfExists('media_activity');
        Schema::dropIfExists('operators');
    }
};
