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
        Schema::create('discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->unsignedTinyInteger('percent');
            $table->string('period', 20)->nullable();
            $table->boolean('first_time_only')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });

        // The standing offer. Staff can turn it off like any other.
        DB::table('discounts')->insert([
            'name' => 'First-time subscribers',
            'percent' => 20,
            'period' => 'yearly',
            'first_time_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('memos', function (Blueprint $table) {
            $table->id();
            $table->string('title', 80);
            $table->text('body');
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            // Base64, because a binary column holds only 64 KB in MySQL and TiDB.
            $table->mediumText('image');
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->string('link', 500)->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('releases', function (Blueprint $table) {
            $table->id();
            $table->string('version', 20);
            $table->string('link', 500);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['releases', 'banners', 'memos', 'discounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
