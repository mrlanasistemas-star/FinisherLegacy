<?php

namespace App\Http\Controllers\LegacyTags;

use App\Actions\LegacyTags\RecordTagScan;
use App\Enums\LegacyTagStatus;
use App\Enums\TagScanEvent;
use App\Http\Controllers\Controller;
use App\Http\Controllers\LegacyTags\Concerns\FindsLegacyTag;
use App\Http\Controllers\Training\CheerPublicController;
use App\Models\CheerLink;
use App\Models\LegacyTag;
use App\Support\LegacyTags\StoryPresenter;
use App\Support\LegacyTags\TagActivationState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * `GET /t/{code}` — what the NFC chip opens (old `?src=qr` links from the
 * retired printed QR still work and are counted as such) (docs/architecture/commerce-os.md §Activación y Mi Legacy):
 *
 *   activated   → the story (owner always; others per its visibility,
 *                 else a friendly "Este recuerdo es privado")
 *   sold/delivered (or unregistered field sale) → /activar/{code}
 *   disabled/replaced/returned/warehouse stock → an honest page
 *
 * A Tarjeta de ánimo NFC (docs/renovacion/tarjeta-animo.md) never opens a
 * story: bound to a cheer link it sends the visitor to `/animo/{token}`
 * (no account, no app) and marks the session so that message counts as
 * `nfc_card`; unbound / deactivated it shows a friendly inactive page.
 */
class TagOpenController extends Controller
{
    use FindsLegacyTag;

    public function __invoke(Request $request, string $code, RecordTagScan $scans, StoryPresenter $presenter): Response|RedirectResponse
    {
        $tag = $this->findTagOrFail($code);
        $user = $request->user();
        $source = RecordTagScan::sourceFrom($request);
        $state = TagActivationState::for($tag, $user);

        $scans->handle($tag, TagScanEvent::TagOpened, $source, $user, $request, $state->state === TagActivationState::MINE);

        if ($tag->isCheerCard()) {
            return $this->openCheerCard($request, $tag, $state, $presenter);
        }

        // Tarjetas encadenadas (docs/NFC.md): a chained card opens what it
        // points at — the same access its primary card grants — never an error.
        if ($tag->isLinked() && in_array($state->state, [TagActivationState::MINE, TagActivationState::TAKEN], true)) {
            return $this->openLinked($request, $tag, $source->value, $presenter);
        }

        if ($state->state === TagActivationState::MINE) {
            return $tag->story !== null
                ? redirect()->route('legacy.story.show', $tag->story->public_id)->with('legacy.via', $source->value)
                : redirect()->route('activate.show', $tag->public_code);
        }

        if ($state->state === TagActivationState::TAKEN) {
            $story = $tag->story;

            if ($story !== null && Gate::forUser($user)->allows('view', $story)) {
                return redirect()->route('legacy.story.show', $story->public_id)->with('legacy.via', $source->value);
            }

            return Inertia::render('legacy/Private', [
                'tag' => $presenter->tag($tag),
                'loginUrl' => route('activate.continue', ['code' => $tag->public_code, 'provider' => 'login']),
            ]);
        }

        if ($state->canActivate()) {
            return redirect()->route('activate.show', ['code' => $tag->public_code, 'src' => $source->value]);
        }

        return Inertia::render('activate/Unavailable', [
            'reason' => $state->reason,
            'message' => $state->message(),
            'tag' => $presenter->tag($tag),
        ]);
    }

    /**
     * A chained card: the linked memory (per LegacyStoryPolicy, exactly like
     * a tap on its primary card) with a subtle "Tarjeta de {holder}" chip,
     * or the linked person's public profile. The scan stays on THIS card
     * (`legacy.tapped_tag`) so analytics show which card was tapped.
     */
    private function openLinked(Request $request, LegacyTag $tag, string $via, StoryPresenter $presenter): Response|RedirectResponse
    {
        if ($tag->linked_athlete_id !== null) {
            $username = $tag->linkedProfileUsername();

            return $username !== null
                ? redirect()->route('profile.public', $username)
                : Inertia::render('activate/Unavailable', [
                    'reason' => 'profile_unavailable',
                    'message' => __('Esta tarjeta abre el perfil de un atleta que todavía no tiene perfil público.'),
                    'tag' => $presenter->tag($tag),
                ]);
        }

        $story = $tag->linkedStory;

        if ($story === null) {
            return Inertia::render('activate/Unavailable', [
                'reason' => 'story_unavailable',
                'message' => __('El recuerdo de esta tarjeta ya no está disponible. Si es tuya, escríbenos y lo revisamos.'),
                'tag' => $presenter->tag($tag),
            ]);
        }

        if (! Gate::forUser($request->user())->allows('view', $story)) {
            return Inertia::render('legacy/Private', [
                'tag' => $presenter->tag($story->tag ?? $tag),
                'loginUrl' => route('login'),
            ]);
        }

        return redirect()->route('legacy.story.show', $story->public_id)
            ->with('legacy.via', $via)
            ->with('legacy.tapped_tag', $tag->id);
    }

    /**
     * `GET /t/{code}/animo` (signed, from the app's tag lookup): same
     * destination as a browser tap on a bound card, without a second scan.
     */
    public function cheer(Request $request, string $code): RedirectResponse
    {
        $tag = $this->findTagOrFail($code);
        $link = $tag->isCheerCard() ? self::boundCheerLink($tag) : null;

        if ($link === null) {
            return redirect()->route('tag.open', $tag->public_code);
        }

        CheerPublicController::rememberCard($request, $link, $tag);

        return redirect()->route('cheer.show', $link->token);
    }

    /** The cheer link an activated Tarjeta de ánimo opens, or null. */
    public static function boundCheerLink(LegacyTag $tag): ?CheerLink
    {
        return $tag->status === LegacyTagStatus::Activated && $tag->cheer_link_id !== null ? $tag->cheerLink : null;
    }

    private function openCheerCard(Request $request, LegacyTag $tag, TagActivationState $state, StoryPresenter $presenter): Response|RedirectResponse
    {
        $link = self::boundCheerLink($tag);

        if ($link !== null) {
            CheerPublicController::rememberCard($request, $link, $tag);

            return redirect()->route('cheer.show', $link->token);
        }

        // Disabled, lost, stolen, replaced… keep the existing honest page.
        if ($state->state === TagActivationState::UNAVAILABLE && $state->reason !== 'not_sold') {
            return Inertia::render('activate/Unavailable', [
                'reason' => $state->reason,
                'message' => $state->message(),
                'tag' => $presenter->tag($tag),
            ]);
        }

        return Inertia::render('activate/Unavailable', [
            'reason' => 'cheer_inactive',
            'message' => __('Esta Tarjeta de ánimo no está activa en este momento. Si es tuya, actívala o vincúlala a un enlace desde la app Finisher Legacy.'),
            'tag' => null,
        ]);
    }
}
