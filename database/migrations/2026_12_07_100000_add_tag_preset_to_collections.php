<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approved Finisher Legacy Tag designs (docs/cambios, 2026-12): every tag
 * is the same chamfered PVC card with a metal bezel; a design is a PRESET
 * (carmesi, rose, grafito-oro, carbono-forjado — App\Support\Collections\
 * TagPresets) plus an optional front phrase (empty → "TAP NFC").
 *
 * Purely additive: the destination art columns stay for legacy data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->string('tag_preset', 40)->nullable()->after('tag_front_art');
            $table->string('tag_phrase', 80)->nullable()->after('tag_preset');
        });

        Schema::table('collection_designs', function (Blueprint $table) {
            $table->string('preset', 40)->nullable()->after('front_art_path');
            $table->string('phrase', 80)->nullable()->after('preset');
        });
    }

    public function down(): void
    {
        Schema::table('collection_designs', function (Blueprint $table) {
            $table->dropColumn(['preset', 'phrase']);
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->dropColumn(['tag_preset', 'tag_phrase']);
        });
    }
};
