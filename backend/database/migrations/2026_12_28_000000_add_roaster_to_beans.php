<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The roastery a bag came from. Optional; bags saved before this have none. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beans', function (Blueprint $table) {
            $table->string('roaster', 60)->default('');
        });
    }

    public function down(): void
    {
        Schema::table('beans', function (Blueprint $table) {
            $table->dropColumn('roaster');
        });
    }
};
