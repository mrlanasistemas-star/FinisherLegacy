<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\LegacyTags\ManageLinkInvites;
use App\Exceptions\LegacyTags\TagActivationException;
use App\Http\Controllers\Api\V1\Concerns\ApiResponses;
use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedUser;
use App\Http\Controllers\Controller;
use App\Models\LegacyLinkInvite;
use App\Models\LegacyStory;
use App\Models\User;
use App\Support\LegacyTags\StoryPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Varias tarjetas para la misma medalla" for the app (docs/api/v1.md
 * §Tarjetas encadenadas; docs/NFC.md §Tarjetas encadenadas). Same
 * presenter + ManageLinkInvites as the web — never a second implementation.
 * Linking itself happens in POST /tags/activation/start|confirm (`mode`).
 */
class LegacyLinkController extends Controller
{
    use ApiResponses;
    use ResolvesAuthenticatedUser;

    /** GET /me/linkable-stories — the person's memories a card can be chained to. */
    public function linkableStories(Request $request, StoryPresenter $presenter): JsonResponse
    {
        return $this->respond(self::linkableFor($this->sanctumUser($request), $presenter));
    }

    /** GET /stories/{publicId}/linked-tags — cards chained to my memory. */
    public function linkedTags(Request $request, string $publicId, StoryPresenter $presenter): JsonResponse
    {
        return $this->respond($presenter->linkedCards($this->ownedStory($request, $publicId)));
    }

    /** GET /stories/{publicId}/link-invites — my active invites for this memory. */
    public function invites(Request $request, string $publicId, StoryPresenter $presenter): JsonResponse
    {
        return $this->respond($presenter->linkInvites($this->ownedStory($request, $publicId)));
    }

    /** POST /stories/{publicId}/link-invites {holder_name?, max_uses?} */
    public function storeInvite(Request $request, string $publicId, ManageLinkInvites $invites): JsonResponse
    {
        $story = $this->ownedStory($request, $publicId);
        $data = $request->validate([
            'holder_name' => ['nullable', 'string', 'max:80'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $invite = $invites->create($story, $this->sanctumUser($request), $data['holder_name'] ?? null, isset($data['max_uses']) ? (int) $data['max_uses'] : null);

        return $this->respond(StoryPresenter::linkInvite($invite), __('Invitación lista. Compártela con quien tenga su propia tarjeta.'), [], 201);
    }

    /** DELETE /link-invites/{token} — the story owner (or its creator) revokes it. */
    public function destroyInvite(Request $request, string $token, ManageLinkInvites $invites): Response
    {
        $user = $this->sanctumUser($request);
        $invite = LegacyLinkInvite::query()->where('token', $token)->with('story')->first();

        if ($invite === null) {
            throw TagActivationException::inviteInvalid();
        }

        if ($invite->created_by !== $user->id && ! ($invite->story?->isOwnedBy($user) ?? false)) {
            throw TagActivationException::storyNotOwned();
        }

        $invites->revoke($invite, $user);

        return response()->noContent();
    }

    /**
     * GET /link-invites/{token} — public preview (the token is the owner's
     * grant). Never the owner's full name, email or any private media.
     */
    public function preview(string $token, StoryPresenter $presenter): JsonResponse
    {
        return $this->respond(self::previewFor($token, $presenter));
    }

    /**
     * @return array<string, mixed>
     */
    public static function previewFor(string $token, StoryPresenter $presenter): array
    {
        $invite = preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1
            ? LegacyLinkInvite::query()->where('token', $token)->with(['story.athlete', 'athlete', 'creator'])->first()
            : null;
        $story = $invite?->story;

        if ($invite === null || ($invite->legacy_story_id !== null && ($story === null || $story->trashed()))) {
            throw TagActivationException::inviteInvalid();
        }

        $card = $story !== null ? $presenter->linkableStory($story) : null;
        $state = $invite->state();

        return [
            'valid' => $state === LegacyLinkInvite::STATE_ACTIVE,
            'state' => $state,
            'type' => $story !== null ? 'story' : 'athlete',
            'story_title' => $card['title'] ?? null,
            'event_name' => $card['event_name'] ?? null,
            'race_name' => $card['race_name'] ?? null,
            'owner_first_name' => $story?->athlete?->first_name ?? $invite->athlete?->first_name ?? $invite->creator?->first_name,
            // A PIN-locked memory never shows its cover outside the owner's unlock.
            'cover_url' => $story !== null && ! $story->isPinProtected() ? ($card['cover_url'] ?? null) : null,
            'holder_name' => $invite->holder_name,
            'expires_at' => $invite->expires_at?->toIso8601String(),
            'url' => $invite->url(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function linkableFor(User $user, StoryPresenter $presenter): array
    {
        $athleteId = $user->athlete()->value('id');

        if ($athleteId === null) {
            return [];
        }

        return LegacyStory::query()
            ->where('athlete_id', $athleteId)
            ->with(StoryPresenter::STORY_RELATIONS)
            ->withCount('linkedTags')
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (LegacyStory $story) => $presenter->linkableStory($story))
            ->values()
            ->all();
    }

    private function ownedStory(Request $request, string $publicId): LegacyStory
    {
        $story = LegacyStory::query()->where('public_id', $publicId)->firstOrFail();

        if (! $story->isOwnedBy($this->sanctumUser($request))) {
            throw TagActivationException::storyNotOwned();
        }

        return $story;
    }
}
