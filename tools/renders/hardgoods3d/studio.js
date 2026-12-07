/**
 * Self-contained studio for the hard-goods renders (frame, cheer card):
 * renderer, softbox environment, VSM key light, blurred contact shadow,
 * auto-framing, the paper backdrop as the scene background (so acrylic
 * transmission refracts it), plus the Finisher Legacy "family" kit shared
 * with the NFC tag: carbon twill and forged-carbon prints, rose-gold foil
 * (metalness/roughness maps), brushed rose-gold metal, the FL monogram,
 * the NFC wave icon and spaced "FINISHER LEGACY" caps.
 *
 * Scene modules export `build(kit, angle)` → { object, view, studio }.
 * Units are metres.
 */
import * as THREE from 'three';
import { HorizontalBlurShader } from 'three/addons/shaders/HorizontalBlurShader.js';
import { VerticalBlurShader } from 'three/addons/shaders/VerticalBlurShader.js';

export { THREE };

export const PAPER_TOP = '#F4F1EA';
export const PAPER_BOTTOM = '#ECE7DC';
/** Rose-gold metal (F0) and the foil gradient stops used on prints. */
export const ROSE = '#E6BFA3';
export const ROSE_STOPS = ['#F3D9C6', '#D7A588', '#B98266', '#E9C2A6', '#C8977B'];
export const CHAMPAGNE = '#C9AE8B';
export const FONT = '"Bahnschrift", "Segoe UI", sans-serif';

// --- deterministic noise -----------------------------------------------------
export function rng(seed = 1) {
    let s = seed >>> 0;

    return () => {
        s = (s + 0x6d2b79f5) >>> 0;
        let t = s;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

const hash2 = (x, y) => {
    let h = Math.imul(x | 0, 374761393) + Math.imul(y | 0, 668265263);
    h = Math.imul(h ^ (h >>> 13), 1274126177);

    return ((h ^ (h >>> 16)) >>> 0) / 4294967296;
};

/** 2D value noise in [0, 1], tileable when `period` is given. */
export function vnoise(x, y, period = 0) {
    const xi = Math.floor(x);
    const yi = Math.floor(y);
    const fx = x - xi;
    const fy = y - yi;
    const w = (i) => (period ? ((i % period) + period) % period : i);
    const s = (t) => t * t * (3 - 2 * t);
    const a = hash2(w(xi), w(yi));
    const b = hash2(w(xi + 1), w(yi));
    const c = hash2(w(xi), w(yi + 1));
    const d = hash2(w(xi + 1), w(yi + 1));

    return a + (b - a) * s(fx) + (c - a) * s(fy) + (a - b - c + d) * s(fx) * s(fy);
}

export function fbm(x, y, oct = 4, period = 0) {
    let a = 0.5;
    let sum = 0;
    let p = period;

    for (let i = 0; i < oct; i++) {
        sum += a * vnoise(x, y, p);
        x *= 2;
        y *= 2;
        p *= 2;
        a *= 0.5;
    }

    return sum / (1 - Math.pow(0.5, oct));
}

// --- canvas helpers ------------------------------------------------------------
export function canvas(w, h = w) {
    const c = document.createElement('canvas');
    c.width = w;
    c.height = h;

    return c;
}

export function textureFrom(c, srgb = true, repeat = false) {
    const t = new THREE.CanvasTexture(c);
    t.colorSpace = srgb ? THREE.SRGBColorSpace : THREE.NoColorSpace;
    t.anisotropy = 16;

    if (repeat) {
        t.wrapS = t.wrapT = THREE.RepeatWrapping;
    }

    return t;
}

const images = new Map();

export async function loadImage(url) {
    if (!images.has(url)) {
        const img = new Image();
        img.src = url;
        images.set(url, img.decode().then(() => img));
    }

    return images.get(url);
}

/** The FL monogram (champagne metal with carbon inlays, transparent PNG). */
export const monogram = () => loadImage('/public/images/brand/logo/fl-monograma.png');

/**
 * 2/2 twill carbon weave as a tileable canvas: tows alternate direction in
 * the stepped diagonal pattern, each tow shaded across its width with fine
 * fibre streaks; horizontal tows catch more light than vertical ones (the
 * anisotropic "flip" real carbon shows under a key light).
 */
export function carbonTwill({ size = 1024, tows = 16, dark = 9, light = 62, contrast = 0.55, seed = 3 } = {}) {
    const c = canvas(size);
    const g = c.getContext('2d');
    const img = g.createImageData(size, size);
    const t = size / tows;
    const r = rng(seed);
    const towTone = Array.from({ length: tows * tows }, () => 0.85 + r() * 0.3);

    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            const i = Math.floor(x / t);
            const j = Math.floor(y / t);
            const u = (x % t) / t;
            const v = (y % t) / t;
            const horizontal = ((((i - j) % 4) + 4) % 4) < 2;
            const across = horizontal ? v : u;
            const along = horizontal ? x / size : y / size;
            const round = Math.pow(Math.sin(Math.PI * across), 0.6);
            const fibre = 0.75 + 0.25 * vnoise(across * 38 + (horizontal ? 0 : 50), along * 3 * tows, 0);
            const flip = horizontal ? 1 : contrast;
            const gap = Math.min(1, Math.min(across, 1 - across) * 14);
            const k = round * fibre * flip * towTone[(j % tows) * tows + (i % tows)] * gap;
            const val = dark + (light - dark) * k;
            const o = (y * size + x) * 4;
            img.data[o] = val;
            img.data[o + 1] = val;
            img.data[o + 2] = val * 1.04;
            img.data[o + 3] = 255;
        }
    }

    g.putImageData(img, 0, 0);

    return c;
}

/** Forged (chopped) carbon: overlapping glossy flakes with fibre streaks. */
export function forgedCarbon({ w = 1024, h = 1024, flakes = 1400, scale = 1, seed = 11, base = '#0b0b0c', tone: toneScale = 1 } = {}) {
    const c = canvas(w, h);
    const g = c.getContext('2d');
    const r = rng(seed);
    g.fillStyle = base;
    g.fillRect(0, 0, w, h);
    const unit = Math.max(w, h) / 1024;

    for (let n = 0; n < flakes; n++) {
        const x = r() * w;
        const y = r() * h;
        const len = (40 + r() * 120) * unit * scale;
        const wid = (12 + r() * 34) * unit * scale;
        const a = r() * Math.PI;
        const tone = (10 + Math.pow(r(), 2.2) * 70) * toneScale;
        g.save();
        g.translate(x, y);
        g.rotate(a);
        g.globalAlpha = 0.75 + r() * 0.25;
        // irregular flake outline
        g.beginPath();
        const pts = 7;

        for (let k = 0; k < pts; k++) {
            const th = (k / pts) * Math.PI * 2;
            const rr = 0.75 + r() * 0.35;
            g.lineTo(Math.cos(th) * len * 0.5 * rr, Math.sin(th) * wid * 0.5 * rr);
        }

        g.closePath();
        const lg = g.createLinearGradient(0, -wid / 2, 0, wid / 2);
        lg.addColorStop(0, `rgb(${tone * 0.6},${tone * 0.6},${tone * 0.63})`);
        lg.addColorStop(0.5, `rgb(${tone},${tone},${tone * 1.04})`);
        lg.addColorStop(1, `rgb(${tone * 0.55},${tone * 0.55},${tone * 0.58})`);
        g.fillStyle = lg;
        g.fill();
        g.clip();
        g.globalAlpha = 0.25;
        g.strokeStyle = `rgb(${tone * 1.5},${tone * 1.5},${tone * 1.55})`;
        g.lineWidth = 0.8 * unit;

        for (let s = -wid / 2; s < wid / 2; s += 2.2 * unit) {
            g.beginPath();
            g.moveTo(-len / 2, s + (r() - 0.5));
            g.lineTo(len / 2, s + (r() - 0.5));
            g.stroke();
        }

        g.restore();
    }

    return c;
}

/** Fills a 2D context with a rose-gold foil gradient across the given box. */
export function roseGradient(g, x0, y0, x1, y1, stops = ROSE_STOPS) {
    const lg = g.createLinearGradient(x0, y0, x1, y1);
    stops.forEach((s, i) => lg.addColorStop(i / (stops.length - 1), s));

    return lg;
}

/** Draws the NFC wave icon (dot + three arcs opening to the right). */
export function nfcIcon(g, x, y, size, { lineWidth = size * 0.09 } = {}) {
    g.save();
    g.lineCap = 'round';
    g.lineWidth = lineWidth;
    g.beginPath();
    g.arc(x, y, lineWidth * 0.75, 0, Math.PI * 2);
    g.fill();

    for (let k = 1; k <= 3; k++) {
        g.beginPath();
        g.arc(x - size * 0.1, y, size * 0.17 * k + size * 0.05, -0.75, 0.75);
        g.stroke();
    }

    g.restore();
}

/**
 * A printed surface: albedo + a packed roughness (G) / metalness (B) map,
 * so rose-gold foil areas render as real metal. `foil(draw)` stamps any
 * shape drawn by `draw(ctx)` as foil; `ink(draw)` prints it flat.
 */
export class Print {
    constructor(w, h, { rough = 0.42, foilRough = 0.24 } = {}) {
        this.w = w;
        this.h = h;
        this.color = canvas(w, h);
        this.mr = canvas(w, h);
        this.g = this.color.getContext('2d');
        this.m = this.mr.getContext('2d');
        this.rough = rough;
        this.foilRough = foilRough;
        this.m.fillStyle = `rgb(0,${Math.round(rough * 255)},0)`;
        this.m.fillRect(0, 0, w, h);
    }

    /** Flat ink (no change to roughness/metalness unless `rough` is given). */
    ink(draw, rough = null) {
        draw(this.g);

        if (rough !== null) {
            const mask = this.mask(draw);
            this.stamp(mask, `rgb(0,${Math.round(rough * 255)},0)`);
        }
    }

    mask(draw) {
        const c = canvas(this.w, this.h);
        const g = c.getContext('2d');
        g.fillStyle = g.strokeStyle = '#fff';
        draw(g);

        return c;
    }

    stamp(mask, fill, target = this.m) {
        const c = canvas(this.w, this.h);
        const g = c.getContext('2d');
        g.drawImage(mask, 0, 0);
        g.globalCompositeOperation = 'source-in';
        g.fillStyle = fill;
        g.fillRect(0, 0, this.w, this.h);
        target.drawImage(c, 0, 0);
    }

    /** Rose-gold foil: gradient albedo, metal, low roughness. */
    foil(draw, { box = [0, 0, this.w, this.h], stops = ROSE_STOPS, rough = this.foilRough } = {}) {
        const mask = this.mask(draw);
        this.stamp(mask, roseGradient(this.g, ...box, stops), this.g);
        this.stamp(mask, `rgb(0,${Math.round(rough * 255)},255)`);
    }

    /** The FL monogram: its champagne parts become foil, its carbon inlays ink. */
    async logo(x, y, w, { tint = true, rough = this.foilRough } = {}) {
        const img = await monogram();
        const h = (w * img.height) / img.width;
        const c = canvas(Math.ceil(w), Math.ceil(h));
        const g = c.getContext('2d');
        g.drawImage(img, 0, 0, w, h);

        if (tint) {
            // warm the champagne towards rose gold, keeping its shading
            g.globalCompositeOperation = 'multiply';
            g.fillStyle = '#F6D6C6';
            g.fillRect(0, 0, w, h);
            g.globalCompositeOperation = 'destination-in';
            g.drawImage(img, 0, 0, w, h);
        }

        this.g.drawImage(c, x, y);
        const px = g.getImageData(0, 0, c.width, c.height);
        const mc = canvas(c.width, c.height);
        const mg = mc.getContext('2d');
        const out = mg.createImageData(c.width, c.height);

        for (let i = 0; i < px.data.length; i += 4) {
            const lum = (px.data[i] + px.data[i + 1] + px.data[i + 2]) / 3;
            const a = px.data[i + 3];
            const metal = lum > 90 ? 255 : 0;
            out.data[i + 1] = metal ? rough * 255 : this.rough * 0.8 * 255;
            out.data[i + 2] = metal;
            out.data[i + 3] = a;
        }

        mg.putImageData(out, 0, 0);
        this.m.drawImage(mc, x, y);

        return { w, h };
    }

    material(extra = {}) {
        return new THREE.MeshPhysicalMaterial({
            map: textureFrom(this.color),
            roughnessMap: textureFrom(this.mr, false),
            metalnessMap: textureFrom(this.mr, false),
            roughness: 1,
            metalness: 1,
            clearcoat: 0.35,
            clearcoatRoughness: 0.22,
            ...extra,
        });
    }
}

/** Letter-spaced caps. */
export function spaced(g, text, x, y, { size, weight = 600, spacing = 0.32, align = 'center', italic = false, stretch = 'normal' } = {}) {
    g.save();
    g.font = `${italic ? 'italic ' : ''}${stretch !== 'normal' ? stretch + ' ' : ''}${weight} ${size}px ${FONT}`;
    g.letterSpacing = `${size * spacing}px`;
    g.textBaseline = 'middle';
    // trailing letter-spacing shifts centred text right; compensate
    const width = g.measureText(text).width - size * spacing;
    const x0 = align === 'center' ? x - width / 2 : align === 'right' ? x - width : x;
    g.textAlign = 'left';
    g.fillText(text, x0, y);
    g.restore();

    return width;
}

/** Procedural wood (straight grain along x), tileable enough for a table top. */
export function wood({ size = 1024, base = [186, 146, 104], seed = 4 } = {}) {
    const c = canvas(size);
    const g = c.getContext('2d');
    const img = g.createImageData(size, size);

    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            const u = x / size;
            const v = y / size;
            const warp = fbm(u * 3, v * 3, 3, 3) * 0.6;
            const grain = fbm(u * 3, v * 90 + warp * 3, 4, 0);
            const ring = 0.5 + 0.5 * Math.sin((v * 22 + warp * 2 + fbm(u * 2, v * 3, 2, 2) * 1.5) * Math.PI);
            const k = 0.84 + 0.1 * grain + 0.05 * Math.pow(ring, 3) - 0.05 * vnoise(u * 6, v * 700, 0);
            const o = (y * size + x) * 4;
            img.data[o] = base[0] * k;
            img.data[o + 1] = base[1] * k;
            img.data[o + 2] = base[2] * k;
            img.data[o + 3] = 255;
        }
    }

    g.putImageData(img, 0, 0);

    return c;
}

// --- materials -----------------------------------------------------------------
export function roseMetal({ roughness = 0.3, anisotropy = 0.6, rotation = 0, color = ROSE } = {}) {
    return new THREE.MeshPhysicalMaterial({ color, metalness: 1, roughness, anisotropy, anisotropyRotation: rotation, clearcoat: 0.2, clearcoatRoughness: 0.2 });
}

export function carbonMaterial({ tile = 0.03, tows = 16, clearcoat = 0.9, roughness = 0.42, seed = 3 } = {}) {
    const map = textureFrom(carbonTwill({ tows, seed }), true, true);
    map.repeat.set(1 / tile, 1 / tile);

    return new THREE.MeshPhysicalMaterial({ map, roughness, metalness: 0.15, clearcoat, clearcoatRoughness: 0.12 });
}

// --- geometry ------------------------------------------------------------------
/** Octagon with chamfered corners (the Legacy Tag silhouette), centred. */
export function chamferShape(w, h, c, round = 0) {
    const s = new THREE.Shape();
    const pts = [
        [-w / 2 + c, -h / 2], [w / 2 - c, -h / 2], [w / 2, -h / 2 + c], [w / 2, h / 2 - c],
        [w / 2 - c, h / 2], [-w / 2 + c, h / 2], [-w / 2, h / 2 - c], [-w / 2, -h / 2 + c],
    ];

    if (!round) {
        pts.forEach(([x, y], i) => (i ? s.lineTo(x, y) : s.moveTo(x, y)));
        s.closePath();

        return s;
    }

    // soften every vertex with a small arc
    const n = pts.length;

    for (let i = 0; i < n; i++) {
        const p = new THREE.Vector2(...pts[i]);
        const a = new THREE.Vector2(...pts[(i + n - 1) % n]).sub(p).normalize();
        const b = new THREE.Vector2(...pts[(i + 1) % n]).sub(p).normalize();
        const p1 = p.clone().addScaledVector(a, round);
        const p2 = p.clone().addScaledVector(b, round);
        i ? s.lineTo(p1.x, p1.y) : s.moveTo(p1.x, p1.y);
        s.quadraticCurveTo(p.x, p.y, p2.x, p2.y);
    }

    s.closePath();

    return s;
}

export function roundedShape(w, h, r) {
    const s = new THREE.Shape();
    s.moveTo(-w / 2 + r, -h / 2);
    s.lineTo(w / 2 - r, -h / 2);
    s.quadraticCurveTo(w / 2, -h / 2, w / 2, -h / 2 + r);
    s.lineTo(w / 2, h / 2 - r);
    s.quadraticCurveTo(w / 2, h / 2, w / 2 - r, h / 2);
    s.lineTo(-w / 2 + r, h / 2);
    s.quadraticCurveTo(-w / 2, h / 2, -w / 2, h / 2 - r);
    s.lineTo(-w / 2, -h / 2 + r);
    s.quadraticCurveTo(-w / 2, -h / 2, -w / 2 + r, -h / 2);

    return s;
}

/** Flat cap for a shape with UVs normalised to its w × h box (0..1). */
export function capGeometry(shape, w, h, segments = 24) {
    const geo = new THREE.ShapeGeometry(shape, segments);
    const p = geo.attributes.position;
    const uv = geo.attributes.uv;

    for (let i = 0; i < p.count; i++) {
        uv.setXY(i, p.getX(i) / w + 0.5, p.getY(i) / h + 0.5);
    }

    return geo;
}

/** Path of a shape outline in canvas pixels (for printing the same silhouette). */
export function shapePath(g, shape, w, h, px, py, inset = 0) {
    const pts = shape.getPoints(24);
    const sx = (px - inset * 2) / w;
    const sy = (py - inset * 2) / h;
    g.beginPath();
    pts.forEach((p, i) => {
        const x = inset + (p.x + w / 2) * sx;
        const y = inset + (h / 2 - p.y) * sy;
        i ? g.lineTo(x, y) : g.moveTo(x, y);
    });
    g.closePath();
}

// --- studio --------------------------------------------------------------------
function studioEnvironment(renderer, { key = 7, rim = 9, fill = 1.6, top = 3, warm = [1, 0.98, 0.95], front = null } = {}) {
    const env = new THREE.Scene();
    const room = new THREE.SphereGeometry(20, 64, 32);
    const col = [];
    const p = room.attributes.position;

    for (let i = 0; i < p.count; i++) {
        const y = p.getY(i) / 20;
        const v = y > 0 ? 0.42 + y * 0.25 : 0.42 + y * 0.3;
        col.push(v, v * 0.98, v * 0.94);
    }

    room.setAttribute('color', new THREE.Float32BufferAttribute(col, 3));
    env.add(new THREE.Mesh(room, new THREE.MeshBasicMaterial({ side: THREE.BackSide, vertexColors: true })));
    const box = (w, h, pos, intensity, tint = [1, 1, 1]) => {
        const m = new THREE.Mesh(new THREE.PlaneGeometry(w, h), new THREE.MeshBasicMaterial({ color: new THREE.Color(tint[0] * intensity, tint[1] * intensity, tint[2] * intensity), side: THREE.DoubleSide }));
        m.position.set(...pos);
        m.lookAt(0, 0.5, 0);
        env.add(m);
    };
    box(7, 9, [-9, 7, 9], key, warm); // big key softbox, front-left high
    box(3, 12, [11, 4, -6], rim, [1, 0.97, 0.92]); // right rim strip
    box(3, 12, [-11, 4, -7], rim * 0.7, [0.95, 0.97, 1]); // left rim strip
    box(6, 10, [10, 3, 8], fill); // fill card
    box(10, 10, [0, 16, 0], top); // overhead
    if ((front ?? fill * 1.4) > 0) {
        box(14, 2.2, [0, 3, 14], front ?? fill * 1.4); // long front strip: a clean highlight line on glossy faces
    }
    const pmrem = new THREE.PMREMGenerator(renderer);
    const tex = pmrem.fromScene(env, 0.035).texture;
    pmrem.dispose();

    return tex;
}

class ContactShadow {
    constructor(renderer, size, { darkness = 1.5, blur = 2.4, opacity = 0.7, res = 1024, height = 0.5 } = {}) {
        this.renderer = renderer;
        this.group = new THREE.Group();
        this.rt = new THREE.WebGLRenderTarget(res, res);
        this.rtBlur = new THREE.WebGLRenderTarget(res, res);
        this.rt.texture.generateMipmaps = this.rtBlur.texture.generateMipmaps = false;
        const geo = new THREE.PlaneGeometry(size, size).rotateX(Math.PI / 2);
        this.plane = new THREE.Mesh(geo, new THREE.MeshBasicMaterial({ map: this.rt.texture, opacity, transparent: true, depthWrite: false, toneMapped: false }));
        this.plane.renderOrder = 1;
        this.plane.scale.y = -1;
        this.plane.userData.noFrame = true;
        this.blurPlane = new THREE.Mesh(geo);
        this.blurPlane.visible = false;
        this.blurPlane.userData.noFrame = true;
        this.group.add(this.plane, this.blurPlane);
        this.cam = new THREE.OrthographicCamera(-size / 2, size / 2, size / 2, -size / 2, 0, height);
        this.cam.rotation.x = Math.PI / 2;
        this.group.add(this.cam);
        this.depth = new THREE.MeshDepthMaterial();
        this.depth.onBeforeCompile = (shader) => {
            shader.uniforms.darkness = { value: darkness };
            shader.fragmentShader = `uniform float darkness;\n${shader.fragmentShader.replace('gl_FragColor = vec4( vec3( 1.0 - fragCoordZ ), opacity );', 'gl_FragColor = vec4( vec3( 0.0 ), pow( 1.0 - fragCoordZ, 1.6 ) * darkness );')}`;
        };
        this.depth.depthTest = this.depth.depthWrite = false;
        this.depth.side = THREE.DoubleSide;
        this.h = new THREE.ShaderMaterial(HorizontalBlurShader);
        this.v = new THREE.ShaderMaterial(VerticalBlurShader);
        this.h.depthTest = this.v.depthTest = false;
        this.blur = blur;
        this.res = res;
    }

    blurOnce(amount) {
        const r = this.renderer;
        this.blurPlane.visible = true;
        this.blurPlane.material = this.h;
        this.h.uniforms.tDiffuse.value = this.rt.texture;
        this.h.uniforms.h.value = amount / this.res;
        r.setRenderTarget(this.rtBlur);
        r.render(this.blurPlane, this.cam);
        this.blurPlane.material = this.v;
        this.v.uniforms.tDiffuse.value = this.rtBlur.texture;
        this.v.uniforms.v.value = amount / this.res;
        r.setRenderTarget(this.rt);
        r.render(this.blurPlane, this.cam);
        this.blurPlane.visible = false;
    }

    update(scene) {
        const r = this.renderer;
        const hidden = [];
        const bg = scene.background;
        scene.background = null;
        scene.traverse((o) => {
            if (o.userData.noContactShadow && o.visible) {
                o.visible = false;
                hidden.push(o);
            }
        });
        this.plane.visible = false;
        scene.overrideMaterial = this.depth;
        const clear = r.getClearAlpha();
        r.setClearAlpha(0);
        r.setRenderTarget(this.rt);
        r.clear();
        r.render(scene, this.cam);
        scene.overrideMaterial = null;
        this.blurOnce(this.blur);
        this.blurOnce(this.blur * 0.6);
        this.blurOnce(this.blur * 2);
        this.blurOnce(this.blur * 0.4);
        r.setRenderTarget(null);
        r.setClearAlpha(clear);
        this.plane.visible = true;
        hidden.forEach((o) => (o.visible = true));
        scene.background = bg;
    }
}

function collectPoints(root) {
    const pts = [];
    root.updateMatrixWorld(true);
    root.traverse((o) => {
        if (!o.isMesh || !o.visible || o.userData.noFrame) {
            return;
        }

        const p = o.geometry.attributes.position;
        const step = Math.max(1, Math.floor(p.count / 6000));

        for (let i = 0; i < p.count; i += step) {
            pts.push(new THREE.Vector3().fromBufferAttribute(p, i).applyMatrix4(o.matrixWorld));
        }
    });

    return pts;
}

/** Auto-frames `focus` (or the object) from an azimuth/elevation, filling `fill` of the frame. */
function frame(camera, object, { azimuth = 0, elevation = 0.1, fov = 24, fill = 0.8, offsetX = 0, offsetY = 0.03, aspect, focus = null, target: fixedTarget = null, distance = null }) {
    camera.fov = fov;
    camera.aspect = aspect;
    camera.updateProjectionMatrix();
    const pts = collectPoints(focus ?? object);
    const box = new THREE.Box3().setFromPoints(pts);
    const target = fixedTarget ? new THREE.Vector3(...fixedTarget) : box.getCenter(new THREE.Vector3());
    const dir = new THREE.Vector3(Math.sin(azimuth) * Math.cos(elevation), Math.sin(elevation), Math.cos(azimuth) * Math.cos(elevation));

    if (distance) {
        camera.position.copy(target).addScaledVector(dir, distance);
        camera.lookAt(target);

        return;
    }

    let dist = box.getSize(new THREE.Vector3()).length() * 2;

    for (let it = 0; it < 14; it++) {
        camera.position.copy(target).addScaledVector(dir, dist);
        camera.lookAt(target);
        camera.updateMatrixWorld();
        let x0 = Infinity;
        let x1 = -Infinity;
        let y0 = Infinity;
        let y1 = -Infinity;

        for (const p of pts) {
            const q = p.clone().project(camera);
            x0 = Math.min(x0, q.x);
            x1 = Math.max(x1, q.x);
            y0 = Math.min(y0, q.y);
            y1 = Math.max(y1, q.y);
        }

        const right = new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld, 0);
        const up = new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld, 1);
        const halfH = Math.tan(THREE.MathUtils.degToRad(fov / 2)) * dist;
        const halfW = halfH * aspect;
        target.addScaledVector(right, ((x0 + x1) / 2 + offsetX) * halfW).addScaledVector(up, ((y0 + y1) / 2 + offsetY) * halfH);
        const ext = Math.max((x1 - x0) / 2 / fill, (y1 - y0) / 2 / fill);
        dist *= 0.5 + 0.5 * ext;
    }

    camera.position.copy(target).addScaledVector(dir, dist);
    camera.lookAt(target);
}

function paperBackground(width, height, { top = PAPER_TOP, bottom = PAPER_BOTTOM } = {}) {
    const c = canvas(width, height);
    const g = c.getContext('2d');
    const lin = g.createLinearGradient(0, 0, 0, height);
    lin.addColorStop(0, top);
    lin.addColorStop(1, bottom);
    g.fillStyle = lin;
    g.fillRect(0, 0, width, height);
    const rad = g.createRadialGradient(width * 0.5, height * 0.42, 0, width * 0.5, height * 0.42, height * 0.62);
    rad.addColorStop(0, 'rgba(255,253,248,0.55)');
    rad.addColorStop(1, 'rgba(255,253,248,0)');
    g.fillStyle = rad;
    g.fillRect(0, 0, width, height);
    const vig = g.createRadialGradient(width * 0.5, height * 0.5, height * 0.35, width * 0.5, height * 0.5, height * 0.85);
    vig.addColorStop(0, 'rgba(120,100,70,0)');
    vig.addColorStop(1, 'rgba(120,100,70,0.07)');
    g.fillStyle = vig;
    g.fillRect(0, 0, width, height);

    return textureFrom(c);
}

/**
 * Renders a scene module. `studio.set === 'studio'` (default) drops the
 * object on an invisible floor that only receives shadows, over the paper
 * backdrop; `'scene'` uses the module's own set (walls, shelf, table) and
 * frames `view.focus`.
 */
export async function renderScene(mod, angle, width, height) {
    const renderer = new THREE.WebGLRenderer({ antialias: true, alpha: false, preserveDrawingBuffer: true });
    renderer.setPixelRatio(1);
    renderer.setSize(width, height, false);
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = THREE.VSMShadowMap;
    document.body.appendChild(renderer.domElement);

    const kit = await import('./studio.js');
    const { object, view, studio = {} } = await mod.build(kit, angle);
    const isStudio = (studio.set ?? 'studio') === 'studio';
    renderer.toneMappingExposure = studio.exposure ?? 1.0;
    const scene = new THREE.Scene();
    scene.environment = studioEnvironment(renderer, studio.env);
    scene.environmentIntensity = studio.envIntensity ?? 1;
    scene.background = studio.background ?? paperBackground(width, height, studio.paper);
    scene.add(object);

    if (isStudio) {
        object.updateMatrixWorld(true);
        const bb = new THREE.Box3().setFromObject(object, true);
        object.position.y -= bb.min.y - (studio.float ?? 0);
    }

    object.updateMatrixWorld(true);
    const focusRoot = view.focus ?? object;
    const fpts = collectPoints(focusRoot);
    const fbox = new THREE.Box3().setFromPoints(fpts);
    const size = fbox.getSize(new THREE.Vector3());
    const span = studio.span ?? Math.max(size.x, size.z, size.y * 0.6);

    object.traverse((o) => {
        if (o.isMesh) {
            o.castShadow = o.userData.castShadow ?? true;
            o.receiveShadow = o.userData.receiveShadow ?? true;
        }
    });

    const center = studio.lightTarget ? new THREE.Vector3(...studio.lightTarget) : fbox.getCenter(new THREE.Vector3());
    const key = new THREE.DirectionalLight(studio.keyColor ?? 0xfff6ea, studio.key ?? 1.6);
    const keyDir = new THREE.Vector3(...(studio.keyDir ?? [-0.8, 1.6, 1.1])).normalize();
    key.position.copy(center).addScaledVector(keyDir, span * 4);
    key.target.position.copy(center);
    scene.add(key.target);
    key.castShadow = true;
    key.shadow.mapSize.set(4096, 4096);
    key.shadow.radius = studio.shadowRadius ?? 18;
    key.shadow.blurSamples = 25;
    key.shadow.bias = studio.shadowBias ?? -0.0004;
    key.shadow.normalBias = studio.normalBias ?? 0.002;
    const sc = key.shadow.camera;
    const ext = studio.shadowExtent ?? span * 1.6;
    sc.left = sc.bottom = -ext;
    sc.right = sc.top = ext;
    sc.near = span * 0.5;
    sc.far = span * 9;
    scene.add(key);
    const rim = new THREE.DirectionalLight(0xf2ecff, studio.rim ?? 1.0);
    rim.position.copy(center).add(new THREE.Vector3(...(studio.rimDir ?? [1.2, 1.0, -1.4])).multiplyScalar(span * 4));
    rim.target.position.copy(center);
    scene.add(rim, rim.target);

    for (const extra of studio.lights ?? []) {
        scene.add(extra);
    }

    if (isStudio) {
        const floor = new THREE.Mesh(new THREE.PlaneGeometry(span * 14, span * 14).rotateX(-Math.PI / 2), new THREE.ShadowMaterial({ opacity: studio.floorShadow ?? 0.16, color: 0x3a2f20 }));
        floor.receiveShadow = true;
        floor.castShadow = false;
        floor.userData.noFrame = floor.userData.noContactShadow = true;
        scene.add(floor);
    }

    if (studio.contact !== false) {
        const contact = new ContactShadow(renderer, studio.contactSize ?? span * 2.6, {
            height: studio.contactHeight ?? Math.max(size.y * 0.35, 0.05) + (studio.float ?? 0),
            blur: studio.contactBlur ?? 2.4,
            opacity: studio.contactOpacity ?? 0.72,
        });
        contact.group.position.set(...(studio.contactAt ?? [0, 0.0005, 0]));
        scene.add(contact.group);
        contact.update(scene);
    }

    const camera = new THREE.PerspectiveCamera(view.fov ?? 24, width / height, 0.005, 100);
    frame(camera, object, { aspect: width / height, ...view });
    renderer.render(scene, camera);

    // fine grain so gradients don't band after WebP encoding
    const out = canvas(width, height);
    const g = out.getContext('2d');
    g.drawImage(renderer.domElement, 0, 0);

    if (studio.vignette) {
        const vig = g.createRadialGradient(width * 0.5, height * 0.5, height * 0.3, width * 0.5, height * 0.5, height * 0.85);
        vig.addColorStop(0, 'rgba(40,30,20,0)');
        vig.addColorStop(1, `rgba(40,30,20,${studio.vignette})`);
        g.fillStyle = vig;
        g.fillRect(0, 0, width, height);
    }

    const img = g.getImageData(0, 0, width, height);
    const r = rng(99);

    for (let i = 0; i < img.data.length; i += 4) {
        const n = (r() - 0.5) * 3;
        img.data[i] += n;
        img.data[i + 1] += n;
        img.data[i + 2] += n;
    }

    g.putImageData(img, 0, 0);

    return out.toDataURL('image/png');
}
