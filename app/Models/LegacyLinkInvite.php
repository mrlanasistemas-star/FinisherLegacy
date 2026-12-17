<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * "Encadena tu tarjeta a mi medalla" — a story owner invites someone who
 * bought their OWN card to chain it to the owner's memory (or profile)
 * (docs/NFC.md §Tarjetas encadenadas). The 40-char token is the capability:
 * `/encadenar/{token}` on the web, `GET /api/v1/link-invites/{token}` in
 * the app. Revocable, expires, limited uses (consumed at confirm only).
 *
 * @property int $id
 * @property string $uuid
 * @property string $token
 * @property int|null $legacy_story_id
 * @property int|null $athlete_id
 * @property int $created_by
 * @property string|null $holder_name
 * @property int $max_uses
 * @property int $uses
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property-read LegacyStory|null $story
 * @property-read Athlete|null $athlete
 * @property-read User|null $creator
 */
#[Fillable([
    'uuid', 'token', 'legacy_story_id', 'athlete_id', 'created_by', 'holder_name', 'max_uses', 'uses',
    'expires_at', 'revoked_at',
])]
class LegacyLinkInvite extends Model
{
    public const string STATE_ACTIVE = 'active';

    public const string STATE_EXPIRED = 'expired';

    public const string STATE_USED = 'used';

    public const string STATE_REVOKED = 'revoked';

    protected function casts(): array
    {
        return [
            'max_uses' => 'integer',
            'uses' => 'integer',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LegacyStory, $this> */
    public function story(): BelongsTo
    {
        return $this->belongsTo(LegacyStory::class, 'legacy_story_id');
    }

    /** @return BelongsTo<Athlete, $this> */
    public function athlete(): BelongsTo
    {
        return $this->belongsTo(Athlete::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => self::STATE_REVOKED,
            $this->expires_at !== null && $this->expires_at->isPast() => self::STATE_EXPIRED,
            $this->uses >= $this->max_uses => self::STATE_USED,
            default => self::STATE_ACTIVE,
        };
    }

    public function isUsable(): bool
    {
        return $this->state() === self::STATE_ACTIVE
            && ($this->legacy_story_id === null || ($this->story !== null && ! $this->story->trashed()));
    }

    /** Absolute web URL people receive (WhatsApp, copy link). */
    public function url(): string
    {
        return route('link-invite.show', $this->token);
    }
}
