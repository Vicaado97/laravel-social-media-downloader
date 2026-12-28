<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profile_settings', function (Blueprint $table) {
            $table->id();
            $table->text('provider_key')->nullable();
            foreach (['web', 'api', 'telegram'] as $channel) {
                $table->boolean($channel)->default(false);
            }
            $table->unsignedInteger('page_limit')->default(5);
            $table->unsignedInteger('daily_budget')->default(10);
            $table->date('day')->nullable();
            $table->unsignedInteger('used')->default(0);
            $table->timestamps();
        });
        DB::table('profile_settings')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('profile_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('telegram_member_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->text('handle');
            $table->string('channel', 12);
            $table->string('selection', 10);
            $table->string('quality', 5);
            $table->string('watermark', 20);
            $table->string('status', 16)->default('scanning');
            $table->string('note')->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::table('downloads', function (Blueprint $table) {
            $table->uuid('profile_id')->nullable()->index();
            $table->unsignedInteger('part')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('downloads', function (Blueprint $table) {
            $table->dropIndex(['profile_id']);
            $table->dropColumn(['profile_id', 'part']);
        });
        Schema::dropIfExists('profile_exports');
        Schema::dropIfExists('profile_settings');
    }
};
