<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Varias tarjetas para la misma medalla (docs/NFC.md §Tarjetas encadenadas).
 * Purely additive:
 *
 * - `legacy_tags.linked_story_id` / `linked_athlete_id`: an activated card
 *   that does NOT get its own story — it opens another memory (or a
 *   person's public profile). `holder_name` = who carries it ("Papá"),
 *   `link_locked` = permanent once confirmed (only staff re-links).
 *   The story's primary card stays `legacy_stories.legacy_tag_id`.
 * - `legacy_link_invites`: a story owner invites someone who bought their
 *   own card to chain it to the owner's memory ("encadenar a alguien").
 * - `legacy_tag_activation_intents.link_*`: the choice made at NFC start,
 *   applied at confirm.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legacy_tags', function (Blueprint $table) {
            $table->foreignId('linked_story_id')->nullable()->constrained('legacy_stories')->nullOnDelete();
            $table->foreignId('linked_athlete_id')->nullable()->constrained('athletes')->nullOnDelete();
            $table->string('holder_name', 80)->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->boolean('link_locked')->default(false);
        });

        Schema::create('legacy_link_invites', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('token', 40)->unique();
            $table->foreignId('legacy_story_id')->nullable()->constrained('legacy_stories')->cascadeOnDelete();
            $table->foreignId('athlete_id')->nullable()->constrained('athletes')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('holder_name', 80)->nullable();
            $table->unsignedSmallInteger('max_uses')->default(1);
            $table->unsignedSmallInteger('uses')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['legacy_story_id', 'revoked_at']);
        });

        Schema::table('legacy_tag_activation_intents', function (Blueprint $table) {
            $table->string('link_mode', 20)->nullable();
            $table->foreignId('link_story_id')->nullable()->constrained('legacy_stories')->nullOnDelete();
            $table->foreignId('link_athlete_id')->nullable()->constrained('athletes')->nullOnDelete();
            $table->foreignId('link_invite_id')->nullable()->constrained('legacy_link_invites')->nullOnDelete();
            $table->string('holder_name', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('legacy_tag_activation_intents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('link_invite_id');
            $table->dropConstrainedForeignId('link_athlete_id');
            $table->dropConstrainedForeignId('link_story_id');
            $table->dropColumn(['link_mode', 'holder_name']);
        });

        Schema::dropIfExists('legacy_link_invites');

        Schema::table('legacy_tags', function (Blueprint $table) {
            $table->dropConstrainedForeignId('linked_athlete_id');
            $table->dropConstrainedForeignId('linked_story_id');
            $table->dropColumn(['holder_name', 'linked_at', 'link_locked']);
        });
    }
};
