<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a brew be reopened exactly as it was, and shared by link.
 *
 * Every column is nullable so brews logged before this migration stay valid:
 * they simply reopen with the setup rebuilt from the older columns, and are not
 * shared until their owner chooses to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brews', function (Blueprint $table) {
            // The full form as the user submitted it. The older columns hold
            // only part of it (no serve style, dose or ice override), which is
            // not enough to put the form back the way it was.
            $table->json('setup')->nullable();

            // The language the recipe prose was written in, so a reopened
            // recipe can offer to translate when the UI language differs.
            $table->string('language', 2)->nullable();

            // What the owner called it when they shared it ("Mohammed's coffee").
            // Prefixed so the schema cannot be misread as storing a person's
            // name: this is display text the user chose to publish.
            $table->string('recipe_name', 60)->nullable();

            // The secret in a share link. Random and unguessable, and null until
            // the owner shares — so a brew is private unless deliberately made
            // otherwise, and the numeric id never appears in a public URL.
            $table->string('share_token', 32)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('brews', function (Blueprint $table) {
            $table->dropUnique(['share_token']);
            $table->dropColumn(['setup', 'language', 'recipe_name', 'share_token']);
        });
    }
};
