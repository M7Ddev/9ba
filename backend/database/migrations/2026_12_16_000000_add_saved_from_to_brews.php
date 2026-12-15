<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers which shared recipe a brew was saved from.
 *
 * Its job is to make saving idempotent: pressing "save" twice on the same
 * shared link updates the one copy instead of filling the log with duplicates.
 * Null on every brew the user generated themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brews', function (Blueprint $table) {
            $table->string('saved_from', 32)->nullable();

            // The lookup is always "this browser's copy of this link".
            $table->index(['client_id', 'saved_from']);
        });
    }

    public function down(): void
    {
        Schema::table('brews', function (Blueprint $table) {
            $table->dropIndex(['client_id', 'saved_from']);
            $table->dropColumn('saved_from');
        });
    }
};
