<?php

namespace App\Models;

use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentStatus;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\SalesChannel;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * `status` is the commercial lifecycle (pending/confirmed/cancelled/
 * completed) — deliberately separate from `payment_status` and
 * `fulfillment_status`, never inferred from one another (brief §61-§63).
 */
#[Fillable([
    'uuid', 'order_number', 'user_id', 'athlete_id', 'event_edition_id',
    'status', 'payment_status', 'fulfillment_status',
    'subtotal_minor', 'discount_minor', 'tax_minor', 'shipping_minor', 'total_minor', 'currency',
    'coupon_id', 'coupon_code', 'coupon_name',
    'customer_snapshot', 'confirmed_at', 'cancelled_at', 'completed_at',
    'sales_channel', 'ally_id', 'inventory_location_id', 'seller_user_id', 'delivery_method', 'shipping_address',
    'carrier', 'tracking_number', 'shipped_at', 'delivered_at', 'notes', 'sale_started_at',
    'stripe_invoice_id', 'invoice_url', 'invoice_pdf_url', 'receipt_url',
    'invoice_requested', 'billing_details', 'cfdi_status', 'cfdi_uuid', 'cfdi_pdf_path', 'cfdi_xml_path', 'cfdi_issued_at',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, LogsActivity;

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_status' => OrderPaymentStatus::class,
            'fulfillment_status' => FulfillmentStatus::class,
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'shipping_minor' => 'integer',
            'total_minor' => 'integer',
            'customer_snapshot' => 'array',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'sales_channel' => SalesChannel::class,
            'delivery_method' => DeliveryMethod::class,
            'shipping_address' => 'array',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'sale_started_at' => 'datetime',
            'invoice_requested' => 'boolean',
            'billing_details' => 'array',
            'cfdi_issued_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Athlete, $this> */
    public function athlete(): BelongsTo
    {
        return $this->belongsTo(Athlete::class);
    }

    /** @return BelongsTo<EventEdition, $this> */
    public function eventEdition(): BelongsTo
    {
        return $this->belongsTo(EventEdition::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The most recent online/manual attempt — what "payment state" means to
     * a client (processing / declined / paid) beyond the Order snapshot.
     *
     * @return HasOne<Payment, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /** @return BelongsTo<Ally, $this> */
    public function ally(): BelongsTo
    {
        return $this->belongsTo(Ally::class);
    }

    /** @return BelongsTo<InventoryLocation, $this> */
    public function inventoryLocation(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    /**
     * Physical units delivered with this order.
     *
     * @return HasMany<LegacyTag, $this>
     */
    public function legacyTags(): HasMany
    {
        return $this->hasMany(LegacyTag::class);
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }
}
