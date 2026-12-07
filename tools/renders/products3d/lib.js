/**
 * Shared studio for the product renders: renderer, softbox environment,
 * area-light shadows accumulated over several passes (+ sub-pixel jitter),
 * screen-space AO, auto-framing, procedural fabric textures (ripstop, knit,
 * jersey, hex mesh, twill, piqué, terry), stitching (shader + thread
 * geometry), satin-stitch embroidery, a triplanar/bump material patcher and
 * an SDF mesher (surface nets). Each product module exports
 * `build(lib, angle)` returning { object, view, studio? } — see racepack.js.
 * The exported API only grows: other render folders import this file.
 */
import * as THREE from 'three';
import { HorizontalBlurShader } from 'three/addons/shaders/HorizontalBlurShader.js';
import { VerticalBlurShader } from 'three/addons/shaders/VerticalBlurShader.js';

export { THREE };

export const GOLD = new THREE.Color('#C9A45C');
export const PAPER_TOP = '#F4F1EA';
export const PAPER_BOTTOM = '#ECE7DC';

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

const perm = (() => {
    const r = rng(7);
    const p = [...Array(256).keys()];

    for (let i = 255; i > 0; i--) {
        const j = Math.floor(r() * (i + 1));
        [p[i], p[j]] = [p[j], p[i]];
    }

    return Uint8Array.from([...p, ...p]);
})();
const fade = (t) => t * t * t * (t * (t * 6 - 15) + 10);
const grad3 = (h, x, y, z) => {
    const u = h < 8 ? x : y;
    const v = h < 4 ? y : h === 12 || h === 14 ? x : z;

    return ((h & 1) ? -u : u) + ((h & 2) ? -v : v);
};

/** Classic 3D Perlin noise in [-1, 1]. */
export function noise3(x, y, z) {
    const X = Math.floor(x) & 255;
    const Y = Math.floor(y) & 255;
    const Z = Math.floor(z) & 255;
    x -= Math.floor(x);
    y -= Math.floor(y);
    z -= Math.floor(z);
    const u = fade(x);
    const v = fade(y);
    const w = fade(z);
    const A = perm[X] + Y;
    const AA = perm[A] + Z;
    const AB = perm[A + 1] + Z;
    const B = perm[X + 1] + Y;
    const BA = perm[B] + Z;
    const BB = perm[B + 1] + Z;
    const L = (a, b, t) => a + t * (b - a);

    return L(
        L(L(grad3(perm[AA] & 15, x, y, z), grad3(perm[BA] & 15, x - 1, y, z), u), L(grad3(perm[AB] & 15, x, y - 1, z), grad3(perm[BB] & 15, x - 1, y - 1, z), u), v),
        L(L(grad3(perm[AA + 1] & 15, x, y, z - 1), grad3(perm[BA + 1] & 15, x - 1, y, z - 1), u), L(grad3(perm[AB + 1] & 15, x, y - 1, z - 1), grad3(perm[BB + 1] & 15, x - 1, y - 1, z - 1), u), v),
        w,
    );
}

export function fbm3(x, y, z, oct = 4) {
    let a = 0.5;
    let s = 0;

    for (let i = 0; i < oct; i++) {
        s += a * noise3(x, y, z);
        x *= 2.03;
        y *= 2.03;
        z *= 2.03;
        a *= 0.5;
    }

    return s;
}

// --- procedural textures -----------------------------------------------------
/**
 * Builds a tileable height field (fn(x, y) over integer pixels of an N×N
 * tile) and returns { normal, height } textures; normal is a tangent-space
 * normal map, height is a greyscale CanvasTexture (usable as roughness/AO).
 */
export function heightTextures(N, fn, strength = 2) {
    const h = new Float32Array(N * N);

    for (let y = 0; y < N; y++) {
        for (let x = 0; x < N; x++) {
            h[y * N + x] = fn(x, y);
        }
    }

    let min = Infinity;
    let max = -Infinity;

    for (const v of h) {
        min = Math.min(min, v);
        max = Math.max(max, v);
    }

    const nc = document.createElement('canvas');
    nc.width = nc.height = N;
    const hc = document.createElement('canvas');
    hc.width = hc.height = N;
    const nd = nc.getContext('2d').createImageData(N, N);
    const hd = hc.getContext('2d').createImageData(N, N);
    const at = (x, y) => h[((y + N) % N) * N + ((x + N) % N)];

    for (let y = 0; y < N; y++) {
        for (let x = 0; x < N; x++) {
            const dx = (at(x + 1, y) - at(x - 1, y)) * strength;
            const dy = (at(x, y + 1) - at(x, y - 1)) * strength;
            const l = Math.hypot(dx, dy, 1);
            const i = (y * N + x) * 4;
            nd.data[i] = ((-dx / l) * 0.5 + 0.5) * 255;
            nd.data[i + 1] = ((dy / l) * 0.5 + 0.5) * 255;
            nd.data[i + 2] = ((1 / l) * 0.5 + 0.5) * 255;
            nd.data[i + 3] = 255;
            const g = ((h[y * N + x] - min) / (max - min || 1)) * 255;
            hd.data[i] = hd.data[i + 1] = hd.data[i + 2] = g;
            hd.data[i + 3] = 255;
        }
    }

    nc.getContext('2d').putImageData(nd, 0, 0);
    hc.getContext('2d').putImageData(hd, 0, 0);
    const wrap = (c) => {
        const t = new THREE.CanvasTexture(c);
        t.wrapS = t.wrapT = THREE.RepeatWrapping;
        t.anisotropy = 16;
        t.colorSpace = THREE.NoColorSpace;

        return t;
    };

    return { normal: wrap(nc), height: wrap(hc) };
}

/** Ripstop nylon: fine plain weave with a raised double-thread grid. */
export function ripstop(N = 512, grid = 32) {
    const r = rng(3);
    const jitter = new Float32Array(N * N).map(() => r());

    return heightTextures(N, (x, y) => {
        const cx = Math.floor(x / 4);
        const cy = Math.floor(y / 4);
        const over = (cx + cy) & 1;
        const weave = over ? Math.sin((Math.PI * ((x % 4) + 0.5)) / 4) : Math.sin((Math.PI * ((y % 4) + 0.5)) / 4);
        const gx = x % grid;
        const gy = y % grid;
        const line = (g) => (g < 2 ? 0.5 : g < 4 ? 0.42 : 0);

        return weave * 0.35 + Math.max(line(gx), line(gy)) + jitter[y * N + x] * 0.12;
    }, 1.6);
}

/** Stockinette knit: interlocking V loops, columns along x. */
export function knit(N = 512, cols = 16, rows = 22) {
    const cw = N / cols;
    const rh = N / rows;
    const r = rng(11);
    const jitter = new Float32Array(N * N).map(() => r());

    return heightTextures(N, (x, y) => {
        const lx = (x % cw) / cw;
        const ly = (y % rh) / rh;
        const side = lx < 0.5 ? lx * 2 : (1 - lx) * 2; // 0 at column edge, 1 at centre
        const v = ly - side * 0.55;
        const loop = Math.max(0, Math.sin(Math.PI * (((v % 1) + 1) % 1)));
        const legs = Math.sin(Math.PI * (lx < 0.5 ? lx * 2 : lx * 2 - 1));

        return loop * 0.7 * Math.pow(legs, 0.6) + jitter[y * N + x] * 0.08;
    }, 3);
}

/** Lycra / compression jersey: very fine tricot ribs with soft noise. */
export function jersey(N = 512) {
    const r = rng(5);
    const jitter = new Float32Array(N * N).map(() => r());

    return heightTextures(N, (x, y) => {
        const rib = Math.sin((x / N) * Math.PI * 2 * 96 + Math.sin((y / N) * Math.PI * 2 * 128) * 0.6);
        const course = Math.sin((y / N) * Math.PI * 2 * 128);

        return rib * 0.5 + course * 0.2 + jitter[y * N + x] * 0.15;
    }, 1.2);
}

/** Hex stretch mesh: height field + alpha-like hole mask. */
export function hexMesh(N = 512, cells = 16) {
    const s = N / cells;
    const holeAt = (x, y) => {
        const qx = x / s;
        const qy = y / (s * 0.866);
        const row = Math.floor(qy);
        const off = row & 1 ? 0.5 : 0;
        const cx = Math.floor(qx - off) + off + 0.5;
        let best = 9;

        for (const [dx, dy] of [[0, 0], [1, 0], [-1, 0], [0.5, 1], [-0.5, 1], [0.5, -1], [-0.5, -1]]) {
            const hx = cx + dx;
            const hy = row + 0.5 + dy;
            best = Math.min(best, Math.hypot(qx - hx, (qy - hy) * 0.866));
        }

        return best;
    };

    return heightTextures(N, (x, y) => {
        const d = holeAt(x, y);

        return d < 0.3 ? -1 : Math.min(1, (d - 0.3) * 4);
    }, 1.2);
}

/** Cotton / poly twill: diagonal wales (caps, sweatbands). */
export function twill(N = 512, wales = 48) {
    const r = rng(17);
    const jitter = new Float32Array(N * N).map(() => r());

    return heightTextures(N, (x, y) => {
        const d = ((x + y) / N) * wales;
        const wale = Math.sin(Math.PI * 2 * d) * 0.5 + 0.5;
        const yarn = Math.sin((Math.PI * 2 * (x - y) * wales * 1.5) / N) * 0.15;

        return wale ** 1.4 + yarn + jitter[y * N + x] * 0.12;
    }, 1.4);
}

/** Piqué / bird's-eye knit of technical jerseys: tiny raised cells. */
export function pique(N = 512, cells = 64) {
    const r = rng(23);
    const jitter = new Float32Array(N * N).map(() => r());
    const s = N / cells;

    return heightTextures(N, (x, y) => {
        const row = Math.floor(y / s);
        const ox = row & 1 ? s / 2 : 0;
        const lx = (((x + ox) % s) / s) - 0.5;
        const ly = ((y % s) / s) - 0.5;
        const cell = Math.max(0, 1 - Math.hypot(lx * 1.15, ly) * 2.2);

        return Math.sqrt(cell) * 0.8 + jitter[y * N + x] * 0.1;
    }, 1.5);
}

/** Terry loops (sweatbands): dense random bumps. */
export function terry(N = 256) {
    const r = rng(29);
    const h = new Float32Array(N * N);

    for (let k = 0; k < N * N * 0.06; k++) {
        const cx = r() * N;
        const cy = r() * N;
        const rad = 1.4 + r() * 1.6;

        for (let y = Math.floor(cy - rad); y <= cy + rad; y++) {
            for (let x = Math.floor(cx - rad); x <= cx + rad; x++) {
                const d = Math.hypot(x - cx, y - cy) / rad;

                if (d < 1) {
                    const i = ((y + N) % N) * N + ((x + N) % N);
                    h[i] = Math.max(h[i], Math.sqrt(1 - d * d));
                }
            }
        }
    }

    return heightTextures(N, (x, y) => h[y * N + x], 2.2);
}

/** Shared GLSL: value noise + stitch helpers for patch() hooks. */
export const NOISE_GLSL = `
float flHash(vec3 p) { p = fract(p * 0.3183099 + 0.1); p *= 17.0; return fract(p.x * p.y * p.z * (p.x + p.y + p.z)); }
float flVnoise(vec3 x) { vec3 i = floor(x); vec3 f = fract(x); f = f * f * (3.0 - 2.0 * f);
  return mix(mix(mix(flHash(i), flHash(i + vec3(1,0,0)), f.x), mix(flHash(i + vec3(0,1,0)), flHash(i + vec3(1,1,0)), f.x), f.y),
             mix(mix(flHash(i + vec3(0,0,1)), flHash(i + vec3(1,0,1)), f.x), mix(flHash(i + vec3(0,1,1)), flHash(i + vec3(1,1,1)), f.x), f.y), f.z); }
// dashed thread: across = signed distance (m) from the stitch line, along =
// arc position (m); pitch = stitch length; returns 0..1 thread coverage
float flStitch(float across, float along, float pitch, float width) {
    float f = fract(along / pitch);
    float dash = smoothstep(0.0, 0.12, f) * smoothstep(0.78, 0.62, f);
    float body = 1.0 - smoothstep(width * 0.5, width * 0.5 + 0.00012, abs(across));
    return dash * body;
}
// a raised seam ridge with a soft groove on each side (height in metres)
float flSeam(float across, float width) {
    return 0.00025 * exp(-pow(across / width, 2.0)) - 0.00018 * exp(-pow((abs(across) - width * 1.6) / (width * 0.6), 2.0));
}
`;

/**
 * Real thread geometry along a curve: one small capsule per stitch, lying on
 * the surface. normalAt(t) → outward surface normal (Vector3) at curve
 * parameter t (or a constant Vector3). Returns an InstancedMesh.
 */
export function stitchLine(curve, { normalAt = new THREE.Vector3(0, 0, 1), pitch = 0.0032, length = 0.0021, radius = 0.00042, lift = 0.0002, color = '#C9A45C', material = null } = {}) {
    const count = Math.max(1, Math.floor(curve.getLength() / pitch));
    const geo = new THREE.CapsuleGeometry(radius, Math.max(0.0001, length - radius * 2), 3, 8);
    geo.scale(1, 1, 0.6);
    const mat = material ?? new THREE.MeshPhysicalMaterial({ color, roughness: 0.42, sheen: 1, sheenColor: new THREE.Color(color), sheenRoughness: 0.3 });
    const mesh = new THREE.InstancedMesh(geo, mat, count);
    const m = new THREE.Matrix4();
    const y = new THREE.Vector3();
    const z = new THREE.Vector3();
    const x = new THREE.Vector3();

    for (let i = 0; i < count; i++) {
        const t = (i + 0.5) / count;
        const p = curve.getPointAt(t);
        const n = typeof normalAt === 'function' ? normalAt(t, p) : normalAt;
        y.copy(curve.getTangentAt(t));
        z.copy(n).addScaledVector(y, -n.dot(y)).normalize();
        x.crossVectors(y, z).normalize();
        m.makeBasis(x, y, z).setPosition(p.x + z.x * (radius * 0.6 + lift), p.y + z.y * (radius * 0.6 + lift), p.z + z.z * (radius * 0.6 + lift));
        mesh.setMatrixAt(i, m);
    }

    mesh.userData.noFrame = true;
    mesh.userData.castShadow = false;

    return mesh;
}

/**
 * Satin-stitch embroidery from a logo canvas: { map, bump, alpha } canvases.
 * Threads run diagonally; the edges get a raised purl border.
 */
export function embroidery(src, { angle = 0.7, density = 0.012, border = 0.035 } = {}) {
    const w = src.width;
    const h = src.height;
    const mk = () => {
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;

        return c;
    };
    const sd = src.getContext('2d').getImageData(0, 0, w, h).data;
    // distance-to-edge (cheap chamfer) for the raised border
    const inside = new Float32Array(w * h);

    for (let i = 0; i < w * h; i++) {
        inside[i] = sd[i * 4 + 3] > 127 ? 1e6 : 0;
    }

    for (let pass = 0; pass < 2; pass++) {
        for (let y = 0; y < h; y++) {
            for (let x = 0; x < w; x++) {
                const yy = pass ? h - 1 - y : y;
                const xx = pass ? w - 1 - x : x;
                const i = yy * w + xx;

                if (inside[i] === 0) {
                    continue;
                }

                const dx = pass ? 1 : -1;
                const a = xx - dx >= 0 && xx - dx < w ? inside[i - dx] + 1 : 1;
                const b = yy - dx >= 0 && yy - dx < h ? inside[i - dx * w] + 1 : 1;
                inside[i] = Math.min(inside[i], a, b);
            }
        }
    }

    const bump = mk();
    const bd = bump.getContext('2d').createImageData(w, h);
    const ca = Math.cos(angle);
    const sa = Math.sin(angle);
    const pitch = Math.max(2, w * density);
    const bw = Math.max(2, w * border);
    const r = rng(31);

    for (let y = 0; y < h; y++) {
        for (let x = 0; x < w; x++) {
            const i = y * w + x;
            const d = inside[i];
            let v = 0;

            if (d > 0) {
                const across = (x * ca + y * sa) / pitch;
                const thread = 0.55 + 0.45 * Math.sin(Math.PI * (across % 1));
                const dome = Math.min(1, d / bw);
                const rim = d < bw ? 0.25 * Math.sin((Math.PI * d) / bw) : 0;
                v = (0.45 + 0.4 * Math.sqrt(dome)) * thread + rim + r() * 0.05;
            }

            const g = Math.max(0, Math.min(255, v * 255));
            bd.data[i * 4] = bd.data[i * 4 + 1] = bd.data[i * 4 + 2] = g;
            bd.data[i * 4 + 3] = 255;
        }
    }

    bump.getContext('2d').putImageData(bd, 0, 0);

    return { map: src, bump };
}

/**
 * Projects a decal (DecalGeometry) onto `mesh` at `point`, facing `normal`.
 * size = [width, height]; spin rotates it around the normal. The mesh must
 * not be transformed yet (its local space is used as world space).
 */
export async function decal(mesh, point, normal, size, material, { up = new THREE.Vector3(0, 1, 0), spin = 0, depth = 0.04 } = {}) {
    const { DecalGeometry } = await import('three/addons/geometries/DecalGeometry.js');
    mesh.updateMatrixWorld(true);
    const m = new THREE.Matrix4().lookAt(normal.clone(), new THREE.Vector3(), up);
    const orient = new THREE.Euler().setFromRotationMatrix(m.multiply(new THREE.Matrix4().makeRotationZ(spin)));
    const out = new THREE.Mesh(new DecalGeometry(mesh, point, orient, new THREE.Vector3(size[0], size[1], depth)), material);
    out.userData.noFrame = true;

    return out;
}

/** Embroidered-thread material from embroidery() canvases. */
export function embroideryMaterial({ map, bump }, { bumpScale = 1.2, roughness = 0.36, sheenColor = '#e9d3a3', metalness = 0.05 } = {}) {
    return new THREE.MeshPhysicalMaterial({
        map: textureFrom(map), bumpMap: textureFrom(bump, false), bumpScale, roughness, metalness,
        sheen: 1, sheenColor: new THREE.Color(sheenColor), sheenRoughness: 0.28,
        transparent: true, alphaTest: 0.4, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -4,
    });
}

/** Flip the triangle winding of a geometry (and recompute normals). */
export function flipFaces(g) {
    const ix = g.index.array;

    for (let t = 0; t < ix.length; t += 3) {
        [ix[t + 1], ix[t + 2]] = [ix[t + 2], ix[t + 1]];
    }

    g.index.needsUpdate = true;
    g.computeVertexNormals();

    return g;
}

export const CHAMPAGNE = '#C9AE8B';

/**
 * An invisible box parented to `parent` (so it follows the object's own
 * transforms and the drop to the floor) to use as view.focus.
 */
export function focusBox(parent, size, position) {
    const m = new THREE.Mesh(new THREE.BoxGeometry(...size), new THREE.MeshBasicMaterial({ visible: false }));
    m.position.set(...position);
    m.userData.castShadow = false;
    m.userData.noAO = true;
    parent.add(m);

    return m;
}

export function textureFrom(canvas, srgb = true) {
    const t = new THREE.CanvasTexture(canvas);
    t.colorSpace = srgb ? THREE.SRGBColorSpace : THREE.NoColorSpace;
    t.anisotropy = 16;

    return t;
}

export async function loadImage(url) {
    const img = new Image();
    img.src = url;
    await img.decode();

    return img;
}

const LOGOS = {
    gold: '/public/images/brand/logo/fl-monograma.png',
    monogram: '/public/images/brand/logo/fl-monograma.png',
};

/**
 * The FL monogram (public/images/brand/logo/fl-monograma.png: champagne
 * outline around carbon-black fills) as a padded canvas.
 *   color:    flat tint of the whole silhouette (print / embroidery colour)
 *   knockout: drop the dark carbon fills so only the champagne outline is
 *             left (reads as a gold outline mark on black fabric)
 *   twoTone:  [light, dark] flat colours for the outline and the fills
 *             (embroidery thread / screen print instead of the metal art)
 */
export async function logoCanvas({ tone = 'gold', pad = 0.08, height = 512, color = null, knockout = false, twoTone = null } = {}) {
    const img = await loadImage(LOGOS[tone] ?? LOGOS.gold);
    const ratio = img.width / img.height;
    const c = document.createElement('canvas');
    c.height = height;
    c.width = Math.round(height * ratio);
    const g = c.getContext('2d');
    const p = height * pad;
    g.drawImage(img, p * ratio, p, c.width - 2 * p * ratio, c.height - 2 * p);

    if (knockout) {
        const d = g.getImageData(0, 0, c.width, c.height);

        for (let i = 0; i < d.data.length; i += 4) {
            const l = (d.data[i] * 0.3 + d.data[i + 1] * 0.59 + d.data[i + 2] * 0.11) / 255;
            d.data[i + 3] *= Math.min(1, Math.max(0, (l - 0.22) / 0.18));
        }

        g.putImageData(d, 0, 0);
    }

    if (twoTone) {
        // flat thread / print colours: champagne outline + dark fill
        const [light, dark] = twoTone.map((c) => new THREE.Color(c));
        const d = g.getImageData(0, 0, c.width, c.height);

        for (let i = 0; i < d.data.length; i += 4) {
            const l = (d.data[i] * 0.3 + d.data[i + 1] * 0.59 + d.data[i + 2] * 0.11) / 255;
            const t = Math.min(1, Math.max(0, (l - 0.22) / 0.16));
            const col = dark.clone().lerp(light, t);
            d.data[i] = col.r * 255;
            d.data[i + 1] = col.g * 255;
            d.data[i + 2] = col.b * 255;
        }

        g.putImageData(d, 0, 0);
    }

    if (color) {
        g.globalCompositeOperation = 'source-in';
        g.fillStyle = color;
        g.fillRect(0, 0, c.width, c.height);
        g.globalCompositeOperation = 'source-over';
    }

    return c;
}

// --- material patcher ----------------------------------------------------------
/**
 * Adds world-space triplanar normal mapping (whiteout blend), plus optional
 * GLSL hooks evaluated on the object-space position (vWPos; vWN is the
 * world normal — patched meshes are never rotated):
 *   colorFn:  vec3 flColor(vec3 p, vec3 base)
 *   heightFn: float flHeight(vec3 p)            (bump via screen derivatives)
 *   roughFn:  float flRough(vec3 p, float r)
 *   extra:    helper GLSL prepended to the hooks
 */
export function patch(material, { normalTex = null, scale = 100, strength = 1, colorFn = null, heightFn = null, roughFn = null, aoFn = null, sheenFn = null, extra = '', bump = 1 } = {}) {
    material.onBeforeCompile = (shader) => {
        shader.uniforms.flNormal = { value: normalTex };
        shader.uniforms.flScale = { value: scale };
        shader.uniforms.flStrength = { value: strength };
        shader.uniforms.flBump = { value: bump };
        shader.vertexShader = shader.vertexShader
            .replace('#include <common>', '#include <common>\nvarying vec3 vWPos;\nvarying vec3 vWN;')
            .replace('#include <worldpos_vertex>', '#include <worldpos_vertex>\nvWPos = transformed;\nvWN = normalize(mat3(modelMatrix) * objectNormal);');
        const defs = `
varying vec3 vWPos;
varying vec3 vWN;
uniform sampler2D flNormal;
uniform float flScale;
uniform float flStrength;
uniform float flBump;
${extra}
${colorFn ?? ''}
${heightFn ?? ''}
${roughFn ?? ''}
${aoFn ?? ''}
${sheenFn ?? ''}
vec3 flTriplanar(vec3 p, vec3 n) {
    vec3 b = pow(abs(n), vec3(4.0)); b /= dot(b, vec3(1.0));
    vec3 tx = texture2D(flNormal, p.zy * flScale).xyz * 2.0 - 1.0;
    vec3 ty = texture2D(flNormal, p.xz * flScale).xyz * 2.0 - 1.0;
    vec3 tz = texture2D(flNormal, p.xy * flScale).xyz * 2.0 - 1.0;
    tx.xy *= flStrength; ty.xy *= flStrength; tz.xy *= flStrength;
    tx = vec3(tx.xy + n.zy, abs(tx.z) * n.x);
    ty = vec3(ty.xy + n.xz, abs(ty.z) * n.y);
    tz = vec3(tz.xy + n.xy, abs(tz.z) * n.z);
    return normalize(tx.zyx * b.x + ty.xzy * b.y + tz.xyz * b.z);
}
vec3 flPerturb(vec3 surfPos, vec3 n, float h, float fd) {
    vec3 sx = dFdx(surfPos); vec3 sy = dFdy(surfPos);
    vec3 r1 = cross(sy, n); vec3 r2 = cross(n, sx);
    float det = dot(sx, r1) * fd;
    vec3 grad = sign(det) * (dFdx(h) * r1 + dFdy(h) * r2);
    return normalize(abs(det) * n - grad);
}
`;
        let fs = shader.fragmentShader.replace('#include <common>', `#include <common>\n${defs}`);

        if (colorFn) {
            fs = fs.replace('#include <color_fragment>', '#include <color_fragment>\ndiffuseColor.rgb = flColor(vWPos, diffuseColor.rgb);');
        }

        if (roughFn) {
            fs = fs.replace('#include <roughnessmap_fragment>', '#include <roughnessmap_fragment>\nroughnessFactor = flRough(vWPos, roughnessFactor);');
        }

        let normalCode = '';

        if (normalTex) {
            normalCode += `{ vec3 wn = normalize(vWN) * faceDirection; wn = flTriplanar(vWPos, wn); normal = normalize((viewMatrix * vec4(wn, 0.0)).xyz); }\n`;
        }

        if (heightFn) {
            normalCode += 'normal = flPerturb(-vViewPosition, normal, flHeight(vWPos) * flBump, faceDirection);\n';
        }

        if (sheenFn) {
            fs = fs.replace('#include <lights_physical_fragment>', '#include <lights_physical_fragment>\nmaterial.sheenColor *= flSheen(vWPos);');
        }

        if (aoFn) {
            fs = fs.replace('#include <aomap_fragment>', '#include <aomap_fragment>\n{ float flAo = flOcclusion(vWPos); reflectedLight.indirectDiffuse *= flAo; reflectedLight.indirectSpecular *= flAo; reflectedLight.directDiffuse *= mix(1.0, flAo, 0.6); reflectedLight.directSpecular *= mix(1.0, flAo, 0.6); }');
        }

        fs = fs.replace('#include <normal_fragment_maps>', `#include <normal_fragment_maps>\n${normalCode}`);
        shader.fragmentShader = fs;
    };
    material.customProgramCacheKey = () => `${Math.random()}`;

    return material;
}

export function fabric({ color = '#141414', roughness = 0.82, sheen = 1, sheenColor = '#4a4a4a', sheenRoughness = 0.55, ...rest } = {}) {
    return new THREE.MeshPhysicalMaterial({ color, roughness, metalness: 0, sheen, sheenColor: new THREE.Color(sheenColor), sheenRoughness, ...rest });
}

export function goldMetal({ roughness = 0.28, clearcoat = 0.6 } = {}) {
    return new THREE.MeshPhysicalMaterial({ color: '#D9B46A', metalness: 1, roughness, clearcoat, clearcoatRoughness: 0.15 });
}

// --- geometry helpers ---------------------------------------------------------
/** Sweeps a 2D cross-section (array of [x, y], closed) along a curve with stable frames. */
export function sweep(curve, section, { segments = 200, closed = false, twist = () => 0, scale = () => 1, up = null } = {}) {
    const frames = curve.computeFrenetFrames(segments, closed);
    const pos = [];
    const uv = [];
    const idx = [];
    const ns = section.length;
    const rows = segments + (closed ? 0 : 1);
    const upV = up ? new THREE.Vector3(...up) : null;

    for (let i = 0; i < rows; i++) {
        const t = i / segments;
        const p = curve.getPointAt(Math.min(t, 1));
        const T = frames.tangents[i];
        let N;
        let B;

        if (upV) {
            B = new THREE.Vector3().crossVectors(T, upV).normalize();
            N = new THREE.Vector3().crossVectors(B, T).normalize();
        } else {
            N = frames.normals[i];
            B = frames.binormals[i];
        }

        const a = twist(t);
        const ca = Math.cos(a);
        const sa = Math.sin(a);
        const sc = scale(t);

        for (let j = 0; j <= ns; j++) {
            const [sx0, sy0] = section[j % ns];
            const sx = (sx0 * ca - sy0 * sa) * (Array.isArray(sc) ? sc[0] : sc);
            const sy = (sx0 * sa + sy0 * ca) * (Array.isArray(sc) ? sc[1] : sc);
            pos.push(p.x + N.x * sx + B.x * sy, p.y + N.y * sx + B.y * sy, p.z + N.z * sx + B.z * sy);
            uv.push(j / ns, t);
        }
    }

    const ringCount = closed ? rows : rows - 1;

    for (let i = 0; i < ringCount; i++) {
        const i2 = (i + 1) % rows;

        for (let j = 0; j < ns; j++) {
            const a = i * (ns + 1) + j;
            const b = i2 * (ns + 1) + j;
            idx.push(a, b, a + 1, b, b + 1, a + 1);
        }
    }

    // keep faces pointing away from the curve whatever the section winding is
    {
        const c = curve.getPointAt(0);
        let score = 0;

        for (let t = 0; t < ns * 6; t += 3) {
            const [a, b, d] = [idx[t], idx[t + 1], idx[t + 2]];
            const A = new THREE.Vector3(pos[a * 3], pos[a * 3 + 1], pos[a * 3 + 2]);
            const B = new THREE.Vector3(pos[b * 3], pos[b * 3 + 1], pos[b * 3 + 2]).sub(A);
            const D = new THREE.Vector3(pos[d * 3], pos[d * 3 + 1], pos[d * 3 + 2]).sub(A);
            score += B.cross(D).dot(A.clone().sub(c));
        }

        if (score < 0) {
            for (let t = 0; t < idx.length; t += 3) {
                [idx[t + 1], idx[t + 2]] = [idx[t + 2], idx[t + 1]];
            }
        }
    }

    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
    g.setAttribute('uv', new THREE.Float32BufferAttribute(uv, 2));
    g.setIndex(idx);
    g.computeVertexNormals();

    return g;
}

/** Rounded-rectangle cross-section (w × h, corner radius r). */
export function roundedRect(w, h, r, seg = 6) {
    const pts = [];
    const cs = [[w / 2 - r, h / 2 - r, 0], [-w / 2 + r, h / 2 - r, Math.PI / 2], [-w / 2 + r, -h / 2 + r, Math.PI], [w / 2 - r, -h / 2 + r, (3 * Math.PI) / 2]];

    for (const [cx, cy, a0] of cs) {
        for (let i = 0; i <= seg; i++) {
            const a = a0 + (i / seg) * (Math.PI / 2);
            pts.push([cx + Math.cos(a) * r, cy + Math.sin(a) * r]);
        }
    }

    return pts;
}

/** Rounded 2D shape for ExtrudeGeometry. */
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

/** Parametric surface f(u, v) -> [x,y,z] on a (nu × nv) grid; UVs in [0,1]. */
export function parametric(f, nu, nv, { wrapU = false } = {}) {
    const pos = [];
    const uv = [];
    const idx = [];

    for (let j = 0; j <= nv; j++) {
        for (let i = 0; i <= nu; i++) {
            const p = f(i / nu, j / nv);
            pos.push(p[0], p[1], p[2]);
            uv.push(i / nu, j / nv);
        }
    }

    for (let j = 0; j < nv; j++) {
        for (let i = 0; i < nu; i++) {
            const a = j * (nu + 1) + i;
            const b = a + nu + 1;
            idx.push(a, b, a + 1, b, b + 1, a + 1);
        }
    }

    let g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
    g.setAttribute('uv', new THREE.Float32BufferAttribute(uv, 2));
    g.setIndex(idx);

    if (wrapU) {
        // weld the seam so normals are continuous
        g.computeVertexNormals();
        const n = g.attributes.normal;

        for (let j = 0; j <= nv; j++) {
            const a = j * (nu + 1);
            const b = a + nu;
            const v = new THREE.Vector3(n.getX(a) + n.getX(b), n.getY(a) + n.getY(b), n.getZ(a) + n.getZ(b)).normalize();
            n.setXYZ(a, v.x, v.y, v.z);
            n.setXYZ(b, v.x, v.y, v.z);
        }
    } else {
        g.computeVertexNormals();
    }

    return g;
}

// --- SDF mesher (naive surface nets + projection) ----------------------------
export function sdfMesh(sdf, min, max, cell) {
    const nx = Math.ceil((max[0] - min[0]) / cell) + 1;
    const ny = Math.ceil((max[1] - min[1]) / cell) + 1;
    const nz = Math.ceil((max[2] - min[2]) / cell) + 1;
    const field = new Float32Array(nx * ny * nz);
    const I = (x, y, z) => (z * ny + y) * nx + x;

    for (let z = 0; z < nz; z++) {
        for (let y = 0; y < ny; y++) {
            for (let x = 0; x < nx; x++) {
                field[I(x, y, z)] = sdf(min[0] + x * cell, min[1] + y * cell, min[2] + z * cell);
            }
        }
    }

    const vid = new Int32Array(nx * ny * nz).fill(-1);
    const pos = [];
    const corners = [[0, 0, 0], [1, 0, 0], [0, 1, 0], [1, 1, 0], [0, 0, 1], [1, 0, 1], [0, 1, 1], [1, 1, 1]];
    const edges = [[0, 1], [2, 3], [4, 5], [6, 7], [0, 2], [1, 3], [4, 6], [5, 7], [0, 4], [1, 5], [2, 6], [3, 7]];
    const vals = new Float32Array(8);

    for (let z = 0; z < nz - 1; z++) {
        for (let y = 0; y < ny - 1; y++) {
            for (let x = 0; x < nx - 1; x++) {
                let mask = 0;

                for (let c = 0; c < 8; c++) {
                    vals[c] = field[I(x + corners[c][0], y + corners[c][1], z + corners[c][2])];

                    if (vals[c] < 0) {
                        mask |= 1 << c;
                    }
                }

                if (mask === 0 || mask === 255) {
                    continue;
                }

                let sx = 0;
                let sy = 0;
                let sz = 0;
                let n = 0;

                for (const [a, b] of edges) {
                    if ((vals[a] < 0) !== (vals[b] < 0)) {
                        const t = vals[a] / (vals[a] - vals[b]);
                        sx += corners[a][0] + t * (corners[b][0] - corners[a][0]);
                        sy += corners[a][1] + t * (corners[b][1] - corners[a][1]);
                        sz += corners[a][2] + t * (corners[b][2] - corners[a][2]);
                        n++;
                    }
                }

                vid[I(x, y, z)] = pos.length / 3;
                pos.push(min[0] + (x + sx / n) * cell, min[1] + (y + sy / n) * cell, min[2] + (z + sz / n) * cell);
            }
        }
    }

    const idx = [];
    const quad = (a, b, c, d, flip) => {
        if (a < 0 || b < 0 || c < 0 || d < 0) {
            return;
        }

        if (flip) {
            idx.push(a, c, b, a, d, c);
        } else {
            idx.push(a, b, c, a, c, d);
        }
    };

    for (let z = 1; z < nz - 1; z++) {
        for (let y = 1; y < ny - 1; y++) {
            for (let x = 1; x < nx - 1; x++) {
                const inside = field[I(x, y, z)] < 0;

                if (inside !== field[I(x + 1, y, z)] < 0) {
                    quad(vid[I(x, y - 1, z - 1)], vid[I(x, y, z - 1)], vid[I(x, y, z)], vid[I(x, y - 1, z)], !inside);
                }

                if (inside !== field[I(x, y + 1, z)] < 0) {
                    quad(vid[I(x - 1, y, z - 1)], vid[I(x - 1, y, z)], vid[I(x, y, z)], vid[I(x, y, z - 1)], !inside);
                }

                if (inside !== field[I(x, y, z + 1)] < 0) {
                    quad(vid[I(x - 1, y - 1, z)], vid[I(x, y - 1, z)], vid[I(x, y, z)], vid[I(x - 1, y, z)], !inside);
                }
            }
        }
    }

    // project vertices onto the exact surface and take normals from the gradient
    const e = cell * 0.25;
    const normals = new Float32Array(pos.length);

    for (let i = 0; i < pos.length; i += 3) {
        let [x, y, z] = [pos[i], pos[i + 1], pos[i + 2]];
        let gx = 0;
        let gy = 0;
        let gz = 0;

        for (let k = 0; k < 4; k++) {
            const d = sdf(x, y, z);
            gx = sdf(x + e, y, z) - sdf(x - e, y, z);
            gy = sdf(x, y + e, z) - sdf(x, y - e, z);
            gz = sdf(x, y, z + e) - sdf(x, y, z - e);
            const l2 = (gx * gx + gy * gy + gz * gz) / (4 * e * e) || 1;
            const step = d / l2 / (2 * e);

            if (k < 3) {
                const m = Math.min(1, cell / (Math.abs(step) * Math.hypot(gx, gy, gz) + 1e-12));
                x -= step * gx * m;
                y -= step * gy * m;
                z -= step * gz * m;
            }
        }

        const l = Math.hypot(gx, gy, gz) || 1;
        pos[i] = x;
        pos[i + 1] = y;
        pos[i + 2] = z;
        normals[i] = gx / l;
        normals[i + 1] = gy / l;
        normals[i + 2] = gz / l;
    }

    const g = new THREE.BufferGeometry();
    g.setAttribute('position', new THREE.Float32BufferAttribute(pos, 3));
    g.setAttribute('normal', new THREE.BufferAttribute(normals, 3));
    g.setIndex(idx);

    // make winding agree with the gradient normals
    const ix = g.index.array;
    const p = g.attributes.position.array;
    const A = new THREE.Vector3();
    const B = new THREE.Vector3();
    const C = new THREE.Vector3();

    for (let t = 0; t < ix.length; t += 3) {
        A.fromArray(p, ix[t] * 3);
        B.fromArray(p, ix[t + 1] * 3).sub(A);
        C.fromArray(p, ix[t + 2] * 3).sub(A);
        const fn = B.cross(C);
        const nn = normals[ix[t] * 3] * fn.x + normals[ix[t] * 3 + 1] * fn.y + normals[ix[t] * 3 + 2] * fn.z;

        if (nn < 0) {
            const tmp = ix[t + 1];
            ix[t + 1] = ix[t + 2];
            ix[t + 2] = tmp;
        }
    }

    return g;
}

export const smin = (a, b, k) => {
    const h = Math.max(k - Math.abs(a - b), 0) / k;

    return Math.min(a, b) - h * h * k * 0.25;
};

export const smax = (a, b, k) => -smin(-a, -b, k);

// --- studio -------------------------------------------------------------------
function studioEnvironment(renderer, { key = 7, rim = 9, fill = 1.6, top = 3, kicker = 0, floorBounce = 0.5 } = {}) {
    const env = new THREE.Scene();
    const room = new THREE.SphereGeometry(20, 96, 48);
    const col = [];
    const p = room.attributes.position;

    for (let i = 0; i < p.count; i++) {
        const y = p.getY(i) / 20;
        // warm paper cyclorama: brighter ceiling, a soft bounce from the floor
        const v = y > 0 ? 0.42 + y * 0.25 : 0.42 + y * 0.3 + Math.max(0, -y - 0.6) * floorBounce * 0.2;
        col.push(v * 1.0, v * 0.975, v * 0.93);
    }

    room.setAttribute('color', new THREE.Float32BufferAttribute(col, 3));
    env.add(new THREE.Mesh(room, new THREE.MeshBasicMaterial({ side: THREE.BackSide, vertexColors: true })));

    // softboxes with a gentle falloff toward their edges (reads as diffusion
    // fabric in reflections instead of hard white rectangles)
    const boxTex = (() => {
        const c = document.createElement('canvas');
        c.width = c.height = 128;
        const g = c.getContext('2d');
        const r = g.createRadialGradient(64, 64, 10, 64, 64, 92);
        r.addColorStop(0, '#fff');
        r.addColorStop(0.6, '#f2f2f2');
        r.addColorStop(1, '#3a3a3a');
        g.fillStyle = r;
        g.fillRect(0, 0, 128, 128);
        const t = new THREE.CanvasTexture(c);
        t.colorSpace = THREE.NoColorSpace;

        return t;
    })();
    const box = (w, h, pos, intensity, tint = [1, 1, 1]) => {
        const m = new THREE.Mesh(new THREE.PlaneGeometry(w, h), new THREE.MeshBasicMaterial({ map: boxTex, color: new THREE.Color(tint[0] * intensity, tint[1] * intensity, tint[2] * intensity), side: THREE.DoubleSide }));
        m.position.set(...pos);
        m.lookAt(0, 0.5, 0);
        env.add(m);
    };
    box(7, 9, [-9, 7, 9], key, [1, 0.98, 0.95]); // big key softbox, front-left high
    box(3, 12, [11, 4, -6], rim, [1, 0.97, 0.92]); // right rim strip
    box(3, 12, [-11, 4, -7], rim * 0.7, [0.95, 0.97, 1]); // left rim strip
    box(6, 10, [10, 3, 8], fill, [1, 1, 1]); // fill card
    box(10, 10, [0, 16, 0], top, [1, 1, 1]); // overhead

    if (kicker) {
        box(2.2, 7, [2, 1.5, -12], kicker, [1, 0.95, 0.86]); // low warm kicker behind
    }

    const pmrem = new THREE.PMREMGenerator(renderer);
    const tex = pmrem.fromScene(env, 0.035).texture;
    pmrem.dispose();

    return tex;
}

class ContactShadow {
    constructor(renderer, size, { darkness = 1.4, blur = 3.2, opacity = 0.6, res = 1024, height = 0.5 } = {}) {
        this.renderer = renderer;
        this.group = new THREE.Group();
        this.rt = new THREE.WebGLRenderTarget(res, res);
        this.rtBlur = new THREE.WebGLRenderTarget(res, res);
        this.rt.texture.generateMipmaps = this.rtBlur.texture.generateMipmaps = false;
        const geo = new THREE.PlaneGeometry(size, size).rotateX(Math.PI / 2);
        const mat = new THREE.MeshBasicMaterial({ map: this.rt.texture, opacity, transparent: true, depthWrite: false, toneMapped: false });
        // fade out toward the plane's border so the blur never shows a square edge
        mat.onBeforeCompile = (shader) => {
            shader.fragmentShader = shader.fragmentShader.replace('#include <map_fragment>', '#include <map_fragment>\ndiffuseColor.a *= smoothstep(0.5, 0.36, length(vMapUv - 0.5));');
        };
        this.plane = new THREE.Mesh(geo, mat);
        this.plane.renderOrder = 1;
        this.plane.scale.y = -1;
        this.blurPlane = new THREE.Mesh(geo);
        this.blurPlane.visible = false;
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
        // several widening passes ≈ a soft, physically plausible falloff
        this.blurOnce(this.blur);
        this.blurOnce(this.blur * 0.6);
        this.blurOnce(this.blur * 2);
        this.blurOnce(this.blur * 0.4);
        r.setRenderTarget(null);
        r.setClearAlpha(clear);
        this.plane.visible = true;
        hidden.forEach((o) => (o.visible = true));
    }
}

function frame(camera, object, { azimuth, elevation, fov, fill = 0.8, offsetY = 0.03, aspect, focus = null }) {
    camera.fov = fov;
    camera.aspect = aspect;
    camera.updateProjectionMatrix();
    const pts = [];
    object.updateMatrixWorld(true);
    focus?.updateMatrixWorld(true);
    (focus ?? object).traverse((o) => {
        if (!o.isMesh || !o.visible || o.userData.noFrame) {
            return;
        }

        const p = o.geometry.attributes.position;
        const step = Math.max(1, Math.floor(p.count / 6000));

        for (let i = 0; i < p.count; i += step) {
            pts.push(new THREE.Vector3().fromBufferAttribute(p, i).applyMatrix4(o.matrixWorld));
        }
    });
    const box = new THREE.Box3().setFromPoints(pts);
    const target = box.getCenter(new THREE.Vector3());
    const dir = new THREE.Vector3(Math.sin(azimuth) * Math.cos(elevation), Math.sin(elevation), Math.cos(azimuth) * Math.cos(elevation));
    let dist = box.getSize(new THREE.Vector3()).length() * 2;

    for (let it = 0; it < 12; it++) {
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

        // recentre: move target along camera right/up by the projected offset
        const right = new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld, 0);
        const up = new THREE.Vector3().setFromMatrixColumn(camera.matrixWorld, 1);
        const halfH = Math.tan(THREE.MathUtils.degToRad(fov / 2)) * dist;
        const halfW = halfH * aspect;
        target.addScaledVector(right, ((x0 + x1) / 2) * halfW).addScaledVector(up, ((y0 + y1) / 2 + offsetY) * halfH);
        const ext = Math.max((x1 - x0) / 2 / fill, (y1 - y0) / 2 / fill);
        dist *= 0.5 + 0.5 * ext;
    }

    camera.position.copy(target).addScaledVector(dir, dist);
    camera.lookAt(target);

    return { target, dist };
}

/** Low-discrepancy point in the unit disc (Halton 2/3 + concentric map). */
function discSample(i) {
    const halton = (n, b) => {
        let f = 1;
        let r = 0;

        for (let k = n; k > 0; k = Math.floor(k / b)) {
            f /= b;
            r += f * (k % b);
        }

        return r;
    };
    const a = 2 * halton(i + 1, 2) - 1;
    const b = 2 * halton(i + 1, 3) - 1;

    if (a === 0 && b === 0) {
        return [0, 0];
    }

    const [r, phi] = Math.abs(a) > Math.abs(b) ? [a, (Math.PI / 4) * (b / a)] : [b, Math.PI / 2 - (Math.PI / 4) * (a / b)];

    return [r * Math.cos(phi), r * Math.sin(phi)];
}

/**
 * Screen-space ambient occlusion (three's GTAO) of the finished scene, read
 * back as a Float32Array (1 = open, 0 = fully occluded), bottom-up rows.
 */
async function ambientOcclusion(renderer, scene, camera, width, height, { radius, intensity = 1 } = {}) {
    const { GTAOPass } = await import('three/addons/postprocessing/GTAOPass.js');
    const w = Math.round(width / 2);
    const h = Math.round(height / 2);
    const pass = new GTAOPass(scene, camera, w, h);
    pass.output = GTAOPass.OUTPUT.Denoise;
    pass.renderToScreen = true;
    pass.updateGtaoMaterial({ radius, distanceExponent: 1.6, thickness: radius * 0.6, scale: 1, samples: 24, distanceFallOff: 1, screenSpaceRadius: false });
    pass.updatePdMaterial({ lumaPhi: 10, depthPhi: 2, normalPhi: 3, radius: 6, rings: 3, samples: 16 });
    // only the product itself: the floor plane would occlude itself at grazing angles
    const hidden = [];
    scene.traverse((o) => {
        if ((o.userData.noAO || o.material?.isShadowMaterial) && o.visible) {
            o.visible = false;
            hidden.push(o);
        }
    });
    const tm = renderer.toneMapping;
    renderer.toneMapping = THREE.NoToneMapping;
    renderer.setClearColor(0xffffff, 1);
    renderer.clear();
    pass.render(renderer, null, null);
    renderer.toneMapping = tm;
    renderer.setClearColor(0x000000, 0);
    const gl = renderer.getContext();
    const buf = new Uint8Array(width * height * 4);
    gl.readPixels(0, 0, width, height, gl.RGBA, gl.UNSIGNED_BYTE, buf);
    pass.dispose();
    hidden.forEach((o) => (o.visible = true));
    const ao = new Float32Array(width * height);

    for (let i = 0; i < ao.length; i++) {
        ao[i] = Math.pow(buf[i * 4] / 255, intensity);
    }

    return ao;
}

/**
 * Renders a product module to a PNG data URL on the paper backdrop.
 *
 *   samples: accumulation passes. Each pass moves the key light inside a
 *            disc (a real area light → soft, contact-hardening shadows) and
 *            jitters the camera by a sub-pixel (supersampled edges, fabric
 *            micro-detail without shimmer). 1 = the old single-pass render.
 *   ao:      screen-space ambient occlusion multiplied into the result
 *            (studio.ao = false disables it, studio.aoRadius in metres).
 */
export async function renderProduct(mod, angle, width, height, { samples = 1, ao = true } = {}) {
    const studio0 = mod.studio ?? {};
    const renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true, preserveDrawingBuffer: true });
    renderer.setPixelRatio(1);
    renderer.setSize(width, height, false);
    renderer.setClearColor(0x000000, 0);
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.0;
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = studio0.shadowType === "vsm" ? THREE.VSMShadowMap : THREE.PCFShadowMap;
    document.body.appendChild(renderer.domElement);

    const lib = await import('./lib.js');
    const { object, view, studio = {} } = await mod.build(lib, angle);
    renderer.toneMappingExposure = studio.exposure ?? 1.0;
    const scene = new THREE.Scene();
    scene.environment = studioEnvironment(renderer, studio.env);
    scene.environmentIntensity = studio.envIntensity ?? 1;
    scene.add(object);

    // drop to the floor
    object.updateMatrixWorld(true);
    const bb = new THREE.Box3().setFromObject(object, true);
    object.position.y -= bb.min.y - (studio.float ?? 0);
    object.updateMatrixWorld(true);
    const objBox = new THREE.Box3().setFromObject(object, true);
    const size = objBox.getSize(new THREE.Vector3());
    const centre = objBox.getCenter(new THREE.Vector3());
    const span = Math.max(size.x, size.z, size.y * 0.6);

    object.traverse((o) => {
        if (o.isMesh) {
            o.castShadow = o.userData.castShadow ?? true;
            o.receiveShadow = o.userData.receiveShadow ?? true;
        }
    });

    // key light (soft VSM shadows, jittered over an area per sample) + rim
    const key = new THREE.DirectionalLight(0xfff6ea, studio.key ?? 1.6);
    const keyDir = new THREE.Vector3(...(studio.keyDir ?? [-0.8, 1.6, 1.1])).normalize();
    const keyDist = span * 4;
    const keyPos = centre.clone().setY(0).addScaledVector(keyDir, keyDist);
    key.position.copy(keyPos);
    key.target.position.copy(centre).setY(0);
    scene.add(key.target);
    key.castShadow = true;
    key.shadow.mapSize.set(4096, 4096);
    key.shadow.radius = studio.shadowRadius ?? (studio0.shadowType === "vsm" ? 18 : 4);
    key.shadow.blurSamples = 25;
    key.shadow.bias = -0.0004;
    key.shadow.normalBias = 0.002;
    const sc = key.shadow.camera;
    // the frustum must hold the object AND its whole cast shadow on the floor
    const reach = Math.max(size.length() * 0.75, span * 1.6);
    sc.left = sc.bottom = -reach;
    sc.right = sc.top = reach;
    sc.near = Math.max(0.01, keyDist - reach * 2);
    sc.far = keyDist + reach * 3;
    scene.add(key);
    const rim = new THREE.DirectionalLight(0xf2ecff, studio.rim ?? 1.2);
    rim.position.set(...(studio.rimDir ?? [1.2, 1.0, -1.4]).map((v) => v * span * 4));
    scene.add(rim);

    if (studio.fillLight) {
        const fill = new THREE.DirectionalLight(0xffffff, studio.fillLight);
        fill.position.set(...(studio.fillDir ?? [1.4, 0.6, 1.2]).map((v) => v * span * 4));
        scene.add(fill);
    }

    // floor: soft cast shadow + tight contact shadow, both transparent
    const floor = new THREE.Mesh(new THREE.PlaneGeometry(span * 12, span * 12).rotateX(-Math.PI / 2), new THREE.ShadowMaterial({ opacity: studio.floorShadow ?? 0.16, color: 0x3a2f20 }));
    floor.receiveShadow = true;
    floor.castShadow = false;
    floor.userData.noFrame = true;
    floor.userData.noContactShadow = true;
    scene.add(floor);
    const contact = new ContactShadow(renderer, span * 3.2, { height: Math.max(size.y * 0.35, 0.05) + (studio.float ?? 0), blur: studio.contactBlur ?? 2.4, opacity: studio.contactOpacity ?? 0.75, darkness: 1.5 });
    contact.group.position.set(centre.x, 0.0005, centre.z);
    contact.plane.userData.noAO = true;
    scene.add(contact.group);
    contact.update(scene);

    const camera = new THREE.PerspectiveCamera(view.fov ?? 24, width / height, 0.01, 100);
    const { dist } = frame(camera, object, { aspect: width / height, ...view });
    // tight clip range → precise depth for the AO pass
    const radius = size.length() / 2 + camera.position.distanceTo(centre) - dist;
    camera.near = Math.max(0.005, camera.position.distanceTo(centre) - Math.max(radius, size.length()) * 1.5);
    camera.far = camera.position.distanceTo(centre) + span * 8;
    camera.updateProjectionMatrix();

    if (mod.afterFrame) {
        mod.afterFrame(lib, { scene, camera, object, angle });
    }

    // --- accumulate ------------------------------------------------------------
    const gl = renderer.getContext();
    const n = width * height * 4;
    const acc = new Float32Array(n);
    const buf = new Uint8Array(n);
    const passes = Math.max(1, Math.round(samples));
    const t1 = new THREE.Vector3().crossVectors(keyDir, new THREE.Vector3(0, 1, 0)).normalize();
    const t2 = new THREE.Vector3().crossVectors(t1, keyDir).normalize();
    const area = (studio.keySize ?? 0.22) * keyDist; // softbox radius at the light's distance

    for (let s = 0; s < passes; s++) {
        if (passes > 1) {
            const [u, v] = discSample(s);
            key.position.copy(keyPos).addScaledVector(t1, u * area).addScaledVector(t2, v * area);
            const [jx, jy] = discSample(s + 17);
            camera.setViewOffset(width, height, jx * 0.5, jy * 0.5, width, height);
        }

        renderer.render(scene, camera);
        gl.readPixels(0, 0, width, height, gl.RGBA, gl.UNSIGNED_BYTE, buf);

        for (let i = 0; i < n; i++) {
            acc[i] += buf[i];
        }
    }

    camera.clearViewOffset();
    key.position.copy(keyPos);
    const occl = ao && studio.ao !== false ? await ambientOcclusion(renderer, scene, camera, width, height, { radius: studio.aoRadius ?? span * 0.06, intensity: studio.aoIntensity ?? 1 }) : null;

    // --- composite over the paper backdrop --------------------------------------
    const out = document.createElement('canvas');
    out.width = width;
    out.height = height;
    const g = out.getContext('2d');
    const lin = g.createLinearGradient(0, 0, 0, height);
    lin.addColorStop(0, PAPER_TOP);
    lin.addColorStop(1, PAPER_BOTTOM);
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

    const img = g.getImageData(0, 0, width, height);
    const d = img.data;
    const r = rng(99);
    const aoMix = studio.aoStrength ?? 0.85;

    for (let y = 0; y < height; y++) {
        const src = (height - 1 - y) * width; // GL rows are bottom-up

        for (let x = 0; x < width; x++) {
            const i = (y * width + x) * 4;
            const j = (src + x) * 4;
            const a = acc[j + 3] / passes / 255;
            // premultiplied render over the paper, then AO (object creases and
            // the object-to-floor contact) and a fine grain against banding
            const k = occl ? 1 - aoMix * (1 - occl[src + x]) * a ** 4 : 1;
            const grain = (r() - 0.5) * 3;

            for (let c = 0; c < 3; c++) {
                d[i + c] = (d[i + c] * (1 - a) + acc[j + c] / passes) * k + grain;
            }
        }
    }

    g.putImageData(img, 0, 0);

    return out.toDataURL('image/png');
}

/**
 * Projects 2D points onto a mesh along an axis ('x' | 'z', sign ±1 = side the
 * ray comes from). Returns [{ p, n }] in world space; misses are dropped.
 */
export function projectPoints(mesh, pts, axis = 'z', sign = 1) {
    const ray = new THREE.Raycaster();
    const out = [];
    mesh.updateMatrixWorld(true);

    for (const [a, b] of pts) {
        const origin = axis === 'z' ? new THREE.Vector3(a, b, sign * 5) : new THREE.Vector3(sign * 5, b, a);
        const dir = axis === 'z' ? new THREE.Vector3(0, 0, -sign) : new THREE.Vector3(-sign, 0, 0);
        ray.set(origin, dir);
        const hit = ray.intersectObject(mesh, false)[0];

        if (hit) {
            out.push({ p: hit.point.clone(), n: hit.face.normal.clone().transformDirection(mesh.matrixWorld) });
        }
    }

    return out;
}

/** Projects a 2D polyline and returns a smooth curve offset along the normals. */
export function projectCurve(mesh, pts, axis, sign, offset = 0.002, closed = false) {
    const hits = projectPoints(mesh, pts, axis, sign);

    return new THREE.CatmullRomCurve3(hits.map(({ p, n }) => p.addScaledVector(n, offset)), closed, 'centripetal');
}

/** Rounded rectangle sampled evenly along its perimeter (so u ∝ arc length). */
export function roundedRectEven(w, h, r, step = 0.001) {
    const dense = roundedRect(w, h, r, 24);
    const lens = [0];

    for (let i = 1; i <= dense.length; i++) {
        const a = dense[i - 1];
        const b = dense[i % dense.length];
        lens.push(lens[i - 1] + Math.hypot(b[0] - a[0], b[1] - a[1]));
    }

    const total = lens[lens.length - 1];
    const n = Math.max(8, Math.round(total / step));
    const out = [];
    let k = 0;

    for (let i = 0; i < n; i++) {
        const s = (i / n) * total;

        while (lens[k + 1] < s) {
            k++;
        }

        const t = (s - lens[k]) / (lens[k + 1] - lens[k] || 1);
        const a = dense[k];
        const b = dense[(k + 1) % dense.length];
        out.push([a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t]);
    }

    return out;
}
