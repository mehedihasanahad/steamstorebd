<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Somewhere for a block to live.
 *
 * A nullable timestamp rather than a boolean: the question an admin asks is
 * almost always "when did this happen, and why", and a flag answers neither.
 * Null means the account is in good standing, which is what every existing row
 * becomes — nobody is blocked by this running.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Indexed because every authenticated request asks this question.
            $table->timestamp('blocked_at')->nullable()->index()->after('is_admin');
            $table->string('blocked_reason')->nullable()->after('blocked_at');
            $table->foreignId('blocked_by_admin_id')->nullable()->after('blocked_reason')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('blocked_by_admin_id');
            $table->dropColumn(['blocked_at', 'blocked_reason']);
        });
    }
};
