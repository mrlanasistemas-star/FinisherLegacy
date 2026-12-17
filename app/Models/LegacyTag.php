<?php

namespace App\Models;

use App\Enums\LegacyTagPurpose;
use App\Enums\LegacyTagStatus;
use App\Enums\SalesChannel;
use App\Support\LegacyTags\TagCode;
use Database\Factories\LegacyTagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One physical Finisher Legacy Tag (docs/architecture/commerce-os.md §Tag).
 *
 * Traceable end to end: lot → location → order/channel → delivery →
 * activation → athlete → story. `public_code` is what the NFC chip carries
 * (/t/{code}) and what a person can type at /activar; one tag, one story.
 * Status changes only through App\Actions\LegacyTags\* (each writes a
 * legacy_tag_events row) — never by assigning `status` in a controller.
 *
 * `purpose = cheer` makes the unit a Tarjeta de ánimo NFC: no story, and
 * `/t/{code}` opens the bound cheer link (`cheer_link_id`) instead
 * (App\Actions\Training\BindCheerCard, docs/renovacion/tarjeta-animo.md).
 *
 * @property LegacyTagPurpose $purpose
 * @property int|null $cheer_link_id
 * @property Carbon|null $cheer_bound_at
 * @property-read CheerLink|null $cheerLink
 *
 * Varias tarjetas para la misma medalla (docs/NFC.md §Tarjetas encadenadas):
 * an activated card can be *linked* instead of getting its own story —
 * `linked_story_id` (opens that memory) or `linked_athlete_id` (opens that
 * person's public profile). Permanent once confirmed (`link_locked`);
 * only staff re-links (ManageTag::relink / unlink).
 * @property int|null $linked_story_id
 * @property int|null $linked_athlete_id
 * @property string|null $holder_name
 * @property Carbon|null $linked_at
 * @property bool $link_locked
 * @property-read LegacyStory|null $linkedStory
 * @property-read Athlete|null $linkedAthlete
 */
#[Fillable([
    'uuid', 'serial', 'public_code', 'product_variant_id', 'inventory_lot_id', 'inventory_location_id', 'nfc_tag_id',
    'nfc_uid_hash', 'status', 'sales_channel', 'ally_id', 'order_id', 'order_item_id', 'owner_athlete_id',
    'athlete_owned_product_id', 'replaces_tag_id', 'received_at', 'sold_at', 'delivered_at', 'activated_at',
    'first_opened_at', 'last_opened_at', 'open_count', 'disabled_reason', 'notes', 'metadata',
    'purpose', 'cheer_link_id', 'cheer_bound_at',
    'linked_story_id', 'linked_athlete_id', 'holder_name', 'linked_at', 'link_locked',
])]
#[Hidden(['nfc_uid_hash', 'activation_code_hash'])]
class LegacyTag extends Model
{
    /** @use HasFactory<LegacyTagFactory> */
    use HasFactory, LogsActivity;

    protected function casts(): array
    {
        return [
            'status' => LegacyTagStatus::class,
            'purpose' => LegacyTagPurpose::class,
            'cheer_bound_at' => 'datetime',
            'linked_at' => 'datetime',
            'link_locked' => 'boolean',
            'sales_channel' => SalesChannel::class,
            'received_at' => 'datetime',
            'sold_at' => 'datetime',
            'delivered_at' => 'datetime',
            'activated_at' => 'datetime',
            'first_opened_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'open_count' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    /** @return BelongsTo<InventoryLot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class, 'inventory_lot_id');
    }

    /** @return BelongsTo<InventoryLocation, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'inventory_location_id');
    }

    /** @return BelongsTo<NfcTag, $this> */
    public function nfcTag(): BelongsTo
    {
        return $this->belongsTo(NfcTag::class);
    }

    /** @return BelongsTo<Ally, $this> */
    public function ally(): BelongsTo
    {
        return $this->belongsTo(Ally::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<OrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /** @return BelongsTo<Athlete, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Athlete::class, 'owner_athlete_id');
    }

    /** @return BelongsTo<AthleteOwnedProduct, $this> */
    public function ownedProduct(): BelongsTo
    {
        return $this->belongsTo(AthleteOwnedProduct::class, 'athlete_owned_product_id');
    }

    /** @return BelongsTo<LegacyTag, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_tag_id');
    }

    /** @return HasOne<LegacyTag, $this> */
    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_tag_id');
    }

    /** @return HasOne<LegacyStory, $this> */
    public function story(): HasOne
    {
        return $this->hasOne(LegacyStory::class);
    }

    /** @return HasMany<LegacyTagEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(LegacyTagEvent::class)->orderByDesc('id');
    }

    /** @return HasMany<LegacyTagScan, $this> */
    public function scans(): HasMany
    {
        return $this->hasMany(LegacyTagScan::class);
    }

    /** @return HasMany<SupportCase, $this> */
    public function supportCases(): HasMany
    {
        return $this->hasMany(SupportCase::class);
    }

    /** @return HasMany<LegacyTagActivationIntent, $this> */
    public function activationIntents(): HasMany
    {
        return $this->hasMany(LegacyTagActivationIntent::class);
    }

    /** @return BelongsTo<CheerLink, $this> */
    public function cheerLink(): BelongsTo
    {
        return $this->belongsTo(CheerLink::class);
    }

    /** @return BelongsTo<LegacyStory, $this> */
    public function linkedStory(): BelongsTo
    {
        return $this->belongsTo(LegacyStory::class, 'linked_story_id');
    }

    /** @return BelongsTo<Athlete, $this> */
    public function linkedAthlete(): BelongsTo
    {
        return $this->belongsTo(Athlete::class, 'linked_athlete_id');
    }

    /** Chained to another memory or to a person instead of having its own story. */
    public function isLinked(): bool
    {
        return $this->linked_story_id !== null || $this->linked_athlete_id !== null;
    }

    /** The memory a tap on this card opens: its own story, or the one it is linked to. */
    public function openStory(): ?LegacyStory
    {
        if ($this->linked_athlete_id !== null) {
            return null;
        }

        return $this->linked_story_id !== null ? $this->linkedStory : $this->story;
    }

    /**
     * Public username of the person a profile-linked card opens, or null.
     */
    public function linkedProfileUsername(): ?string
    {
        if ($this->linked_athlete_id === null) {
            return null;
        }

        $this->loadMissing('linkedAthlete.user.athleteProfile');

        return $this->linkedAthlete?->user?->athleteProfile?->username;
    }

    /**
     * `link` of GET /api/v1/tags/{code} and the activation confirm
     * (docs/api/v1.md §Tarjetas encadenadas). Null when not linked.
     *
     * @return array{type: string, story_public_id: ?string, athlete_slug: ?string, profile_url: ?string, holder_name: ?string, linked_at: ?string, locked: bool}|null
     */
    public function linkPayload(): ?array
    {
        if (! $this->isLinked()) {
            return null;
        }

        $username = $this->linkedProfileUsername();

        return [
            'type' => $this->linked_athlete_id !== null ? 'athlete' : 'story',
            'story_public_id' => $this->linked_story_id !== null ? $this->linkedStory?->public_id : null,
            'athlete_slug' => $username,
            'profile_url' => $username !== null ? route('profile.public', $username) : null,
            'holder_name' => $this->holder_name,
            'linked_at' => $this->linked_at?->toIso8601String(),
            'locked' => (bool) $this->link_locked,
        ];
    }

    /** A Tarjeta de ánimo NFC (opens a cheer link, never a story). */
    public function isCheerCard(): bool
    {
        return $this->purpose === LegacyTagPurpose::Cheer;
    }

    /** Short, permanent URL written to the NFC chip. */
    public function nfcUrl(): string
    {
        return route('tag.open', $this->public_code);
    }

    /**
     * The exact URL a customer's phone writes on a blank chip during
     * self-activation — always on the official domain
     * (config('legacy_tags.public_base_url')), never derived from input.
     */
    public function activationWriteUrl(): string
    {
        return rtrim((string) config('legacy_tags.public_base_url', 'https://finisherlegacy.com'), '/').'/t/'.$this->public_code;
    }

    /** Human form printed on the tag/packaging: XXXX-XXXX-XXXX. */
    public function displayCode(): string
    {
        return TagCode::format($this->public_code);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'inventory_location_id', 'owner_athlete_id', 'order_id', 'disabled_reason', 'linked_story_id', 'linked_athlete_id', 'holder_name'])
            ->logOnlyDirty();
    }
}
