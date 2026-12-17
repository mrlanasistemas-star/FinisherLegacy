<?php

namespace App\Actions\LegacyTags;

use App\Actions\Athletes\EnsureAthleteForUser;
use App\Enums\AthleteOwnedProductStatus;
use App\Enums\LegacyTagEventType;
use App\Enums\LegacyTagStatus;
use App\Enums\StoryVisibility;
use App\Enums\TagAccessSource;
use App\Enums\TagScanEvent;
use App\Exceptions\LegacyTags\TagActivationException;
use App\Exceptions\LegacyTags\TagAlreadyActivatedException;
use App\Exceptions\LegacyTags\TagNotActivatableException;
use App\Models\AthleteOwnedProduct;
use App\Models\LegacyLinkInvite;
use App\Models\LegacyStory;
use App\Models\LegacyTag;
use App\Models\User;
use App\Services\Commerce\InventoryService;
use App\Services\LegacyTags\TagLifecycle;
use App\Support\LegacyTags\TagLinkTarget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * TAG → resolve → check state → (login) → claim → Legacy story
 * (docs/architecture/commerce-os.md §Activación). Same action for NFC, the
 * typed code and the API — only `$source` differs, for analytics.
 *
 * Exactly one owner, even under concurrent requests: a Cache lock per tag
 * plus `lockForUpdate()` on the row inside the transaction; the loser sees
 * TAG_ALREADY_ACTIVATED (or gets the same story back if it was the owner —
 * activation is idempotent for its owner, so a double tap never fails).
 */
class ActivateTag
{
    public function __construct(
        private readonly EnsureAthleteForUser $ensureAthlete,
        private readonly TagLifecycle $lifecycle,
        private readonly InventoryService $inventory,
        private readonly RecordTagScan $scans,
    ) {}

    public function handle(LegacyTag $tag, User $user, TagAccessSource $source = TagAccessSource::Link): LegacyStory
    {
        return Cache::lock("legacy-tag-activate:{$tag->id}", 10)->block(5, function () use ($tag, $user, $source) {
            $story = DB::transaction(function () use ($tag, $user, $source) {
                /** @var LegacyTag $tag */
                $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);
                // A Tarjeta de ánimo never becomes a story: it is bound to a
                // cheer link instead (App\Actions\Training\BindCheerCard).
                if ($tag->isCheerCard()) {
                    throw new TagNotActivatableException('cheer_card');
                }

                $athlete = $this->ensureAthlete->handle($user, 'legacy_tag_activation');

                if ($tag->status === LegacyTagStatus::Activated) {
                    if ($tag->owner_athlete_id === $athlete->id) {
                        // A chained card never gets a story of its own: it
                        // answers with the memory it opens (idempotent).
                        if ($tag->isLinked()) {
                            return $tag->openStory() ?? throw TagActivationException::linkLocked();
                        }

                        return $tag->story ?? $this->createStory($tag, $athlete->id);
                    }

                    throw new TagAlreadyActivatedException;
                }

                $this->claim($tag, $user, $athlete->id, $source, LegacyTagEventType::Activated);

                activity()->causedBy($user)->performedOn($tag)
                    ->withProperties(['serial' => $tag->serial, 'source' => $source->value])
                    ->log('tags.activated');

                return $this->createStory($tag, $athlete->id);
            });

            $this->scans->handle($tag->fresh(), TagScanEvent::ActivationCompleted, $source, $user, null, true);

            return $story;
        });
    }

    /**
     * "Varias tarjetas para la misma medalla" (docs/NFC.md §Tarjetas
     * encadenadas): activate the card WITHOUT a story of its own — it opens
     * the target memory (or person). The activating person still becomes
     * the card's owner (Mi equipo). Never creates a story, so it never
     * consumes story quota. Permanent once done (`link_locked`).
     *
     * Idempotent for the owner: the same target (or none) answers the
     * existing link; another target → TAG_LINK_LOCKED. A card already
     * activated by someone else → TAG_ALREADY_ACTIVATED.
     */
    public function link(LegacyTag $tag, User $user, ?TagLinkTarget $target, TagAccessSource $source = TagAccessSource::Link): LegacyTag
    {
        return Cache::lock("legacy-tag-activate:{$tag->id}", 10)->block(5, function () use ($tag, $user, $target, $source) {
            [$linked, $fresh] = DB::transaction(function () use ($tag, $user, $target, $source) {
                /** @var LegacyTag $tag */
                $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

                if ($tag->isCheerCard()) {
                    throw new TagNotActivatableException('cheer_card');
                }

                $athlete = $this->ensureAthlete->handle($user, 'legacy_tag_activation');

                if ($tag->status === LegacyTagStatus::Activated) {
                    if ($tag->owner_athlete_id !== $athlete->id) {
                        throw new TagAlreadyActivatedException;
                    }

                    if ($tag->isLinked()) {
                        if ($target === null || $target->sameAs($tag)) {
                            return [$tag, false];
                        }

                        throw TagActivationException::linkLocked();
                    }

                    // Its own memory already exists, or staff locked it.
                    if ($target === null || $tag->link_locked || $tag->story()->exists()) {
                        throw TagActivationException::linkLocked();
                    }

                    $this->assertNotSelf($tag, $target);
                    $this->consumeInvite($target);
                    $this->lifecycle->transition($tag, LegacyTagEventType::Linked, null, $this->linkAttributes($target), $user, null, $this->linkProperties($target, $source));
                } else {
                    if ($target === null) {
                        throw TagActivationException::linkLocked();
                    }

                    $this->consumeInvite($target);
                    $this->claim($tag, $user, $athlete->id, $source, LegacyTagEventType::Linked, $this->linkAttributes($target), $this->linkProperties($target, $source));
                }

                activity()->causedBy($user)->performedOn($tag)
                    ->withProperties(['serial' => $tag->serial, 'source' => $source->value, ...$this->linkProperties($target, $source)])
                    ->log('tags.linked');

                return [$tag, true];
            });

            if ($fresh) {
                $this->scans->handle($linked->fresh(), TagScanEvent::ActivationCompleted, $source, $user, null, true);
            }

            return $linked->fresh(['linkedStory', 'linkedAthlete']) ?? $linked;
        });
    }

    /**
     * The shared claim: state checks, Mi equipo unit and the lifecycle
     * transition to `activated`. Caller holds the lock + transaction.
     *
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $properties
     */
    private function claim(LegacyTag $tag, User $user, int $athleteId, TagAccessSource $source, LegacyTagEventType $event, array $extra = [], array $properties = []): void
    {
        match ($tag->status) {
            LegacyTagStatus::Disabled => throw new TagNotActivatableException('disabled'),
            LegacyTagStatus::Replaced => throw new TagNotActivatableException('replaced'),
            LegacyTagStatus::Returned => throw new TagNotActivatableException('returned'),
            LegacyTagStatus::Lost, LegacyTagStatus::Stolen => throw new TagNotActivatableException($tag->status->value),
            LegacyTagStatus::InStock => $this->inferFieldSale($tag, $user),
            LegacyTagStatus::Sold, LegacyTagStatus::Delivered => null,
            default => throw new TagNotActivatableException('not_sold'),
        };

        $tag->loadMissing('productVariant');

        $owned = AthleteOwnedProduct::create([
            'uuid' => (string) Str::uuid(),
            'athlete_id' => $athleteId,
            'order_item_id' => $tag->order_item_id,
            'product_id' => $tag->productVariant->product_id,
            'product_variant_id' => $tag->product_variant_id,
            'serial_code' => $tag->serial,
            'status' => AthleteOwnedProductStatus::Active,
            'acquired_at' => $tag->sold_at ?? now(),
            'activated_at' => now(),
            'metadata' => ['source' => 'legacy_tag', 'legacy_tag_uuid' => $tag->uuid],
        ]);

        $this->lifecycle->transition($tag, $event, LegacyTagStatus::Activated, [
            'owner_athlete_id' => $athleteId,
            'athlete_owned_product_id' => $owned->id,
            'activated_at' => now(),
            'delivered_at' => $tag->delivered_at ?? now(),
            ...$extra,
        ], $user, null, ['source' => $source->value, ...$properties]);
    }

    /** @return array<string, mixed> */
    private function linkAttributes(TagLinkTarget $target): array
    {
        return [
            ...$target->tagAttributes(),
            'holder_name' => $target->holderName,
            'linked_at' => now(),
            'link_locked' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function linkProperties(TagLinkTarget $target, TagAccessSource $source): array
    {
        return array_filter([
            'mode' => $target->mode,
            'story' => $target->story?->public_id,
            'athlete_id' => $target->athlete?->id,
            'invite' => $target->invite?->uuid,
            'holder_name' => $target->holderName,
        ], fn ($v) => $v !== null);
    }

    /** A card cannot point at the memory it is itself the primary card of. */
    private function assertNotSelf(LegacyTag $tag, TagLinkTarget $target): void
    {
        if ($target->story !== null && $target->story->legacy_tag_id === $tag->id) {
            throw TagActivationException::linkLocked();
        }
    }

    /** One use of the invite, under its row lock (max_uses is never exceeded). */
    private function consumeInvite(TagLinkTarget $target): void
    {
        if ($target->invite === null) {
            return;
        }

        /** @var LegacyLinkInvite $invite */
        $invite = LegacyLinkInvite::query()->lockForUpdate()->findOrFail($target->invite->id);

        if ($invite->state() !== LegacyLinkInvite::STATE_ACTIVE) {
            throw TagActivationException::inviteExpired($invite->state());
        }

        $invite->increment('uses');
    }

    /**
     * Sold at an ally/event/stand but never registered: the activation is
     * the proof of sale. Recorded as a sale (flagged) so the partner can be
     * reconciled; warehouse / transit stock never activates.
     */
    private function inferFieldSale(LegacyTag $tag, User $user): void
    {
        $tag->loadMissing('location', 'productVariant.product');
        $location = $tag->location;

        if ($location === null || ! $location->isFieldLocation() || ! config('legacy.tags.activate_unreported_field_sales', true)) {
            throw new TagNotActivatableException('not_sold');
        }

        $this->inventory->sellDirect($tag->productVariant, $location, 1, LegacyTag::class, $tag->id, null, 'unreported_sale');

        $this->lifecycle->transition($tag, LegacyTagEventType::Sold, LegacyTagStatus::Delivered, [
            'sales_channel' => RecordInPersonSale::channelFor($location),
            'ally_id' => $location->ally_id,
            'sold_at' => now(),
            'delivered_at' => now(),
            'metadata' => [...($tag->metadata ?? []), 'unreported_sale' => true],
        ], $user, 'Venta inferida por activación (no registrada en punto de venta)', ['unreported_sale' => true]);
    }

    private function createStory(LegacyTag $tag, int $athleteId): LegacyStory
    {
        $tag->loadMissing('productVariant.product.collection');

        return LegacyStory::create([
            'uuid' => (string) Str::uuid(),
            'public_id' => self::newPublicId(),
            'athlete_id' => $athleteId,
            'legacy_tag_id' => $tag->id,
            'title' => $tag->productVariant->product->collection?->name,
            'visibility' => StoryVisibility::Unlisted,
        ]);
    }

    public static function newPublicId(): string
    {
        do {
            $id = Str::lower(Str::random(10));
        } while (LegacyStory::withTrashed()->where('public_id', $id)->exists());

        return $id;
    }
}
