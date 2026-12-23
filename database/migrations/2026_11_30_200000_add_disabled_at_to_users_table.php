<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nullable, so it is safe against the release it replaces: old code ignores the column.
 * User::canLogin() refuses an account with a value here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'disabled_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('disabled_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'disabled_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('disabled_at');
            });
        }
    }
};
