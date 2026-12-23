<?php

use App\Domain\Mail\ReplyAddress;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table): void {
            $table->boolean('comment_emails')->default(true);
            // Part of the address this person's replies go to.
            $table->string('reply_token', 32)->nullable()->unique();
        });
        foreach (DB::table('memberships')->pluck('id') as $id) {
            DB::table('memberships')->where('id', $id)->update(['reply_token' => ReplyAddress::newToken()]);
        }
        Schema::table('comments', function (Blueprint $table): void {
            // The email a comment came from, so a repeated delivery is not posted twice.
            $table->char('source_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table): void {
            $table->dropUnique(['source_key']);
            $table->dropColumn('source_key');
        });
        Schema::table('memberships', function (Blueprint $table): void {
            $table->dropUnique(['reply_token']);
            $table->dropColumn(['comment_emails', 'reply_token']);
        });
    }
};
