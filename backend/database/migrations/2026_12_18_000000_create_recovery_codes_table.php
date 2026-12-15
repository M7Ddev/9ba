<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recovery codes: a way back to a `client_id` from another browser.
 *
 * Only the code's hash is kept, so the table alone opens nobody's recipes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->char('code_hash', 64)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_codes');
    }
};
