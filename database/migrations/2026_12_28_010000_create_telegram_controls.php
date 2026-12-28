<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('managed')->default(false);
            $table->text('token')->nullable();
            $table->text('secret')->nullable();
            $table->string('username', 64)->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('approval')->default(false);
            $table->boolean('allow_links')->default(true);
            $table->unsignedInteger('daily_limit')->default(0);
            $table->unsignedInteger('max_bytes')->nullable();
            $table->text('welcome')->nullable();
            $table->json('denied')->nullable();
            $table->timestamps();
        });
        DB::table('telegram_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('telegram_members', function (Blueprint $table) {
            $table->id();
            $table->string('bot_id', 32);
            $table->string('identity', 64)->unique();
            $table->text('chat_id');
            $table->string('display_name', 160)->nullable();
            $table->string('username', 64)->nullable();
            $table->string('status', 10);
            $table->unsignedInteger('daily_limit')->nullable();
            $table->json('denied')->nullable();
            $table->date('request_day')->nullable();
            $table->unsignedInteger('used')->default(0);
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('delivered')->default(0);
            $table->timestamp('last_seen_at');
            $table->index(['bot_id', 'status', 'last_seen_at']);
            $table->timestamps();
        });
        Schema::table('downloads', function (Blueprint $table) {
            $table->foreignId('telegram_member_id')->nullable()->constrained('telegram_members')->cascadeOnDelete();
        });
        Schema::create('telegram_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('operator_id');
            $table->string('action');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_changes');
        Schema::table('downloads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('telegram_member_id');
        });
        Schema::dropIfExists('telegram_members');
        Schema::dropIfExists('telegram_settings');
    }
};
