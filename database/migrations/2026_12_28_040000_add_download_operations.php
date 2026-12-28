<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_settings', function (Blueprint $table) {
            $table->id();
            $table->json('options')->nullable();
            $table->date('day')->nullable();
            $table->unsignedBigInteger('bandwidth')->default(0);
            $table->timestamps();
        });
        DB::table('service_settings')->insert(['id' => 1]);
        Schema::table('downloads', function (Blueprint $table) {
            $table->json('transfer')->nullable();
            $table->unsignedBigInteger('reserved')->default(0);
            $table->unsignedTinyInteger('retries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('downloads', fn (Blueprint $t) => $t->dropColumn(['transfer', 'reserved', 'retries']));
        Schema::dropIfExists('service_settings');
    }
};
