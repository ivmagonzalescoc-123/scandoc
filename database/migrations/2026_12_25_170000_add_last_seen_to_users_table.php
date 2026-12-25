<?php

use App\Models\User;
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
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_seen_at')->nullable()->index();
        });

        // What is known from the sessions people still have.
        $lastUse = DB::table('personal_access_tokens')
            ->selectRaw('max(coalesce(last_used_at, created_at))')
            ->whereColumn('tokenable_id', 'users.id')
            ->where('tokenable_type', (new User)->getMorphClass());

        DB::table('users')->update(['last_seen_at' => $lastUse]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_seen_at']);
            $table->dropColumn('last_seen_at');
        });
    }
};
