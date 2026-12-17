<?php

namespace App\Support\LegacyTags;

use App\Actions\Athletes\EnsureAthleteForUser;
use App\Exceptions\LegacyTags\TagActivationException;
use App\Models\Athlete;
use App\Models\LegacyLinkInvite;
use App\Models\LegacyStory;
use App\Models\LegacyTag;
use App\Models\LegacyTagActivationIntent;
use App\Models\User;

/**
 * Where a chained card points (docs/NFC.md §Tarjetas encadenadas), resolved
 * and authorised for one person:
 *
 *   new           → null (a fresh memory, the original behaviour)
 *   link_story    → one of THIS person's stories (STORY_NOT_OWNED otherwise)
 *   link_invite   → the story / person of a valid invite (LINK_INVITE_*)
 *   link_profile  → this person's own public profile
 *
 * Shared by the web activation, the Web NFC page and the API.
 */
final readonly class TagLinkTarget
{
    public const string MODE_NEW = 'new';

    public const string MODE_STORY = 'link_story';

    public const string MODE_INVITE = 'link_invite';

    public const string MODE_PROFILE = 'link_profile';

    public const array MODES = [self::MODE_NEW, self::MODE_STORY, self::MODE_INVITE, self::MODE_PROFILE];

    private function __construct(
        public string $mode,
        public ?LegacyStory $story,
        public ?Athlete $athlete,
        public ?LegacyLinkInvite $invite,
        public ?string $holderName,
    ) {}

    /**
     * @throws TagActivationException
     */
    public static function resolve(User $user, ?string $mode, ?string $storyPublicId = null, ?string $inviteToken = null, ?string $holderName = null): ?self
    {
        $mode = $mode ?: self::MODE_NEW;
        $holder = self::cleanHolder($holderName);

        return match ($mode) {
            self::MODE_STORY => new self($mode, self::ownedStory($user, (string) $storyPublicId), null, null, $holder),
            self::MODE_INVITE => self::fromInvite(self::usableInvite((string) $inviteToken), $holder),
            self::MODE_PROFILE => new self($mode, null, app(EnsureAthleteForUser::class)->handle($user, 'legacy_tag_link'), null, $holder),
            default => null,
        };
    }

    /** Staff re-link (ManageTag::relink): no ownership check — staff decides. */
    public static function forStaff(LegacyStory|Athlete $target, ?string $holderName = null): self
    {
        return $target instanceof LegacyStory
            ? new self(self::MODE_STORY, $target, null, null, self::cleanHolder($holderName))
            : new self(self::MODE_PROFILE, null, $target, null, self::cleanHolder($holderName));
    }

    /** The choice stored on an NFC activation intent at start. */
    public static function fromIntent(LegacyTagActivationIntent $intent): ?self
    {
        if ($intent->link_mode === null || $intent->link_mode === self::MODE_NEW) {
            return null;
        }

        $invite = $intent->link_invite_id !== null ? LegacyLinkInvite::query()->find($intent->link_invite_id) : null;

        if ($intent->link_mode === self::MODE_INVITE) {
            if ($invite === null) {
                throw TagActivationException::inviteInvalid();
            }

            return self::fromInvite($invite, $intent->holder_name);
        }

        return new self(
            $intent->link_mode,
            $intent->link_story_id !== null ? LegacyStory::query()->find($intent->link_story_id) : null,
            $intent->link_athlete_id !== null ? Athlete::query()->find($intent->link_athlete_id) : null,
            null,
            $intent->holder_name,
        );
    }

    public static function usableInvite(string $token): LegacyLinkInvite
    {
        $invite = preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1
            ? LegacyLinkInvite::query()->where('token', $token)->with('story')->first()
            : null;

        if ($invite === null || ($invite->legacy_story_id !== null && ($invite->story === null || $invite->story->trashed()))) {
            throw TagActivationException::inviteInvalid();
        }

        if ($invite->state() !== LegacyLinkInvite::STATE_ACTIVE) {
            throw TagActivationException::inviteExpired($invite->state());
        }

        return $invite;
    }

    public static function cleanHolder(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $name)));

        return $name === '' ? null : mb_substr($name, 0, 80);
    }

    /** Does this card already point exactly here? (idempotent re-activation) */
    public function sameAs(LegacyTag $tag): bool
    {
        return $tag->linked_story_id === $this->story?->id && $tag->linked_athlete_id === $this->athlete?->id;
    }

    /** @return array{linked_story_id: ?int, linked_athlete_id: ?int} */
    public function tagAttributes(): array
    {
        return ['linked_story_id' => $this->story?->id, 'linked_athlete_id' => $this->athlete?->id];
    }

    /** @return array{link_mode: string, link_story_id: ?int, link_athlete_id: ?int, link_invite_id: ?int, holder_name: ?string} */
    public function intentAttributes(): array
    {
        return [
            'link_mode' => $this->mode,
            'link_story_id' => $this->story?->id,
            'link_athlete_id' => $this->athlete?->id,
            'link_invite_id' => $this->invite?->id,
            'holder_name' => $this->holderName,
        ];
    }

    public function title(): ?string
    {
        if ($this->story !== null) {
            return $this->story->title;
        }

        return $this->athlete?->full_name;
    }

    private static function fromInvite(LegacyLinkInvite $invite, ?string $holder): self
    {
        $invite->loadMissing('story', 'athlete');

        return new self(self::MODE_INVITE, $invite->story, $invite->legacy_story_id === null ? $invite->athlete : null, $invite, $holder ?? $invite->holder_name);
    }

    private static function ownedStory(User $user, string $publicId): LegacyStory
    {
        $athleteId = $user->athlete()->value('id');
        $story = $athleteId === null || $publicId === '' ? null : LegacyStory::query()
            ->where('public_id', strtolower($publicId))
            ->where('athlete_id', $athleteId)
            ->first();

        return $story ?? throw TagActivationException::storyNotOwned();
    }
}
