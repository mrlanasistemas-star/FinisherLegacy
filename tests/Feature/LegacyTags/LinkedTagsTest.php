<?php

use App\Actions\LegacyTags\GenerateActivationCodes;
use App\Enums\LegacyTagEventType;
use App\Enums\LegacyTagStatus;
use App\Enums\StoryVisibility;
use App\Enums\TagScanEvent;
use App\Models\AthleteOwnedProduct;
use App\Models\AthleteProfile;
use App\Models\LegacyLinkInvite;
use App\Models\LegacyStory;
use App\Models\LegacyTag;
use App\Models\LegacyTagEvent;
use App\Models\LegacyTagScan;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/story-helpers.php';

/*
| Varias tarjetas para la misma medalla (docs/NFC.md §Tarjetas encadenadas).
*/

beforeEach(function () {
    Storage::fake('local');
    config(['legacy_tags.public_base_url' => 'https://finisherlegacy.com']);
});

/** @return array{0: LegacyTag, 1: string} */
function linkTagWithCode(): array
{
    $tag = deliveredTag();
    $code = app(GenerateActivationCodes::class)->handle([$tag])[0]['code'];

    return [$tag->fresh(), GenerateActivationCodes::format($code)];
}

test('the owner chains a second card to their own medal: no new story, owner of the card, locked', function () {
    [$story, $owner] = ownedStory();
    $card = deliveredTag();
    $storiesBefore = LegacyStory::query()->count();

    $this->actingAs($owner)
        ->post(route('activate.store', $card->public_code), [
            'mode' => 'link_story',
            'story_public_id' => $story->public_id,
            'holder_name' => '  Papá  ',
        ])
        ->assertRedirect(route('activate.show', $card->public_code));

    $card->refresh();

    expect($card->status)->toBe(LegacyTagStatus::Activated)
        ->and($card->linked_story_id)->toBe($story->id)
        ->and($card->holder_name)->toBe('Papá')
        ->and($card->link_locked)->toBeTrue()
        ->and($card->linked_at)->not->toBeNull()
        ->and($card->owner_athlete_id)->toBe($story->athlete_id)
        ->and(AthleteOwnedProduct::query()->whereKey($card->athlete_owned_product_id)->exists())->toBeTrue()
        // No story created → no story quota consumed.
        ->and(LegacyStory::query()->count())->toBe($storiesBefore)
        ->and(LegacyStory::query()->where('legacy_tag_id', $card->id)->exists())->toBeFalse()
        ->and(LegacyTagEvent::query()->where('legacy_tag_id', $card->id)->where('type', LegacyTagEventType::Linked->value)->count())->toBe(1);

    $this->actingAs($owner)->get(route('activate.show', $card->public_code))
        ->assertInertia(fn (Assert $page) => $page
            ->component('activate/Show')
            ->where('state', 'mine')
            ->where('linked.type', 'story')
            ->where('linked.title', 'Mi medio maratón')
            ->where('linked.holder_name', 'Papá'));
});

test('re-activating is idempotent; a different target is refused because the link is permanent', function () {
    [$story, $owner] = ownedStory();
    [$other] = ownedStory(owner: $owner);
    $card = deliveredTag();
    $body = ['mode' => 'link_story', 'story_public_id' => $story->public_id, 'holder_name' => 'Tío Juan'];

    $this->actingAs($owner)->post(route('activate.store', $card->public_code), $body)->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('activate.store', $card->public_code), $body)->assertRedirect();
    $this->actingAs($owner)->post(route('activate.store', $card->public_code), ['mode' => 'new'])->assertRedirect();

    expect($card->fresh()->linked_story_id)->toBe($story->id)
        ->and(LegacyStory::query()->where('legacy_tag_id', $card->id)->exists())->toBeFalse()
        ->and(AthleteOwnedProduct::query()->where('serial_code', $card->serial)->count())->toBe(1);

    $this->actingAs($owner)
        ->post(route('activate.store', $card->public_code), ['mode' => 'link_story', 'story_public_id' => $other->public_id])
        ->assertRedirect(route('activate.show', $card->public_code));

    expect($card->fresh()->linked_story_id)->toBe($story->id);

    // The app gets the stable code.
    Sanctum::actingAs($owner);
    $this->postJson('/api/v1/tags/activation/start', [
        'platform' => 'android', 'tag_code' => $card->public_code, 'mode' => 'link_story', 'story_public_id' => $other->public_id,
    ])->assertStatus(409)->assertJsonPath('code', 'TAG_LINK_LOCKED');
});

test('another person tapping a chained card opens the memory, counted on the tapped card, with the holder chip', function () {
    [$story, $owner, $primary] = ownedStory(StoryVisibility::Unlisted);
    $card = deliveredTag();
    $this->actingAs($owner)->post(route('activate.store', $card->public_code), [
        'mode' => 'link_story', 'story_public_id' => $story->public_id, 'holder_name' => 'Papá',
    ]);
    auth()->logout();

    $visitor = User::factory()->create();

    $this->actingAs($visitor)->get(route('tag.open', $card->public_code))
        ->assertRedirect(route('legacy.story.show', $story->public_id));

    $this->actingAs($visitor)->get(route('legacy.story.show', $story->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('legacy/Story')
            ->where('mode', 'visitor')
            ->where('tappedHolder', 'Papá')
            ->where('linkedCards', []));

    expect(LegacyTagScan::query()->where('legacy_tag_id', $card->id)->where('event', TagScanEvent::TagOpened->value)->count())->toBe(1)
        ->and(LegacyTagScan::query()->where('legacy_tag_id', $card->id)->where('event', TagScanEvent::LegacyViewed->value)->count())->toBe(1);

    // /activar/{code} for someone else's chained card never says "ya activado".
    $this->actingAs($visitor)->get(route('activate.show', $card->public_code))
        ->assertRedirect(route('tag.open', $card->public_code));

    // A private memory follows the same rule as its primary card.
    $story->forceFill(['visibility' => StoryVisibility::Private])->save();
    $this->actingAs($visitor)->get(route('tag.open', $card->public_code))
        ->assertInertia(fn (Assert $page) => $page->component('legacy/Private'));

    // The owner sees every chained card.
    $this->actingAs($owner)->get(route('legacy.story.show', $story->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->has('linkedCards', 1)
            ->where('linkedCards.0.holder_name', 'Papá')
            ->where('linkedCards.0.serial_masked', '••••-••••-'.substr($card->public_code, -4)));
});

test('invite flow: the owner invites, someone else chains their own card through the NFC activation', function () {
    [$story, $owner] = ownedStory();
    Sanctum::actingAs($owner);

    $invite = $this->postJson("/api/v1/stories/{$story->public_id}/link-invites", ['holder_name' => 'Tío Juan'])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['token', 'url', 'expires_at', 'uses', 'max_uses', 'state']])
        ->json('data');

    expect($invite['url'])->toBe(route('link-invite.show', $invite['token']));

    $this->getJson("/api/v1/link-invites/{$invite['token']}")
        ->assertOk()
        ->assertJsonPath('data.valid', true)
        ->assertJsonPath('data.story_title', 'Mi medio maratón')
        ->assertJsonPath('data.holder_name', 'Tío Juan');

    [$card, $code] = linkTagWithCode();
    $uncle = User::factory()->create();
    Sanctum::actingAs($uncle);

    $start = $this->postJson('/api/v1/tags/activation/start', [
        'platform' => 'ios', 'activation_code' => $code, 'mode' => 'link_invite', 'invite_token' => $invite['token'],
    ])->assertOk()
        ->assertJsonPath('data.mode', 'link_invite')
        ->assertJsonPath('data.link_target.story_public_id', $story->public_id)
        ->assertJsonPath('data.link_target.holder_name', 'Tío Juan');

    $confirm = $this->postJson('/api/v1/tags/activation/'.$start->json('data.intent_id').'/confirm', [
        'written_url' => 'https://finisherlegacy.com/t/'.$card->public_code,
    ])->assertOk()
        ->assertJsonPath('data.mode', 'link')
        ->assertJsonPath('data.story_public_id', $story->public_id)
        ->assertJsonPath('data.story.edit_url', null)
        ->assertJsonPath('data.link.type', 'story')
        ->assertJsonPath('data.link.story_public_id', $story->public_id)
        ->assertJsonPath('data.link.holder_name', 'Tío Juan')
        ->assertJsonPath('data.link.locked', true);

    $card->refresh();
    expect($card->linked_story_id)->toBe($story->id)
        ->and($card->owner_athlete_id)->toBe($uncle->athlete()->value('id'))
        ->and(LegacyLinkInvite::query()->where('token', $invite['token'])->value('uses'))->toBe(1)
        ->and($confirm->json('data.link.athlete_slug'))->toBeNull();

    // Single use: a second card cannot use it.
    [, $code2] = linkTagWithCode();
    $this->postJson('/api/v1/tags/activation/start', [
        'platform' => 'ios', 'activation_code' => $code2, 'mode' => 'link_invite', 'invite_token' => $invite['token'],
    ])->assertStatus(422)->assertJsonPath('code', 'LINK_INVITE_EXPIRED');

    $this->getJson('/api/v1/link-invites/'.str_repeat('a', 40))->assertNotFound()->assertJsonPath('code', 'LINK_INVITE_INVALID');

    // The owner lists the chained cards.
    Sanctum::actingAs($owner);
    $this->getJson("/api/v1/stories/{$story->public_id}/linked-tags")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonStructure(['data' => [['serial_masked', 'holder_name', 'linked_at', 'last_tap_at']]]);

    $this->deleteJson("/api/v1/link-invites/{$invite['token']}")->assertNoContent();
});

test('the web invite landing gates guests and sends a typed card to the activation page', function () {
    [$story, $owner] = ownedStory();
    $this->actingAs($owner)->post(route('my-legacy.link-invites.store', $story->public_id), ['holder_name' => 'Papá'])->assertRedirect();
    $invite = LegacyLinkInvite::query()->firstOrFail();
    auth()->logout();

    $this->get(route('link-invite.show', $invite->token))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('activate/LinkInvite')->where('invite.valid', true)->where('cards', []));

    $dad = User::factory()->create();
    $card = deliveredTag();

    $this->actingAs($dad)->post(route('link-invite.lookup', $invite->token), ['code' => $card->displayCode()])
        ->assertRedirect(route('activate.show', ['code' => $card->public_code, 'invite' => $invite->token]));

    $this->actingAs($dad)->get(route('activate.show', ['code' => $card->public_code, 'invite' => $invite->token]))
        ->assertInertia(fn (Assert $page) => $page->where('invite.token', $invite->token)->where('invite.story_title', 'Mi medio maratón'));

    $this->actingAs($dad)->post(route('activate.store', $card->public_code), ['mode' => 'link_invite', 'invite_token' => $invite->token])
        ->assertRedirect();

    expect($card->fresh()->linked_story_id)->toBe($story->id)
        ->and($card->fresh()->holder_name)->toBe('Papá');

    $this->get(route('link-invite.show', str_repeat('b', 40)))->assertNotFound();
});

test('a story that is not yours cannot be a target', function () {
    [$story] = ownedStory();
    [$card, $code] = linkTagWithCode();
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/tags/activation/start', [
        'platform' => 'android', 'activation_code' => $code, 'mode' => 'link_story', 'story_public_id' => $story->public_id,
    ])->assertForbidden()->assertJsonPath('code', 'STORY_NOT_OWNED');

    expect($card->fresh()->status)->toBe(LegacyTagStatus::Delivered);
});

test('API shapes: tag link payload, linkable stories, profile link opens the public profile', function () {
    [$story, $owner] = ownedStory();
    AthleteProfile::factory()->create(['user_id' => $owner->id, 'username' => 'anarunner']);
    $card = deliveredTag();
    $profileCard = deliveredTag();

    $this->actingAs($owner)->post(route('activate.store', $card->public_code), ['mode' => 'link_story', 'story_public_id' => $story->public_id, 'holder_name' => 'Mamá']);
    $this->actingAs($owner)->post(route('activate.store', $profileCard->public_code), ['mode' => 'link_profile']);
    auth()->logout();

    $this->getJson("/api/v1/tags/{$card->public_code}")
        ->assertOk()
        ->assertJsonPath('data.status', 'taken')
        ->assertJsonPath('data.message', null)
        ->assertJsonPath('data.story_public_id', $story->public_id)
        ->assertJsonPath('data.link.type', 'story')
        ->assertJsonPath('data.link.story_public_id', $story->public_id)
        ->assertJsonPath('data.link.holder_name', 'Mamá')
        ->assertJsonPath('data.link.locked', true);

    $this->getJson("/api/v1/tags/{$profileCard->public_code}")
        ->assertJsonPath('data.link.type', 'athlete')
        ->assertJsonPath('data.link.athlete_slug', 'anarunner');

    $this->get(route('tag.open', $profileCard->public_code))->assertRedirect(route('profile.public', 'anarunner'));

    Sanctum::actingAs($owner);
    $this->getJson('/api/v1/me/linkable-stories')
        ->assertOk()
        ->assertJsonPath('data.0.public_id', $story->public_id)
        ->assertJsonPath('data.0.title', 'Mi medio maratón')
        ->assertJsonPath('data.0.linked_cards_count', 1)
        ->assertJsonStructure(['data' => [['public_id', 'title', 'cover_url', 'event_name', 'race_name', 'medal_label', 'linked_cards_count']]]);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/v1/stories/{$story->public_id}/linked-tags")->assertForbidden()->assertJsonPath('code', 'STORY_NOT_OWNED');
});

test('only staff re-links or releases a locked card, with a reason, audited', function () {
    [$story, $owner] = ownedStory();
    [$other] = ownedStory();
    $card = deliveredTag();
    $this->actingAs($owner)->post(route('activate.store', $card->public_code), ['mode' => 'link_story', 'story_public_id' => $story->public_id]);

    $admin = tagStaff();

    $this->actingAs($admin)->post(route('admin.tags.relink', $card->uuid), ['target' => $other->publicUrl(), 'reason' => 'Eligió la medalla equivocada'])
        ->assertSessionHasNoErrors();

    expect($card->fresh()->linked_story_id)->toBe($other->id)
        ->and(LegacyTagEvent::query()->where('legacy_tag_id', $card->id)->where('type', LegacyTagEventType::Relinked->value)->value('notes'))->toBe('Eligió la medalla equivocada');

    $this->actingAs($admin)->post(route('admin.tags.unlink', $card->uuid), ['reason' => 'Ya no la quiere encadenada'])
        ->assertSessionHasNoErrors();

    $card->refresh();
    expect($card->isLinked())->toBeFalse()
        ->and($card->link_locked)->toBeFalse()
        ->and($card->status)->toBe(LegacyTagStatus::Activated)
        ->and(LegacyTagEvent::query()->where('legacy_tag_id', $card->id)->where('type', LegacyTagEventType::Unlinked->value)->exists())->toBeTrue();

    $this->actingAs($admin)->get(route('admin.tags.show', $card->uuid))
        ->assertInertia(fn (Assert $page) => $page->where('tag.link', null)->where('tag.can_link', true));

    // A seller without tags.manage cannot.
    $seller = tagStaff('sales_staff');
    $this->actingAs($seller)->post(route('admin.tags.unlink', $card->uuid), ['reason' => 'x x x'])->assertForbidden();
});
