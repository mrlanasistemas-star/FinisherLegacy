# Product studio renders (three.js)

Regenerate: `node tools/renders/products3d/render.mjs [racepack|trisuit|chill-band|visor|cap|jersey[:angle]] [--out-png <dir>] [--no-webp]`. Needs Microsoft Edge or Chrome (any Chromium; WebGL through SwiftShader, no GPU needed), PHP with GD/WebP and `three` in node_modules — no network.

| Env | Effect |
| --- | --- |
| `FL_BROWSER` | path to the browser exe. Default: first found of Edge (`C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe`, `C:/Program Files/…`), Chrome, then macOS/Linux paths |
| `FL_FAST=1` | half size (1200×1500) and 4 samples — quick look while iterating |
| `FL_SAMPLES=n` | accumulation passes (default 12; 1 = single pass) |
| `FL_AO=0` | turn the ambient-occlusion pass off |
| `FL_VERSION` | output generation suffix (default `v2`). Empty is refused unless `FL_OVERWRITE=1`: the unversioned files are the first-generation renders and must not be overwritten |

Typical loop: `FL_FAST=1 node tools/renders/products3d/render.mjs cap:hero --no-webp --out-png <tmp dir>` and look at the PNG; drop `FL_FAST`/`--no-webp` for the final files.

## How it works

- `render.mjs` serves the repo root on a random local port, opens `stage.html?product=…&angle=…` in headless Edge over CDP, renders at 2400×3000 and encodes 480/800/1200 WebP into `public/media/products/concepts/` with `tools/renders/towebp.php` (2× supersampling). Hero → `{product}-v2-{w}.webp`, other angles → `{product}-v2-{angle}-{w}.webp`.
- `lib.js` (shared, also imported by other render folders — only add to its API):
  - studio: paper cyclorama + feathered softbox PMREM environment, key light whose position is jittered over a disc on every **accumulation pass** (real area-light penumbrae) with sub-pixel camera jitter (supersampling), rim light, blurred contact shadow (edge-faded), PCF floor shadow, **GTAO** ambient occlusion on the product, ACES, composite over the paper backdrop with grain against banding. `studio` options a scene can return: `key`, `keyDir`, `keySize`, `rim`, `rimDir`, `fillLight`, `exposure`, `env`, `envIntensity`, `float`, `floorShadow`, `contactOpacity`, `contactBlur`, `ao`, `aoRadius`, `aoStrength`.
  - fabrics: procedural tileable normal/height maps — `ripstop`, `knit`, `jersey`, `hexMesh`, `twill`, `pique`, `terry`; `patch()` adds triplanar normal mapping + GLSL hooks (colour, roughness, bump height, AO, sheen) on object-space position; `NOISE_GLSL` has value noise plus `flStitch()` (dashed thread) and `flSeam()` (seam ridge + grooves) for those hooks.
  - details: `stitchLine()` (real thread geometry along a curve), `embroidery()` + `embroideryMaterial()` (satin-stitch relief from a logo canvas), `decal()`, `logoCanvas()` (the FL monogram `public/images/brand/logo/fl-monograma.png`, optionally `twoTone` thread/print colours or `knockout`), `focusBox()` (invisible framing target for detail shots).
  - geometry: sweeps, rounded sections, parametric surfaces, `flipFaces()`, an SDF mesher (surface nets), auto-framing, ray projection helpers.
- One module per product, each exporting `build(lib, angle)` → `{ object, view, studio }`:
  - `racepack.js` (store slug `racepack`) · `trisuit.js` (`trisuit`) · `chill-band.js` (`chill-band`)
  - `visor.js` (`visera-fl`) and `cap.js` (`gorra-fl`) share `headwear.js` (head ellipse, pre-curved bill with stitch rows, twill/thread/gold materials)
  - `jersey.js` (`jersey-fl`) — SDF ghost-mannequin shell like the trisuit
- The angles rendered per product are listed in `PRODUCTS` in `render.mjs`; the ones the store shows are in `config/finisher.php` → `product_concepts.*` (`key` = file prefix, `angles` = extra gallery images with Spanish alt text), read by `Product::conceptGallery()`. A real photo uploaded in admin always replaces these.
- The first generation (`racepack-1200.webp`, `cap-1200.webp`, `socks-…`, `backpack-…`, etc.) is kept on disk untouched.
