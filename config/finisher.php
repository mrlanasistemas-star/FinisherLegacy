<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storage — piloto
    |--------------------------------------------------------------------------
    |
    | Finisher Legacy está en fase piloto: el almacenamiento NO es ilimitado.
    | Todos los límites de archivos/cuotas viven aquí — nunca hardcodeados en
    | controllers o Form Requests — para poder subirlos sin migración cuando
    | el piloto crezca.
    */

    'image' => [
        'mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        'max_original_kb' => 8192,
        'thumbnail_size' => 400,
        'display_max_width' => 1800,

        // Intervention driver for the media pipeline: gd | imagick. GD is
        // the default everywhere (dev, CI, prod) so variants are identical;
        // opt into Imagick only where it is installed and wanted.
        'driver' => env('FINISHER_IMAGE_DRIVER', 'gd'),

        // Decompression-bomb guard (App\Services\ImageProcessingService):
        // checked from the file header BEFORE decoding — a tiny PNG can
        // declare 50000x50000 px and exhaust memory once decoded.
        'max_pixels' => 40_000_000,
        'max_dimension' => 12_000,

        // El piloto no necesita conservar el original gigante una vez que
        // existe una versión optimizada de alta calidad. Cambiar a false
        // para dejar de guardarlos y ahorrar almacenamiento; ya guardados
        // no se borran retroactivamente por este cambio.
        'keep_original' => true,
    ],

    'profile' => [
        'avatar' => [
            'max_kb' => 3072,
        ],
        'cover' => [
            'max_kb' => 5120,
        ],
    ],

    'medal' => [
        'front' => [
            'max_kb' => 8192,
        ],
        'back' => [
            'max_kb' => 8192,
        ],
        'gallery' => [
            'max_kb' => 8192,
            'max_files' => 3,
        ],
        // front + back + gallery, del lado del servidor (independiente de
        // cuántos campos exponga el formulario).
        'max_images_per_medal' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Video — piloto
    |--------------------------------------------------------------------------
    |
    | DESHABILITADO A PROPÓSITO. La infraestructura actual no tiene
    | procesamiento seguro de video (no hay ffmpeg/cola de transcoding
    | instalada), y el proyecto no debe arriesgarse a subir video sin
    | validarlo/transcodificarlo correctamente. El esquema queda preparado
    | para cuando se aborde con la herramienta adecuada; no se habilita el
    | upload mientras `enabled` sea false.
    */
    'video' => [
        'enabled' => false,
        'max_seconds' => 30,
        'max_mb' => 25,
        'mimes' => ['mp4', 'mov'],
        'max_per_medal' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cuotas globales por atleta — piloto
    |--------------------------------------------------------------------------
    */
    'quotas' => [
        'max_medals_per_athlete' => 30,
        'max_images_per_athlete' => 150,
        'max_videos_per_athlete' => 5,
    ],

    // The /api/v1 contract version a client (future Desktop/Mobile) can
    // check against — bumped only on a breaking change, not every deploy.
    // `minimum_supported_client_version` is nullable and unenforced today
    // (no client exists yet to reject) — it's the contract point Slice 6
    // prepares for a future version-gate, never a value this backend
    // guesses at (docs/api/v1.md §Versión).
    'api_version' => '1.0',
    'minimum_supported_client_version' => env('FINISHER_MINIMUM_SUPPORTED_CLIENT_VERSION'),

    /*
    |--------------------------------------------------------------------------
    | Commerce ecosystem (brief §45-§217)
    |--------------------------------------------------------------------------
    */
    'commerce' => [
        // MXN initially, but every money row still carries its own
        // `currency` column — never hardcoded elsewhere (brief §152).
        'default_currency' => env('FINISHER_DEFAULT_CURRENCY', 'MXN'),

        // Slug of the InventoryLocation Checkout reserves/commits stock
        // against — a real deployment with multiple warehouses can extend
        // CheckoutCart to pick one per order later; single-location for
        // this phase (documented debt, brief §51).
        'default_inventory_location_slug' => env('FINISHER_DEFAULT_INVENTORY_LOCATION', 'main-warehouse'),

        // A pending, unpaid Order older than this is eligible for
        // automatic expiry (brief §196) — App\Console\Commands\
        // ExpirePendingOrders runs on the schedule (routes/console.php)
        // and calls App\Actions\Commerce\ExpirePendingOrder, which is also
        // what actually releases a reserved inventory unit back to stock.
        // There is deliberately no separate inventory-reservation TTL/
        // command: Order expiry IS the inventory release policy for Fase
        // 1 (consolidation brief §20-§21) — never applied to a paid Order.
        'order_payment_expiry_minutes' => env('FINISHER_ORDER_PAYMENT_EXPIRY_MINUTES', 60),

        // How long a CouponRedemption stays "reserved" (counts against
        // the coupon's usage limit) before it's ignored by
        // App\Actions\Commerce\ValidateCoupon's usage count — an
        // abandoned, never-paid checkout stops holding a coupon hostage
        // without needing a cleanup scheduler (consolidation brief §37).
        'coupon_reservation_minutes' => env('FINISHER_COUPON_RESERVATION_MINUTES', 60),

        // Restock threshold when neither the variant nor its product sets
        // `minimum_stock` (spec §15).
        'default_minimum_stock' => env('FINISHER_DEFAULT_MINIMUM_STOCK', 5),

        // Home delivery ("Envío a domicilio") charge, in minor units of the
        // order currency, added to the Order total at checkout (web and
        // app) — App\Support\Commerce\ShippingRates. Pickup is always free.
        // 0 = shipping included (shown as "Sin costo"). `free_over_minor`:
        // orders whose subtotal after discount reaches it ship free (empty =
        // never). The business sets the real rate; nothing is assumed here.
        'shipping' => [
            'fee_minor' => (int) env('FINISHER_SHIPPING_FEE_MINOR', 0),
            'free_over_minor' => env('FINISHER_SHIPPING_FREE_OVER_MINOR') !== null && env('FINISHER_SHIPPING_FREE_OVER_MINOR') !== ''
                ? (int) env('FINISHER_SHIPPING_FREE_OVER_MINOR')
                : null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Payments (brief §64-§78)
    |--------------------------------------------------------------------------
    |
    | Both `stripe/stripe-php` and `openpay/sdk` are real installed
    | dependencies — every gateway below uses the official SDK, never a
    | hand-rolled HTTP call. Real credentials are still a per-environment
    | secret (brief §71: "no inventar credenciales"), so both stay
    | NotConfigured stubs in dev/test/CI until real keys are set via env.
    | `default_gateway` is which one the web checkout / CreateOnlinePayment
    | use when the caller doesn't pick one — Stripe (Payment Element) is the
    | primary gateway for every web purchase (tienda, pago desde la app,
    | fotos, mensajes de ánimo, ampliaciones de espacio); OpenPay stays
    | selectable as a secondary option. Admins can override the gateway and
    | both providers' keys in /admin/configuracion/pagos
    | (App\Services\Commerce\Payments\PaymentSettings merges those DB values
    | over these at boot; secret keys are stored encrypted). See docs/STRIPE.md.
    */
    'payments' => [
        'default_gateway' => env('FINISHER_PAYMENT_GATEWAY', 'stripe'),

        // Gateway for `POST /api/v1/orders/{uuid}/payments/online` when the
        // client doesn't name one. OpenPay is the only live gateway (the app
        // pays physical goods through the one-time web checkout
        // `/pago/app/{token}`); Stripe stays selectable only for reconciling
        // historical charges.
        'api_gateway' => env('FINISHER_API_PAYMENT_GATEWAY', 'openpay'),

        'merchant_display_name' => env('FINISHER_MERCHANT_DISPLAY_NAME', 'Finisher Legacy'),

        // pk_… (publishable, goes to the browser), sk_… / rk_… (secret,
        // server only) and whsec_… (webhook signing secret). Test vs live is
        // read from the key prefix (pk_test_ / pk_live_).
        'stripe' => [
            'key' => env('STRIPE_KEY'),
            'secret' => env('STRIPE_SECRET'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        ],

        // Comprobantes / facturas (docs/STRIPE.md §Facturas):
        // - stripe_enabled: every paid Stripe order gets a Stripe Invoice
        //   marked paid (hosted page + PDF) — the customer's receipt.
        // - requests_enabled: checkout shows "Necesito factura" to capture
        //   the CFDI data (RFC, razón social, régimen, uso, CP). The CFDI
        //   itself is stamped by a PAC (App\Contracts\Commerce\CfdiIssuer)
        //   or uploaded by staff from the admin order page.
        'invoices' => [
            'stripe_enabled' => (bool) env('FINISHER_STRIPE_INVOICES', true),
            'requests_enabled' => (bool) env('FINISHER_INVOICE_REQUESTS', false),
        ],

        // Country codes match what Openpay\Data\Openpay::getInstance()
        // accepts: MX, CO, or PE — MX matches this app's MXN default
        // (`finisher.commerce.default_currency`).
        'openpay' => [
            'merchant_id' => env('OPENPAY_MERCHANT_ID'),
            'private_key' => env('OPENPAY_PRIVATE_KEY'),
            'public_key' => env('OPENPAY_PUBLIC_KEY'),
            'country' => env('OPENPAY_COUNTRY', 'MX'),
            'production_mode' => (bool) env('OPENPAY_PRODUCTION_MODE', false),
            // Always charge through 3D Secure. When false, a charge rejected
            // by OpenPay's anti-fraud (error 3005) is retried once with 3DS,
            // same as OpenPay's own official WooCommerce plugin does.
            'use_3d_secure' => (bool) env('OPENPAY_USE_3D_SECURE', false),
            // Optional HTTP Basic credentials for POST /api/webhooks/openpay
            // — the same user/password typed in the OpenPay dashboard when
            // the webhook is created (OpenPay only supports HTTP Basic for
            // webhooks). Empty = not required (the charge is still re-read
            // from OpenPay's API, so the body is never trusted).
            'webhook_user' => env('OPENPAY_WEBHOOK_USER'),
            'webhook_password' => env('OPENPAY_WEBHOOK_PASSWORD'),
        ],

        // Mobile app → OpenPay web checkout in an in-app browser
        // (POST /api/v1/orders/{uuid}/checkout-session). The one-time URL
        // expires fast; the browser session it opens is scoped to that
        // single Order and lasts long enough to finish 3D Secure.
        'app_checkout' => [
            'token_ttl_minutes' => (int) env('FINISHER_APP_CHECKOUT_TOKEN_TTL', 5),
            'session_minutes' => (int) env('FINISHER_APP_CHECKOUT_SESSION_MINUTES', 30),
            'return_url' => env('FINISHER_APP_CHECKOUT_RETURN_URL', 'finisherlegacy://checkout/return'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Event media (brief §41-§46/§94-§101)
    |--------------------------------------------------------------------------
    */
    'event_media' => [
        'free_images_per_participation' => env('FINISHER_MEDIA_FREE_IMAGES', 5),
        'free_videos_per_participation' => env('FINISHER_MEDIA_FREE_VIDEOS', 1),
        'max_image_bytes' => env('FINISHER_MEDIA_MAX_IMAGE_BYTES', 8 * 1024 * 1024),
        'max_video_bytes' => env('FINISHER_MEDIA_MAX_VIDEO_BYTES', 100 * 1024 * 1024),
        'image_mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        // `mov` (video/quicktime) is what iOS records natively. Accepted and
        // stored as-is; a transcoding queue is future work (no ffmpeg on the
        // current infrastructure) — see docs/COMMERCE_ARCHITECTURE.md.
        'video_mimes' => ['mp4', 'webm', 'mov'],
        'disk' => env('FINISHER_MEDIA_DISK', 'athlete_media'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media storage + pipeline (spec §60-§68, docs/SYNOLOGY.md)
    |--------------------------------------------------------------------------
    |
    | `media_disk` is where processed media lives. With FINISHER_MEDIA_ROOT
    | set (the Synology mount) it defaults to `synology_media`; in dev it
    | falls back to the private `local` disk. FINISHER_MEDIA_STORAGE_DISK
    | overrides both. `media_cdn_url` stays null until a CDN fronts the
    | signed media routes (unused by default).
    */
    'media_disk' => env('FINISHER_MEDIA_STORAGE_DISK') ?: (env('FINISHER_MEDIA_ROOT') ? 'synology_media' : 'local'),

    'media_cdn_url' => env('FINISHER_MEDIA_CDN_URL'),

    'media' => [
        'tmp_disk' => env('FINISHER_MEDIA_TMP_DISK', 'media_tmp'),
        'queue' => env('FINISHER_MEDIA_QUEUE', 'default'),
        'connection' => env('FINISHER_MEDIA_QUEUE_CONNECTION'),

        'max_image_bytes' => (int) env('FINISHER_MEDIA_MAX_IMAGE_BYTES', 8 * 1024 * 1024),
        'max_video_bytes' => (int) env('FINISHER_MEDIA_MAX_VIDEO_BYTES', 100 * 1024 * 1024),
        'max_file_bytes' => (int) env('FINISHER_MEDIA_MAX_FILE_BYTES', 50 * 1024 * 1024),
        // Decompression-bomb guard: a tiny PNG can claim 60k×60k pixels.
        'max_image_pixels' => (int) env('FINISHER_MEDIA_MAX_IMAGE_PIXELS', 50_000_000),
        'max_image_side' => (int) env('FINISHER_MEDIA_MAX_IMAGE_SIDE', 12000),
        'max_video_seconds' => (int) env('FINISHER_MEDIA_MAX_VIDEO_SECONDS', 600),

        'images' => [
            // name => max width (never upscaled).
            'variants' => ['thumb' => 320, 'card' => 800, 'display' => 1600],
            'webp_quality' => 80,
            'jpeg_quality' => 82,
            // AVIF is only generated when enabled AND the GD/Imagick build
            // supports it — it is slow to encode, so off by default.
            'avif' => (bool) env('FINISHER_MEDIA_AVIF', false),
            'avif_quality' => 60,
            // Originals keep camera EXIF (GPS!) — they are only ever served
            // to their owner. false = keep only the optimized variants.
            'keep_original' => (bool) env('FINISHER_MEDIA_KEEP_IMAGE_ORIGINAL', true),
        ],

        'video' => [
            'ffmpeg' => env('FFMPEG_BINARY'),
            'ffprobe' => env('FFPROBE_BINARY'),
            'max_width' => 1920,
            'crf' => 23,
            'preset' => 'medium',
            'audio_bitrate' => '128k',
            'webm' => (bool) env('FINISHER_MEDIA_WEBM', false),
            'poster_at_seconds' => 1,
            'timeout_seconds' => (int) env('FINISHER_MEDIA_TRANSCODE_TIMEOUT', 1800),
            // Keep the uploaded source next to the MP4 (a 300 MB .mov adds up).
            'keep_original' => (bool) env('FINISHER_MEDIA_KEEP_VIDEO_ORIGINAL', false),
        ],

        // Voice notes (Legacy stories, Entrenamientos): real duration via
        // ffprobe in ProcessMediaFile + optional AAC/m4a re-encode.
        'audio' => [
            // Fallback limit for audio not owned by a story or a cheer
            // (those use legacy.stories / training.cheers max_audio_seconds).
            'max_seconds' => (int) env('FINISHER_MEDIA_MAX_AUDIO_SECONDS', 600),
            'transcode' => (bool) env('FINISHER_MEDIA_AUDIO_TRANSCODE', true),
            // Clamped to 64–96 kbps (mono voice).
            'bitrate_kbps' => (int) env('FINISHER_MEDIA_AUDIO_BITRATE_KBPS', 80),
            'sample_rate' => 44100,
            'timeout_seconds' => 300,
            'keep_original' => (bool) env('FINISHER_MEDIA_KEEP_AUDIO_ORIGINAL', false),
        ],

        // ffmpeg/ffprobe discovery (App\Services\Media\MediaBinaries):
        // FFMPEG_BINARY / FFPROBE_BINARY first, then the PATH.
        'binaries' => [
            'path_lookup' => (bool) env('FFMPEG_PATH_LOOKUP', true),
        ],

        'urls' => [
            // Public media: long-lived, bucketed expiry so the same URL is
            // reused for a whole day (browser/CDN cache friendly).
            'public_ttl_minutes' => (int) env('FINISHER_MEDIA_PUBLIC_URL_TTL', 60 * 24 * 7),
            'public_bucket_minutes' => 60 * 24,
            'private_ttl_minutes' => (int) env('FINISHER_MEDIA_PRIVATE_URL_TTL', 120),
            'private_bucket_minutes' => 15,
            'public_max_age' => 60 * 60 * 24 * 7,
            'private_max_age' => 60 * 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Athlete Support ("Mi equipo de apoyo") — brief §29-§30
    |--------------------------------------------------------------------------
    */
    'support' => [
        'audio_max_seconds' => env('FINISHER_SUPPORT_AUDIO_MAX_SECONDS', 60),
        'audio_max_bytes' => env('FINISHER_SUPPORT_AUDIO_MAX_BYTES', 10 * 1024 * 1024),
        'audio_mimes' => ['webm', 'mp4', 'm4a', 'mpga', 'mp3', 'ogg', 'wav'],
        // Private — audio is never served from a public disk URL, only
        // through a signed, time-limited route (brief §41).
        'audio_disk' => env('FINISHER_SUPPORT_AUDIO_DISK', 'support_audio'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Product media (brief §57/§139)
    |--------------------------------------------------------------------------
    */
    'product_media' => [
        'disk' => env('FINISHER_PRODUCT_MEDIA_DISK', 'product_media'),
        // GLB/GLTF upload limit (spec §22: never a 15 MB model on Home).
        'max_model_kb' => env('FINISHER_PRODUCT_MODEL_MAX_KB', 30 * 1024),
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy Moments — social layer (see docs/SOCIAL_ARCHITECTURE.md)
    |--------------------------------------------------------------------------
    |
    | Interaction tied to sporting activity only — no DMs, no chat. Moment
    | photos live on the public disk like avatars/medal images (they are
    | meant to be seen); event media referenced by a Moment is never copied.
    */
    /*
    |--------------------------------------------------------------------------
    | Event photo marketplace (photographers sell to athletes)
    |--------------------------------------------------------------------------
    |
    | Photographers upload for free and set their own price; when an athlete
    | buys, Finisher Legacy keeps platform_commission_percent of the price
    | and the card processor fee (Stripe México estimate: percent + fixed
    | per order, plus IVA on the fee) is also deducted from the sale. The
    | photographer portal shows this exact breakdown.
    */
    /*
    |--------------------------------------------------------------------------
    | Conceptual product renders (store fallback)
    |--------------------------------------------------------------------------
    |
    | Product image priority: 1) ProductMedia uploaded in admin, 2) legacy
    | image_path, 3) this conceptual render (by product slug), 4) the UI's
    | premium placeholder. Uploading a real photo always wins — nothing here
    | needs to be removed. Files: public/media/products/concepts/{key}-{w}.webp
    | (480/800/1200), generated by tools/renders. RACEPACK, Tri Suit and Chill
    | Band are three.js studio renders (tools/renders/products3d) and list
    | extra 'angles' — {key}-{angle}-{w}.webp — shown as the product gallery.
    */
    'product_concepts' => [
        // Studio renders made with three.js (tools/renders/products3d, see its
        // README). `key` is the file prefix in public/media/products/concepts:
        // hero = {key}-{w}.webp, extra angles = {key}-{angle}-{w}.webp. The
        // `-v2` generation replaced the first renders, which stay on disk.
        'racepack' => [
            'key' => 'racepack-v2',
            'alt' => 'Mochila RACEPACK negra en vista tres cuartos, con bolsa frontal de malla, pespuntes junto al cierre, jaladeras doradas y parche FL',
            'angles' => [
                'front' => 'Frente de la RACEPACK: cierre perimetral pespunteado, parche FL dorado y bolsa de malla elástica',
                'back' => 'Espalda de la RACEPACK: tirantes acolchados con vivos reflejantes, correa de pecho y paneles de malla',
                'detail' => 'Detalle del parche FL y las jaladeras doradas del cierre de la RACEPACK',
            ],
        ],
        'trisuit' => [
            'key' => 'trisuit-v2',
            'alt' => 'Tri suit Finisher Legacy negro con paneles laterales champagne, costuras planas y monograma FL en el pecho',
            'angles' => [
                'back' => 'Espalda del tri suit con la firma FINISHER LEGACY en dorado',
                'side' => 'Perfil del tri suit: panel lateral champagne con costura plana de la axila al muslo',
                'detail' => 'Detalle del cuello con vivo champagne, cierre frontal y monograma FL del tri suit',
            ],
        ],
        'chill-band' => [
            'key' => 'chill-band-v2',
            'alt' => 'Chill Band de tejido de punto negro con orillas champagne, monograma FL y gotas de agua',
            'angles' => [
                'top' => 'Chill Band vista desde arriba: banda continua de punto con orillas champagne',
                'detail' => 'Acercamiento al tejido de punto de la Chill Band mojada y su monograma FL dorado',
            ],
        ],
        'visera-fl' => [
            'key' => 'visor-v2',
            'alt' => 'Visera de running negra con banda técnica, vivo champagne y monograma FL al frente',
            'angles' => [
                'front' => 'Frente de la Visera FL: banda perforada en las sienes, vivo champagne y visera precurvada con pespuntes',
                'back' => 'Espalda de la Visera FL: correa elástica con cierre de contacto, placa de hule FL y banda de toalla interior',
                'detail' => 'Detalle del monograma FL impreso y el vivo champagne de la banda de la Visera FL',
            ],
        ],
        'gorra-fl' => [
            'key' => 'cap-v2',
            'alt' => 'Gorra negra de cinco paneles con el monograma FL bordado en 3D en hilo champagne',
            'angles' => [
                'front' => 'Frente de la Gorra FL: monograma FL bordado y visera precurvada con seis pespuntes',
                'side' => 'Perfil de la Gorra FL: paneles con doble pespunte y ojillos bordados',
                'back' => 'Espalda de la Gorra FL: correa ajustable con hebilla dorada y firma FINISHER LEGACY bordada',
                'detail' => 'Acercamiento al bordado en relieve del monograma FL de la Gorra FL',
            ],
        ],
        'jersey-fl' => [
            'key' => 'jersey-v2',
            'alt' => 'Jersey técnico grafito de manga raglán con vivos champagne y monograma FL en el pecho',
            'angles' => [
                'back' => 'Espalda del Jersey FL con la firma FINISHER LEGACY y etiqueta reflejante MAKE IT LAST',
                'side' => 'Perfil del Jersey FL: panel lateral negro perforado y vivo champagne en la manga',
                'detail' => 'Detalle del cuello acanalado, las costuras raglán con vivo champagne y el monograma FL del Jersey FL',
            ],
        ],
    ],

    'photos' => [
        'platform_commission_percent' => (float) env('PHOTOS_PLATFORM_COMMISSION_PERCENT', 20),
        'processor_fee_percent' => (float) env('PHOTOS_PROCESSOR_FEE_PERCENT', 3.6),
        'processor_fee_fixed_minor' => (int) env('PHOTOS_PROCESSOR_FEE_FIXED_MINOR', 300),
        'processor_fee_vat_percent' => (float) env('PHOTOS_PROCESSOR_FEE_VAT_PERCENT', 16),
        // ESTIMATED processing fee per gateway (the real fee depends on the
        // merchant contract — set it per environment). Gateways not listed
        // fall back to processor_fee_percent/fixed above. Manual payments
        // (cash/transfer) never pay a card processor.
        'processor_fees' => [
            'openpay' => [
                'percent' => (float) env('PHOTOS_OPENPAY_FEE_PERCENT', env('PHOTOS_PROCESSOR_FEE_PERCENT', 3.6)),
                'fixed_minor' => (int) env('PHOTOS_OPENPAY_FEE_FIXED_MINOR', env('PHOTOS_PROCESSOR_FEE_FIXED_MINOR', 300)),
            ],
            'stripe' => [
                'percent' => (float) env('PHOTOS_STRIPE_FEE_PERCENT', env('PHOTOS_PROCESSOR_FEE_PERCENT', 3.6)),
                'fixed_minor' => (int) env('PHOTOS_STRIPE_FEE_FIXED_MINOR', env('PHOTOS_PROCESSOR_FEE_FIXED_MINOR', 300)),
            ],
            'manual' => ['percent' => 0.0, 'fixed_minor' => 0],
        ],
        // Photographer commissions (docs/renovacion/comisiones-fotografos.md):
        // the admin panel (/admin/photographer-commissions) overrides these.
        // Who absorbs the gateway fee: `photographer` (deducted from their
        // net, the historical behaviour) or `finisher` (out of the commission).
        'gateway_fee_absorbed_by' => env('PHOTOS_GATEWAY_FEE_ABSORBED_BY', 'photographer'),
        // True only when the real OpenPay fee was set in .env; otherwise the
        // portal says "comisión de pasarela no configurada" and uses the
        // provisional estimate above until an admin enters the real figure.
        'gateway_fee_configured' => env('PHOTOS_OPENPAY_FEE_PERCENT') !== null || env('PHOTOS_PROCESSOR_FEE_PERCENT') !== null,
        'default_price_minor' => (int) env('PHOTOS_DEFAULT_PRICE_MINOR', 9900),
        'min_price_minor' => 2000,
        'max_price_minor' => 500000,
        'max_files_per_upload' => 30,
        'max_file_kb' => 25600,
        'preview_max_width' => 1400,
        'thumb_max_width' => 640,
        'currency' => 'MXN',
    ],

    'social' => [
        'moment_caption_max' => 1000,
        'comment_max' => 500,
        'moment_max_photos' => (int) env('FINISHER_MOMENT_MAX_PHOTOS', 10),
        'moment_photo_max_kb' => 8192,
        'feed_per_page' => 15,
        'comments_per_page' => 30,
        'search_min_length' => 2,
        'reaction_types' => ['like', 'cheer'],
        'report_reasons' => ['spam', 'harassment', 'inappropriate', 'impersonation', 'other'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Native social sign-in (Google / Apple)
    |--------------------------------------------------------------------------
    |
    | The app obtains an ID token natively; the backend verifies its
    | signature against the provider's public JWKS, its `aud` against these
    | client IDs, and its `iss`/`exp` — then links or creates the User and
    | issues the same Sanctum token as password login. A provider with no
    | client IDs configured is disabled (the endpoint answers 422).
    */
    'social_auth' => [
        'google' => [
            // Comma-separated: iOS, Android and web client IDs are all
            // valid audiences for tokens minted by the native SDKs.
            'client_ids' => array_values(array_filter(explode(',', (string) env('GOOGLE_OAUTH_CLIENT_IDS', '')))),
            'jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs',
            'issuers' => ['https://accounts.google.com', 'accounts.google.com'],
        ],
        'apple' => [
            // The iOS bundle identifier (and Services ID if Sign in with
            // Apple on web is ever added).
            'client_ids' => array_values(array_filter(explode(',', (string) env('APPLE_SIGNIN_CLIENT_IDS', '')))),
            'jwks_url' => 'https://appleid.apple.com/auth/keys',
            'issuers' => ['https://appleid.apple.com'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Memory Packs (paid extra event media) — foundation only
    |--------------------------------------------------------------------------
    |
    | `media_entitlements` rows add images/videos on top of the free tier per
    | participation. OFF until a real Memory Pack product exists in the store
    | — never a guessed price. When on, a paid order item for a product of
    | type `memory_pack` would grant rows; today only staff can grant them.
    */
    'memory_packs' => [
        'enabled' => (bool) env('FINISHER_MEMORY_PACKS_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Load-test seed (tools/loadtest) — never used in production
    |--------------------------------------------------------------------------
    */
    'loadtest' => [
        'users' => (int) env('LOADTEST_USERS', 50),
        'password' => (string) env('LOADTEST_PASSWORD', 'loadtest-password'),
    ],
];
