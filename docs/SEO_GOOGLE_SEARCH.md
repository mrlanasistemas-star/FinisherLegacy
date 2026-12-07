# SEO y Google Search Console

Cómo queda preparado el sitio para Google y qué hacer, paso a paso, para
darlo de alta en Search Console después de desplegar.

---

## 1. Qué hace el sitio por sí solo

| Pieza | Dónde | Qué hace |
|---|---|---|
| Indexación por entorno | `config/seo.php`, `App\Support\Seo\Seo` | Solo `APP_ENV=production` se indexa. Cualquier otro entorno (local, staging, VPS de pruebas) responde `X-Robots-Tag: noindex, nofollow`, imprime `<meta name="robots" content="noindex, nofollow">` y su `robots.txt` es `Disallow: /`. `SEO_INDEXABLE=true/false` lo fuerza. |
| Páginas privadas | `App\Http\Middleware\AddRobotsHeader` | En producción, `noindex, nofollow` en todo lo que pide sesión (cuenta, admin, operador, ajustes…), en las rutas privadas de `config/i18n.php` (`prefix.except`: login, `/t/`, `/mi-legacy`, carrito, checkout…) y en `config('seo.noindex_paths')` (búsqueda, activar, mis pedidos, pagos, ánimo…). |
| `robots.txt` | `RobotsController` (ruta `/robots.txt`) | Se genera con `APP_URL`: bloquea admin/auth/cuenta/checkout/API/tags y apunta a `/sitemap.xml`. Ya no existe `public/robots.txt` (si existiera, el servidor web lo serviría en lugar de la ruta). |
| `sitemap.xml` | `SitemapController` | Páginas públicas, tienda, catálogo, categorías, colecciones publicadas, productos activos y eventos publicados, con `lastmod` y alternativas `hreflang` es-MX / en-US / x-default. Caché HTTP de 1 h. |
| Canonical | `Seo::canonical()` → prop compartida `seo.canonical` → `SeoHead.vue` | URL absoluta con `APP_URL`, en el idioma de la página, sin query string (salvo `?page=N`). Sale en el HTML del servidor. |
| Título, descripción, OG, Twitter | `SeoHead.vue` en cada página pública | Inertia SSR los imprime en el `<head>`. Las metas por defecto del Blade (`resources/views/app.blade.php`) solo salen si la página no trae las suyas: nunca hay dos descripciones. `og:image` siempre absoluta. |
| hreflang | `resources/views/i18n/head.blade.php` | es-MX, en-US y x-default en páginas públicas. |
| JSON-LD | Blade + `resources/js/lib/seo/structuredData.ts` | `Organization` + `WebSite` en todas las páginas; `Product` (precio en MXN, disponibilidad real, marca, imágenes) + `BreadcrumbList` en cada producto; `BreadcrumbList` en catálogo/categorías; `SportsEvent`/colección donde ya existía. Sin reseñas ni calificaciones inventadas. |
| Verificación | `GOOGLE_SITE_VERIFICATION` | Si tiene valor, imprime `<meta name="google-site-verification" content="…">`. Vacío = no se imprime. |

### SSR (importante)

Google ve el título, la descripción y el JSON-LD de cada página **sin
ejecutar JavaScript** solo si el servidor SSR de Inertia está corriendo
(`config/inertia.php` → `ssr.enabled = true`, puerto 13714). Sin él, el HTML
inicial trae las metas por defecto, el canonical y `robots`, pero el título y
la descripción propios llegan hasta que corre el JS (Google los ve en la
segunda fase de renderizado, más lenta). Por eso el despliegue compila
también el bundle SSR y lo deja bajo Supervisor (sección 4).

---

## 2. Dar de alta el sitio en Search Console

1. Entra a <https://search.google.com/search-console> con la cuenta de Google
   de la empresa.
2. **Agregar propiedad** → elige una de dos:
   - **Dominio** (`finisherlegacy.com`, recomendado: cubre `www`, `http` y
     `https`). Solo se verifica por **DNS**: Google da un registro
     `TXT` tipo `google-site-verification=XXXX`. Agrégalo en el proveedor
     del dominio (zona DNS → registro TXT en `@`), espera a que propague
     (minutos a unas horas) y pulsa **Verificar**. Compruébalo con
     `dig TXT finisherlegacy.com +short`.
   - **Prefijo de URL** (`https://finisherlegacy.com/`). Método **Etiqueta
     HTML**: copia solo el valor de `content="…"` y ponlo en el `.env` del
     VPS:
     ```dotenv
     GOOGLE_SITE_VERIFICATION=XXXXXXXXXXXXXXXXXXXX
     ```
     Luego `php artisan config:cache` y pulsa **Verificar**. No borres la
     variable después: Google revisa la verificación periódicamente.
3. **Sitemaps** → escribe `sitemap.xml` → **Enviar**. Debe quedar en
   estado *Correcto* con el número de URLs descubiertas.
4. **Inspección de URL** → pega la portada, `/tienda`, un producto
   (`/tienda/<slug>`) y una colección (`/colecciones/<slug>`):
   - *Probar URL publicada* → *Ver página probada* → **HTML**: deben verse
     `<title>`, `<meta name="description">`, `<link rel="canonical">` y los
     `application/ld+json`.
   - Si todo está bien, **Solicitar indexación** (hay un límite diario; úsalo
     solo para las páginas principales).
5. **Configuración → Usuarios y permisos**: agrega a quien deba recibir los
   avisos.
6. Opcional: valida los datos estructurados en
   <https://search.google.com/test/rich-results> con la URL de un producto
   (debe detectar *Producto* y *Ruta de navegación*).

---

## 3. Qué revisar después de cada despliegue

```bash
APP=https://finisherlegacy.com

# 1) robots: Allow + Disallow de privados + Sitemap con el dominio real
curl -s $APP/robots.txt

# 2) sitemap válido y con productos/colecciones
curl -s $APP/sitemap.xml | head -20
curl -s $APP/sitemap.xml | grep -c '<url>'

# 3) páginas públicas SIN noindex (no debe imprimir nada)
curl -sI $APP/ | grep -i x-robots-tag
curl -s  $APP/ | grep -i 'name="robots"'

# 4) privadas CON noindex
curl -sI $APP/login | grep -i x-robots-tag      # noindex, nofollow

# 5) SSR vivo: el título de la página y el JSON-LD del producto en el HTML
curl -s $APP/tienda | grep -o '<title[^<]*'
curl -s $APP/tienda/<slug-de-un-producto> | grep -c 'application/ld+json'   # 2 (sitio + producto)
curl -s $APP/tienda | grep -o '<link rel="canonical"[^>]*>'

# 6) verificación (si se usa el método de etiqueta)
curl -s $APP/ | grep google-site-verification

# 7) caché de assets
curl -sI $APP/build/manifest.json | grep -i cache-control      # no-cache
curl -sI "$APP/build/assets/$(curl -s $APP/build/manifest.json | grep -o 'app-[^"]*\.js' | head -1)" | grep -i 'cache-control\|content-encoding'
```

Si el paso 3 muestra `noindex`, revisa `APP_ENV=production` y que
`SEO_INDEXABLE` esté vacío o en `true`, y vuelve a `php artisan config:cache`.

En Search Console, durante las primeras semanas: **Páginas** (motivos de
exclusión; las privadas deben salir como *Excluida por la etiqueta noindex*
o *Bloqueada por robots.txt*, es lo esperado), **Sitemaps**, **Experiencia →
Métricas web principales** y **Mejoras → Productos / Rutas de navegación**.

---

## 4. Comandos en el VPS

### 4.1 Variables (`.env`)

```dotenv
APP_ENV=production
APP_URL=https://finisherlegacy.com
SEO_INDEXABLE=
GOOGLE_SITE_VERIFICATION=        # solo si se verifica con etiqueta HTML
```

### 4.2 Compilar con SSR y cachear

```bash
npm ci
npm run build:ssr                  # build del cliente + bootstrap/ssr/app.js
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan inertia:stop-ssr || true   # Supervisor lo vuelve a levantar con el bundle nuevo
```

### 4.3 Supervisor para el SSR

`/etc/supervisor/conf.d/finisher-ssr.conf`:

```ini
[program:finisher-ssr]
command=php /var/www/finisher/artisan inertia:start-ssr
directory=/var/www/finisher
user=finisher
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
redirect_stderr=true
stdout_logfile=/var/www/finisher/storage/logs/ssr.log
```

```bash
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status finisher-ssr
php artisan inertia:check-ssr            # SSR server is running
```

(Ajusta rutas y usuario a los del servidor; ver `docs/DEPLOYMENT.md`.)

### 4.4 Nginx: caché y compresión

`public/.htaccess` ya trae lo equivalente para Apache. En Nginx, dentro
del `server {}` del sitio:

```nginx
# Compresión (gzip siempre; brotli si el módulo ngx_brotli está instalado)
gzip on;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_vary on;
gzip_types text/plain text/css text/xml application/javascript application/json
           application/xml application/manifest+json image/svg+xml;
# brotli on; brotli_comp_level 5; brotli_types <los mismos tipos>;

# Assets de Vite con hash en el nombre: un año, inmutables
location ^~ /build/assets/ {
    expires 1y;
    add_header Cache-Control "public, max-age=31536000, immutable";
    access_log off;
    try_files $uri =404;
}

# El manifest decide qué archivos cargar: nunca en caché
location = /build/manifest.json {
    add_header Cache-Control "no-cache";
    try_files $uri =404;
}

# Imágenes, renders y medios públicos (sin hash): una semana
location ~* ^/(images|media)/.*\.(webp|avif|png|jpe?g|svg|gif|mp4|glb)$ {
    add_header Cache-Control "public, max-age=604800, stale-while-revalidate=86400";
    access_log off;
    try_files $uri =404;
}
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

`robots.txt` y `sitemap.xml` los genera Laravel: no debe existir
`public/robots.txt` ni `public/sitemap.xml`, y Nginx debe pasarlos a PHP
(el `try_files $uri $uri/ /index.php?$query_string;` estándar lo hace).

---

## 5. Métricas web principales (Core Web Vitals)

Lo que ya está hecho a favor de LCP / CLS / INP:

- Solo se precargan 3 archivos de fuente (Manrope 400/600, Montserrat 600) y
  todas usan `font-display: swap` con fuentes de respaldo ajustadas.
- El chunk de entrada ya no incluye el panel de administración, la tarjeta de
  login ni el marco de ajustes (~53 kB gzip menos en cada página pública).
- three.js, model-viewer, Leaflet, Pusher y Stripe se cargan solo donde se
  usan y de forma diferida; la mascota 3D espera al `load` y a un hilo
  libre, y con ahorro de datos o 3G se queda en imagen.
- Imágenes de producto con `srcset` 480/800/1200, `width`/`height`
  (sin saltos de diseño) y `fetchpriority="high"` en la primera fila.
- `/tienda` cachea sus secciones un minuto por idioma.

Dónde medir en producción: Search Console → *Métricas web principales*
(datos reales de Chrome, tardan ~28 días en llenarse) y
<https://pagespeed.web.dev/> con la portada, `/tienda` y un producto.
