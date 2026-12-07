<?php

namespace App\Http\Middleware;

use App\Models\CartItem;
use App\Models\CompanySetting;
use App\Support\I18n\I18nProps;
use App\Support\Notifications\UnreadCounter;
use App\Support\PermissionCatalog;
use App\Support\Seo\Seo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $isSuperAdmin = $user?->hasRole('super_admin') ?? false;

        // super_admin never has permissions assigned in the database (Gate::before
        // in AppServiceProvider grants everything unconditionally) — the menu lives
        // in the browser and can't evaluate Gate::before, so it needs the full
        // catalog explicitly here. Real route protection still only ever happens
        // server-side via the `can:` middleware, this is purely for rendering nav.
        $permissions = $user
            ? ($isSuperAdmin ? PermissionCatalog::allKeys() : $user->getAllPermissions()->pluck('name')->all())
            : [];

        if ($isSuperAdmin) {
            // Not a real spatie permission — only super_admin ever sees this string,
            // via the Gate::before bypass, gating /admin/roles (see RolesController).
            $permissions[] = 'roles.manage';
        }

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                'permissions' => array_values(array_unique($permissions)),
                'isSuperAdmin' => $isSuperAdmin,
                // Navbar avatar + "Mi perfil" link — the public identity
                // only (username/photo), never anything private.
                // Queried (not lazy-loaded) so the relation never ends up
                // serialized inside auth.user.
                'profile' => function () use ($user) {
                    $profile = $user?->athleteProfile()->first(['username', 'profile_photo_path']);

                    return $profile === null ? null : [
                        'username' => $profile->username,
                        'photo_url' => $profile->profile_photo_path
                            ? Storage::disk('public')->url($profile->profile_photo_path)
                            : null,
                    ];
                },
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Cheap enough for every request (an indexed count on a tiny
            // per-user table) — the header bell needs this on every page,
            // not just the inbox, so a shared prop beats a second round
            // trip (product UX consolidation brief §37).
            'unreadNotificationsCount' => $user !== null ? UnreadCounter::customer($user->unreadNotifications())->count() : 0,
            // Back-office alert bell (App\Notifications\AdminAlert), admins only.
            'unreadAdminAlertsCount' => $user !== null && $user->can('dashboard.admin.view')
                ? UnreadCounter::admin($user->unreadNotifications())->count()
                : 0,
            // Footer contact/social links — only channels an admin actually
            // configured (cached; see CompanySetting::values()).
            'company' => function () {
                $values = CompanySetting::values();

                return [
                    'country' => $values['country'],
                    'city' => $values['city'],
                    'channels' => CompanySetting::contactChannels(),
                ];
            },
            // Navbar cart badge — one aggregate query on the user's own
            // cart (CartItem has no price authority, this is display only).
            'cartCount' => fn () => $user === null ? 0 : (int) CartItem::query()
                ->whereHas('cart', fn ($q) => $q->where('user_id', $user->id))
                ->sum('quantity'),
            // Language of this page + the languages offered + the version
            // of the active catalog (docs/renovacion/idiomas.md).
            ...I18nProps::shared(),
            // Canonical URL + indexability, server-side (SeoHead.vue).
            'seo' => fn () => app(Seo::class)->shared(),
        ];
    }
}
