<?php

namespace App\Http\Controllers\LegacyTags;

use App\Actions\LegacyTags\ManageLinkInvites;
use App\Enums\LegacyTagPurpose;
use App\Enums\LegacyTagStatus;
use App\Exceptions\LegacyTags\TagActivationException;
use App\Http\Controllers\Api\V1\LegacyLinkController;
use App\Http\Controllers\Controller;
use App\Models\LegacyLinkInvite;
use App\Models\LegacyStory;
use App\Models\LegacyTag;
use App\Models\User;
use App\Support\LegacyTags\StoryPresenter;
use App\Support\LegacyTags\TagCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * "Encadena tu tarjeta a mi medalla" (docs/NFC.md §Tarjetas encadenadas):
 *
 *   /encadenar/{token}  — invite landing: who invites, to which memory;
 *                         login gate; then pick one of your cards (or type
 *                         its code) → /activar/{code}?invite={token}
 *   POST mi-legacy/{story}/encadenar — the owner creates an invite
 *   DELETE mi-legacy/{story}/encadenar/{invite} — and revokes it
 *
 * The link itself is made by ActivateTag::link from the activation page.
 */
class LinkInviteController extends Controller
{
    public function show(Request $request, string $token, StoryPresenter $presenter): HttpResponse
    {
        try {
            $invite = LegacyLinkController::previewFor($token, $presenter);
        } catch (TagActivationException) {
            $invite = null;
        }

        /** @var User|null $user */
        $user = $request->user();

        $page = Inertia::render('activate/LinkInvite', [
            'token' => $token,
            'invite' => $invite,
            'loginUrl' => route('link-invite.continue', ['token' => $token, 'provider' => 'login']),
            'registerUrl' => route('link-invite.continue', ['token' => $token, 'provider' => 'register']),
            'cards' => $user !== null && ($invite['valid'] ?? false) ? $this->activatableCards($user, $presenter) : [],
        ])->toResponse($request);

        $page->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $invite === null ? $page->setStatusCode(404) : $page;
    }

    /** Guest → login/register, then straight back to this invite. */
    public function continueTo(Request $request, string $token, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, ['login', 'register'], true), 404);

        $request->session()->put('url.intended', route('link-invite.show', $token));

        return redirect()->route($provider);
    }

    /** A typed card code (or a pasted /t/ URL) → the activation page with this invite. */
    public function lookup(Request $request, string $token): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:200']], [
            'code.required' => __('Escribe el código impreso en tu tarjeta.'),
        ]);

        $code = TagCode::normalize((string) $request->input('code'));
        $tag = $code === null ? null : LegacyTag::query()->where('public_code', $code)->first();

        if ($tag === null) {
            throw ValidationException::withMessages(['code' => __('No encontramos ese código. Revisa que esté bien escrito: son 12 letras y números, como ABCD-EFGH-JKMN.')]);
        }

        return redirect()->route('activate.show', ['code' => $tag->public_code, 'invite' => $token]);
    }

    public function store(Request $request, LegacyStory $story, ManageLinkInvites $invites): RedirectResponse
    {
        $this->authorize('share', $story);
        $data = $request->validate([
            'holder_name' => ['nullable', 'string', 'max:80'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $invite = $invites->create($story, $request->user(), $data['holder_name'] ?? null, isset($data['max_uses']) ? (int) $data['max_uses'] : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitación lista. Compártela con quien tenga su propia tarjeta.')]);
        Inertia::flash('link_invite_url', $invite->url());

        return back();
    }

    public function destroy(Request $request, LegacyStory $story, string $invite, ManageLinkInvites $invites): RedirectResponse
    {
        $this->authorize('share', $story);
        $row = LegacyLinkInvite::query()->where('legacy_story_id', $story->id)->where('uuid', $invite)->firstOrFail();

        $invites->revoke($row, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invitación desactivada.')]);

        return back();
    }

    /**
     * Cards this person bought online and has not activated yet — one tap
     * to chain them. Cards bought in person are typed by their code.
     *
     * @return array<int, array{code: string, display_code: string, product_name: ?string, image_url: ?string}>
     */
    private function activatableCards(User $user, StoryPresenter $presenter): array
    {
        return LegacyTag::query()
            ->whereHas('order', fn ($q) => $q->where('user_id', $user->id))
            ->whereIn('status', [LegacyTagStatus::Sold->value, LegacyTagStatus::Delivered->value])
            ->where('purpose', LegacyTagPurpose::Story->value)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (LegacyTag $tag) use ($presenter) {
                $summary = $presenter->tag($tag);

                return [
                    'code' => $tag->public_code,
                    'display_code' => $tag->displayCode(),
                    'product_name' => $summary['product_name'] ?? null,
                    'image_url' => $summary['image_url'] ?? null,
                ];
            })->values()->all();
    }
}
