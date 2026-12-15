<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Favourite recipes, and the bean shelf.
 *
 * Shelf rows are grouped by `client_id` exactly like the brew log: a random
 * per-browser id, not an account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brews', function (Blueprint $table) {
            $table->boolean('is_favourite')->default(false);
        });

        Schema::create('beans', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->index();
            $table->string('label', 60);
            $table->string('origin');
            $table->string('process');
            $table->string('roast');
            $table->string('flavor_notes', 200)->default('');
            // Printed on most specialty bags, but not all of them.
            $table->date('roasted_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beans');

        Schema::table('brews', function (Blueprint $table) {
            $table->dropColumn('is_favourite');
        });
    }
};
