<?php

namespace App\Actions\LegacyTags;

use App\Models\LegacyLinkInvite;
use App\Models\LegacyStory;
use App\Models\User;
use App\Support\LegacyTags\TagLinkTarget;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Invita a alguien a encadenar su tarjeta" (docs/NFC.md §Tarjetas
 * encadenadas): the story owner creates a 40-char token link
 * (`/encadenar/{token}`) that lets someone who bought THEIR OWN card chain
 * it to this memory. Uses are consumed by ActivateTag::link; revoking is
 * instant. Owner-only — callers authorise.
 */
class ManageLinkInvites
{
    public function create(LegacyStory $story, User $user, ?string $holderName = null, ?int $maxUses = null): LegacyLinkInvite
    {
        $active = $story->linkInvites()->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();

        if ($active >= (int) config('legacy.stories.max_link_invites', 20)) {
            throw ValidationException::withMessages(['holder_name' => __('Ya tienes muchas invitaciones activas. Desactiva alguna para crear otra.')]);
        }

        do {
            $token = Str::random(40);
        } while (LegacyLinkInvite::query()->where('token', $token)->exists());

        $invite = LegacyLinkInvite::create([
            'uuid' => (string) Str::uuid(),
            'token' => $token,
            'legacy_story_id' => $story->id,
            'created_by' => $user->id,
            'holder_name' => TagLinkTarget::cleanHolder($holderName),
            'max_uses' => max(1, min(20, $maxUses ?? 1)),
            'uses' => 0,
            'expires_at' => now()->addDays(max(1, (int) config('legacy.stories.link_invite_ttl_days', 30))),
        ]);

        activity()->causedBy($user)->performedOn($story)
            ->withProperties(['invite' => $invite->uuid, 'max_uses' => $invite->max_uses])
            ->log('legacy_story.link_invite_created');

        return $invite;
    }

    public function revoke(LegacyLinkInvite $invite, User $user): void
    {
        if ($invite->revoked_at !== null) {
            return;
        }

        $invite->forceFill(['revoked_at' => now()])->save();

        activity()->causedBy($user)->performedOn($invite->story ?? $invite)
            ->withProperties(['invite' => $invite->uuid])
            ->log('legacy_story.link_invite_revoked');
    }
}
