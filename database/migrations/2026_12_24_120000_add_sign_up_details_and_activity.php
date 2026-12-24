<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('terms_version', 20)->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
        });

        foreach (DB::table('users')->get(['id', 'name']) as $user) {
            $hasLast = str_contains($user->name, ' ');
            DB::table('users')->where('id', $user->id)->update([
                'first_name' => Str::limit($hasLast ? Str::beforeLast($user->name, ' ') : $user->name, 100, ''),
                'last_name' => $hasLast ? Str::limit(Str::afterLast($user->name, ' '), 100, '') : null,
            ]);
        }

        // Sign-ups that still wait for the code from the email.
        Schema::create('pending_registrations', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('code', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('phone', 20);
            $table->string('email')->index();
            $table->string('password');
            $table->string('terms_version', 20);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('identifier', 64)->index();
            $table->string('name', 160)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('premium_uses')->default(0);
            $table->timestamp('last_seen_at')->index();
            $table->timestamps();

            $table->unique(['user_id', 'identifier']);
        });

        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('type', 30);
            $table->boolean('unusual')->default(false);
            $table->string('email')->nullable()->index();
            $table->string('ip', 45)->nullable()->index();
            $table->string('device', 64)->nullable()->index();
            $table->string('device_name', 160)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['type', 'created_at']);
            $table->index(['unusual', 'created_at']);
        });

        Schema::create('blocks', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10);
            $table->string('value', 64);
            $table->string('label', 160)->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['type', 'value']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['blocks', 'activities', 'devices', 'pending_registrations'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['first_name', 'last_name', 'phone', 'terms_version', 'terms_accepted_at']);
        });
    }
};
