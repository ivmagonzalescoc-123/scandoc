<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('pending_registrations', fn (Blueprint $table) => $table->string('phone', 20)->nullable()->change());
        // For finding out if another account uses a number.
        Schema::table('users', fn (Blueprint $table) => $table->index('phone'));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropIndex(['phone']));
        DB::table('pending_registrations')->whereNull('phone')->delete();
        Schema::table('pending_registrations', fn (Blueprint $table) => $table->string('phone', 20)->nullable(false)->change());
    }
};
