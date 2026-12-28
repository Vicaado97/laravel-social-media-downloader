<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('downloads', fn (Blueprint $table) => $table->json('files')->nullable());
        Schema::table('profile_exports', fn (Blueprint $table) => $table->string('format', 8)->default('zip'));
    }

    public function down(): void
    {
        Schema::table('profile_exports', fn (Blueprint $table) => $table->dropColumn('format'));
        Schema::table('downloads', fn (Blueprint $table) => $table->dropColumn('files'));
    }
};
