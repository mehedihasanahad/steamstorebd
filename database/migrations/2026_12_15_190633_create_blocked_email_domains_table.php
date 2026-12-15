<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The domains an account may not be opened with.
 *
 * A table rather than a config array, because the useful list is the one that
 * grows: throwaway-mail providers appear faster than deploys do, and the
 * person who notices a new one is whoever is looking at the orders, not
 * whoever can edit a file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_email_domains', function (Blueprint $table) {
            $table->id();
            // Stored lower-case and bare -- "mailinator.com", never "@mailinator.com".
            $table->string('domain')->unique();
            $table->string('note')->nullable();
            $table->foreignId('created_by_admin_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_email_domains');
    }
};
