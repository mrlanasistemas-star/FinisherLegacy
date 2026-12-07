# Hard-goods studio renders (three.js)

Portarretrato inteligente and Tarjeta de ánimo NFC, drawn in the same family as the redesigned Legacy Tag: carbon-twill and forged-carbon prints, chamfered-octagon rose-gold rims, the rose-gold FL monogram, the NFC wave and spaced "FINISHER LEGACY" caps.

Regenerate: `node tools/renders/hardgoods3d/render.mjs [portarretrato|tarjeta-animo[:angle]] [--out-png <dir>]`. `FL_FAST=1` renders at half size, `FL_NO_WEBP=1` skips writing WebP (preview with `--out-png`). Needs Microsoft Edge (`FL_BROWSER` to use another Chromium), PHP with GD/WebP and `three` in node_modules — no network.

- `render.mjs` serves the repo root, opens `stage.html?product=…&angle=…` in headless Edge (WebGL through SwiftShader), renders 2400×3000 and writes 480/800/1200 WebP with `tools/renders/towebp.php`:
  - `public/images/products/portarretrato/v2/portarretrato-{hero,front,side,detail,scene}-{w}.webp`
  - `public/images/products/tarjeta-animo/tarjeta-animo-{hero,back,pair,detail,scene}-{w}.webp`
  It only writes those names; older images are never touched.
- `studio.js`: self-contained studio (softbox environment, VSM key light, contact shadow, auto-framing, paper backdrop as scene background) plus the family kit (`Print` with rose-gold foil as real metal via roughness/metalness maps, carbon textures, monogram, NFC icon, spaced caps, wood).
- `portarretrato.js`, `tarjeta-animo.js`: one scene each; `build(kit, angle)` returns `{ object, view, studio }`. `studio.set = 'scene'` uses the module's own set (shelf + wall, oak table + phone) instead of the studio floor.
- The store uses the 1200 px files through `catalog:publish-portrait-frame` and `catalog:publish-cheer-card` (which copy them to the public disk and only replace the old concept image, never an admin photo).
