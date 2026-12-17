<?php

namespace App\Support\MobileApp;

use App\Models\CompanySetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Where to send someone who taps a Finisher Legacy Tag WITHOUT the app.
 *
 * With the app installed, Android App Links / iOS Universal Links
 * (`/.well-known/*`, AppLinksController) open it directly. Without it the
 * browser opens `/t/{code}` and the page shows a "Descarga la app" banner
 * built from these links.
 *
 * Precedence per value: admin › Ajustes (stored as `company_settings`
 * rows, outside CompanySetting::FIELDS) → .env (FINISHER_PLAY_STORE_URL /
 * FINISHER_APP_STORE_URL, legacy LEGACY_APP_*_URL) → empty. While a store URL
 * is empty (app not published yet) every button points to the site's /app
 * landing.
 */
final class AppStoreLinks
{
    public const array KEYS = ['play_store_url', 'app_store_url', 'android_package'];

    private const string CACHE_KEY = 'mobile_app.store_links';

    /**
     * Values saved by an admin (null when not saved).
     *
     * @return array{play_store_url: string|null, app_store_url: string|null, android_package: string|null}
     */
    public static function stored(): array
    {
        /** @var array<string, string|null> $rows */
        $rows = Cache::rememberForever(
            self::CACHE_KEY,
            fn () => CompanySetting::query()->whereIn('key', self::KEYS)->pluck('value', 'key')->all(),
        );

        return [
            'play_store_url' => self::clean($rows['play_store_url'] ?? null),
            'app_store_url' => self::clean($rows['app_store_url'] ?? null),
            'android_package' => self::clean($rows['android_package'] ?? null),
        ];
    }

    /**
     * @param  array<string, string|null>  $values
     */
    public static function store(array $values): void
    {
        foreach (self::KEYS as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            CompanySetting::query()->updateOrCreate(['key' => $key], ['value' => self::clean($values[$key])]);
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Effective links (admin over .env), plus the /app fallback.
     *
     * @return array{play_store_url: string|null, app_store_url: string|null, android_package: string|null, fallback_url: string, android_published: bool, ios_published: bool}
     */
    public static function resolve(): array
    {
        $stored = self::stored();

        $play = $stored['play_store_url'] ?? self::clean(config('legacy_tags.app.android_url'));
        $apple = $stored['app_store_url'] ?? self::clean(config('legacy_tags.app.ios_url'));
        $package = $stored['android_package'] ?? self::clean(config('nfc.app.android_package'));

        return [
            'play_store_url' => $play,
            'app_store_url' => $apple,
            'android_package' => $package,
            'fallback_url' => route('landing.app'),
            'android_published' => $play !== null,
            'ios_published' => $apple !== null,
        ];
    }

    /**
     * `android` | `ios` | `other`, from the User-Agent (iPadOS reports as
     * Macintosh; it is treated as `other`, which shows both stores).
     */
    public static function platform(?string $userAgent): string
    {
        $ua = strtolower((string) $userAgent);

        return match (true) {
            str_contains($ua, 'android') => 'android',
            str_contains($ua, 'iphone') || str_contains($ua, 'ipad') || str_contains($ua, 'ipod') => 'ios',
            default => 'other',
        };
    }

    /**
     * Props for the "Descarga la app" banner of the tag pages.
     *
     * @return array{platform: string, store_url: string, published: bool, play_store_url: string, app_store_url: string, android_published: bool, ios_published: bool, open_in_app_url: string|null}
     */
    public static function banner(Request $request): array
    {
        $links = self::resolve();
        $platform = self::platform($request->userAgent());
        $play = $links['play_store_url'] ?? $links['fallback_url'];
        $apple = $links['app_store_url'] ?? $links['fallback_url'];

        [$storeUrl, $published] = match ($platform) {
            'android' => [$play, $links['android_published']],
            'ios' => [$apple, $links['ios_published']],
            default => [$links['fallback_url'], $links['android_published'] || $links['ios_published']],
        };

        return [
            'platform' => $platform,
            'store_url' => $storeUrl,
            'published' => $published,
            'play_store_url' => $play,
            'app_store_url' => $apple,
            'android_published' => $links['android_published'],
            'ios_published' => $links['ios_published'],
            'open_in_app_url' => $platform === 'android' && $links['android_published'] && $links['android_package'] !== null
                ? self::androidIntent($request->fullUrl(), $links['android_package'], $play)
                : null,
        ];
    }

    /**
     * Chrome intent URL: opens the installed app on this same https link,
     * or the store when it is not installed.
     */
    public static function androidIntent(string $url, string $package, string $fallbackUrl): string
    {
        $parts = parse_url($url);
        $target = ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return 'intent://'.$target.'#Intent;scheme='.($parts['scheme'] ?? 'https')
            .';package='.$package
            .';S.browser_fallback_url='.rawurlencode($fallbackUrl).';end';
    }

    private static function clean(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === null || $value === '' ? null : $value;
    }
}
