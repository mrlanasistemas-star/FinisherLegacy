<?php

namespace App\Actions\LegacyTags;

use App\Enums\AthleteOwnedProductStatus;
use App\Enums\LegacyTagEventType;
use App\Enums\LegacyTagStatus;
use App\Models\InventoryLocation;
use App\Models\LegacyTag;
use App\Models\User;
use App\Services\Commerce\InventoryService;
use App\Services\LegacyTags\TagLifecycle;
use App\Support\LegacyTags\TagLinkTarget;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Staff-only support operations on one unit — every one locked, audited
 * (activity_log) and written to the unit history:
 *
 *   replace  — defective/lost piece: a new in-stock unit inherits owner and
 *              story; the old one becomes `replaced` (keeps its history).
 *   return   — refund/return: ownership revoked, story detached (never
 *              deleted); optionally back to stock at a location.
 *   disable / enable — revoked / destroyed.
 *   reportMissing / recover — owner reported it lost or stolen: the unit
 *              keeps owner and story but cannot be activated, re-bound or
 *              re-written until staff recovers it (manual-activacion-nfc.md).
 *   revokeOwnership — wrong claim resolved by support: back to `delivered`.
 *   relink / unlink — the only way to change a chained card once it is
 *              locked (docs/NFC.md §Tarjetas encadenadas), always with a reason.
 */
class ManageTag
{
    public function __construct(
        private readonly TagLifecycle $lifecycle,
        private readonly InventoryService $inventory,
    ) {}

    public function replace(LegacyTag $old, LegacyTag $new, User $actor, string $reason): LegacyTag
    {
        return DB::transaction(function () use ($old, $new, $actor, $reason) {
            /** @var LegacyTag $old */
            $old = LegacyTag::query()->lockForUpdate()->findOrFail($old->id);
            /** @var LegacyTag $new */
            $new = LegacyTag::query()->lockForUpdate()->findOrFail($new->id);

            if ($old->status->isTerminal()) {
                throw new InvalidArgumentException('Esta pieza ya fue reemplazada o desactivada.');
            }

            if ($new->status !== LegacyTagStatus::InStock) {
                throw new InvalidArgumentException("La pieza de reemplazo {$new->serial} no está en inventario.");
            }

            $new->loadMissing('productVariant.product', 'location');

            if ($new->location !== null) {
                $this->inventory->sellDirect($new->productVariant, $new->location, 1, LegacyTag::class, $old->id, $actor, 'replacement');
            }

            $wasActivated = $old->status === LegacyTagStatus::Activated;

            $this->lifecycle->transition($new, LegacyTagEventType::Sold, $wasActivated ? LegacyTagStatus::Activated : LegacyTagStatus::Delivered, [
                'replaces_tag_id' => $old->id,
                'order_id' => $old->order_id,
                'order_item_id' => $old->order_item_id,
                'sales_channel' => $old->sales_channel,
                'ally_id' => $old->ally_id,
                'owner_athlete_id' => $old->owner_athlete_id,
                'athlete_owned_product_id' => $old->athlete_owned_product_id,
                'sold_at' => $old->sold_at ?? now(),
                'delivered_at' => now(),
                'activated_at' => $wasActivated ? now() : null,
                // A chained card's replacement opens the same memory / person.
                'linked_story_id' => $old->linked_story_id,
                'linked_athlete_id' => $old->linked_athlete_id,
                'holder_name' => $old->holder_name,
                'linked_at' => $old->linked_at,
                'link_locked' => $old->link_locked,
            ], $actor, "Reemplazo de {$old->serial}: {$reason}", ['replaces' => $old->serial]);

            $this->lifecycle->transition($old, LegacyTagEventType::Replaced, LegacyTagStatus::Replaced, [
                'disabled_reason' => $reason,
            ], $actor, "Reemplazado por {$new->serial}", ['replacement' => $new->serial]);

            // The story follows the athlete's object, not the broken chip.
            $old->story()->update(['legacy_tag_id' => $new->id]);

            activity()->causedBy($actor)->performedOn($old)
                ->withProperties(['old' => $old->serial, 'new' => $new->serial, 'reason' => $reason])
                ->log('tags.replaced');

            return $new->fresh();
        });
    }

    public function return(LegacyTag $tag, User $actor, string $reason, ?InventoryLocation $restockAt = null): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $reason, $restockAt) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if (! $tag->status->isSold()) {
                throw new InvalidArgumentException('Solo una pieza vendida puede devolverse.');
            }

            $this->detachOwner($tag);

            $this->lifecycle->transition($tag, LegacyTagEventType::Returned, LegacyTagStatus::Returned, [
                'owner_athlete_id' => null,
                'athlete_owned_product_id' => null,
            ], $actor, $reason);

            if ($restockAt !== null) {
                $tag->loadMissing('productVariant.product');
                $this->inventory->returnStock($tag->productVariant, $restockAt, 1, LegacyTag::class, $tag->id, $actor, $reason);

                $this->lifecycle->transition($tag, LegacyTagEventType::Restocked, LegacyTagStatus::InStock, [
                    'inventory_location_id' => $restockAt->id,
                    'order_id' => null,
                    'order_item_id' => null,
                    'sales_channel' => null,
                    'ally_id' => null,
                    'sold_at' => null,
                    'delivered_at' => null,
                    'activated_at' => null,
                ], $actor);
            }

            activity()->causedBy($actor)->performedOn($tag)
                ->withProperties(['serial' => $tag->serial, 'reason' => $reason, 'restocked' => $restockAt?->slug])
                ->log('tags.returned');

            return $tag->fresh();
        });
    }

    public function revokeOwnership(LegacyTag $tag, User $actor, string $reason): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $reason) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if ($tag->status !== LegacyTagStatus::Activated) {
                throw new InvalidArgumentException('La pieza no está activada.');
            }

            $this->detachOwner($tag);

            $this->lifecycle->transition($tag, LegacyTagEventType::OwnershipRevoked, LegacyTagStatus::Delivered, [
                'owner_athlete_id' => null,
                'athlete_owned_product_id' => null,
                'activated_at' => null,
            ], $actor, $reason);

            activity()->causedBy($actor)->performedOn($tag)->withProperties(['serial' => $tag->serial, 'reason' => $reason])->log('tags.ownership_revoked');

            return $tag->fresh();
        });
    }

    public function disable(LegacyTag $tag, User $actor, string $reason): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $reason) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if ($tag->status === LegacyTagStatus::Disabled) {
                return $tag;
            }

            if ($tag->status->isSellable()) {
                $tag->loadMissing('productVariant.product', 'location');

                if ($tag->location !== null) {
                    $this->inventory->adjust($tag->productVariant, $tag->location, -1, "Pieza {$tag->serial} desactivada: {$reason}", $actor, 'damage');
                }
            }

            $this->lifecycle->transition($tag, LegacyTagEventType::Disabled, LegacyTagStatus::Disabled, [
                'disabled_reason' => $reason,
                'metadata' => [...($tag->metadata ?? []), 'status_before_disable' => $tag->status->value],
            ], $actor, $reason);

            activity()->causedBy($actor)->performedOn($tag)->withProperties(['serial' => $tag->serial, 'reason' => $reason])->log('tags.disabled');

            return $tag->fresh();
        });
    }

    public function enable(LegacyTag $tag, User $actor): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if ($tag->status !== LegacyTagStatus::Disabled) {
                return $tag;
            }

            $previous = LegacyTagStatus::tryFrom((string) ($tag->metadata['status_before_disable'] ?? '')) ?? LegacyTagStatus::Delivered;

            if ($previous->isSellable()) {
                $tag->loadMissing('productVariant.product', 'location');

                if ($tag->location !== null) {
                    $this->inventory->adjust($tag->productVariant, $tag->location, 1, "Pieza {$tag->serial} reactivada", $actor, 'correction');
                }
            }

            $this->lifecycle->transition($tag, LegacyTagEventType::Enabled, $previous, ['disabled_reason' => null], $actor);

            activity()->causedBy($actor)->performedOn($tag)->withProperties(['serial' => $tag->serial])->log('tags.enabled');

            return $tag->fresh();
        });
    }

    public function reportMissing(LegacyTag $tag, User $actor, bool $stolen, string $reason): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $stolen, $reason) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);
            $to = $stolen ? LegacyTagStatus::Stolen : LegacyTagStatus::Lost;

            if ($tag->status === $to) {
                return $tag;
            }

            if (! $tag->status->isSold()) {
                throw new InvalidArgumentException('Solo una pieza en manos de un cliente puede reportarse extraviada o robada.');
            }

            $this->lifecycle->transition($tag, LegacyTagEventType::ReportedMissing, $to, [
                'metadata' => [...($tag->metadata ?? []), 'status_before_missing' => $tag->status->value],
            ], $actor, $reason, ['stolen' => $stolen]);

            activity()->causedBy($actor)->performedOn($tag)
                ->withProperties(['serial' => $tag->serial, 'reason' => $reason, 'stolen' => $stolen])
                ->log('tags.reported_missing');

            return $tag->fresh();
        });
    }

    public function recover(LegacyTag $tag, User $actor, ?string $notes = null): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $notes) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if (! $tag->status->isMissing()) {
                return $tag;
            }

            $previous = LegacyTagStatus::tryFrom((string) ($tag->metadata['status_before_missing'] ?? ''))
                ?? ($tag->owner_athlete_id !== null ? LegacyTagStatus::Activated : LegacyTagStatus::Delivered);

            $this->lifecycle->transition($tag, LegacyTagEventType::Recovered, $previous, [], $actor, $notes);

            activity()->causedBy($actor)->performedOn($tag)->withProperties(['serial' => $tag->serial])->log('tags.recovered');

            return $tag->fresh();
        });
    }

    private function detachOwner(LegacyTag $tag): void
    {
        if ($tag->athlete_owned_product_id !== null) {
            $tag->ownedProduct()->update(['status' => AthleteOwnedProductStatus::Revoked]);
        }

        // The memory stays the athlete's (never deleted) — it just no longer opens from this piece.
        $tag->story()->update(['legacy_tag_id' => null]);

        // A chained card stops opening the memory it pointed at; the next
        // owner chooses again.
        $tag->fill(['linked_story_id' => null, 'linked_athlete_id' => null, 'linked_at' => null, 'link_locked' => false]);
    }

    /**
     * Staff moves a card to another memory or person (support case: wrong
     * medal chosen, family change). Allowed on a chained card or an
     * activated card without its own memory. Audited with the reason.
     */
    public function relink(LegacyTag $tag, User $actor, TagLinkTarget $target, string $reason): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $target, $reason) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if ($tag->status !== LegacyTagStatus::Activated || $tag->isCheerCard()) {
                throw new InvalidArgumentException('Solo una pieza activada (no Tarjeta de ánimo) puede encadenarse.');
            }

            if ($tag->story()->exists()) {
                throw new InvalidArgumentException('Esta pieza tiene su propio recuerdo; no puede encadenarse a otro.');
            }

            if ($target->story !== null && $target->story->legacy_tag_id === $tag->id) {
                throw new InvalidArgumentException('Una pieza no puede encadenarse a su propio recuerdo.');
            }

            $from = ['story' => $tag->linkedStory?->public_id, 'athlete_id' => $tag->linked_athlete_id];

            $this->lifecycle->transition($tag, $tag->isLinked() ? LegacyTagEventType::Relinked : LegacyTagEventType::Linked, null, [
                ...$target->tagAttributes(),
                'holder_name' => $target->holderName ?? $tag->holder_name,
                'linked_at' => now(),
                'link_locked' => true,
            ], $actor, $reason, ['from' => $from, 'to' => ['story' => $target->story?->public_id, 'athlete_id' => $target->athlete?->id]]);

            activity()->causedBy($actor)->performedOn($tag)
                ->withProperties(['serial' => $tag->serial, 'reason' => $reason, 'from' => $from, 'to' => $target->story?->public_id ?? $target->athlete?->id])
                ->log('tags.relinked');

            return $tag->fresh();
        });
    }

    /** Staff releases a chained card: its owner can give it its own memory (or chain it again). */
    public function unlink(LegacyTag $tag, User $actor, string $reason): LegacyTag
    {
        return DB::transaction(function () use ($tag, $actor, $reason) {
            /** @var LegacyTag $tag */
            $tag = LegacyTag::query()->lockForUpdate()->findOrFail($tag->id);

            if (! $tag->isLinked()) {
                throw new InvalidArgumentException('Esta pieza no está encadenada.');
            }

            $from = ['story' => $tag->linkedStory?->public_id, 'athlete_id' => $tag->linked_athlete_id];

            $this->lifecycle->transition($tag, LegacyTagEventType::Unlinked, null, [
                'linked_story_id' => null,
                'linked_athlete_id' => null,
                'linked_at' => null,
                'link_locked' => false,
            ], $actor, $reason, ['from' => $from]);

            activity()->causedBy($actor)->performedOn($tag)
                ->withProperties(['serial' => $tag->serial, 'reason' => $reason, 'from' => $from])
                ->log('tags.unlinked');

            return $tag->fresh();
        });
    }
}
