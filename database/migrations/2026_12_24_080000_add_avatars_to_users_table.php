<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Changes with every photo, so the app knows when to download it again.
            $table->string('avatar_version', 16)->nullable();
        });

        // Kept apart from users, so loading accounts never loads pictures.
        Schema::create('user_avatars', function (Blueprint $table) {
            $table->foreignId('user_id')->primary();
            $table->binary('image');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_avatars');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('avatar_version');
        });
    }
};
