/**
 * The procedural Finisher Legacy Tag mesh (approved design 2026-12,
 * docs/cambios/image*.png), shared by the interactive viewer
 * (tagScene.ts), the Home hero stage (tagStage.ts) and the offline studio
 * renders (tools/renders/tags3d).
 *
 * Built from the shared layout (components/tag/tagLayout.ts):
 *
 * - core: a thin rigid PVC card (≈ 1.2 mm) with CHAMFERED corners and the
 *   horizontal slot cut through it — the white PVC shows in the slot wall;
 * - bezel: a polished metal frame (rose gold / champagne / silver) around
 *   the edge, slightly proud of the print, beveled, with a thin metal
 *   liner around the slot;
 * - faces: the print of tagFace.ts on both sides — color map + roughness/
 *   metalness map (gold ink reflects as metal) + bump map (carbon ridges,
 *   embossed watermark) under a glossy clearcoat;
 * - monogram: the official FL monogram IMAGE traced into an outline and
 *   extruded as a raised rose-gold badge (never typed letters);
 * - strap: a FLAT woven black webbing band threaded through the slot,
 *   wrapping the top bar and rising as a doubled loop.
 *
 * `setArtwork` redraws the artwork into the SAME canvases/textures (and
 * re-tints the bezel), so the Home can swap designs without rebuilding.
 */
import * as THREE from 'three';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';
import type { MonogramLayer, TagFaceSpec } from '@/components/tag/tagFace';
import type { PathCmd } from '@/components/tag/tagLayout';
import {
    FACE_H,
    FACE_W,
    FRAME,
    SLOT,
    STRAP_W,
    octagon,
    roundedPolygon,
    slotCmds,
} from '@/components/tag/tagLayout';
import { MONOGRAM_TINT, TAG_METALS } from '@/components/tag/tagPresets';
import type { TagArtworkOptions } from './tagArtwork';
import {
    ART_H,
    ART_SCALE,
    ART_W,
    backSpec,
    frontSpec,
    loadTagImages,
    monogramImage,
    renderFace,
    tagImagesReady,
} from './tagArtwork';

/** World units: 1 unit = 100 design units (FACE_W = 200 → W = 2). */
const U = 1 / 100;
export const W = ART_W * U;
export const H = ART_H * U;
/** PVC core (≈ 1.2 mm on a 50 mm wide tag). */
const DEPTH = 0.046;
/** Bezel: straight wall + bevel, proud of the print by LIP. */
const BEVEL = 0.0065;
const LIP = 0.007;
const FRAME_DEPTH = DEPTH + LIP * 2;
export const CAP_Z = DEPTH / 2 + 0.0007;
/** Slot center (world). */
export const SLOT_Y = (FACE_H / 2 - SLOT.cy) * U;
/** Strap: flat webbing. */
const STRAP_T = 0.016;
const STRAP_HALF = (STRAP_W / 2) * U;
const STRAP_RISE = 0.82;
/** Top of the strap (object spans −H/2 … STRAP_TOP). */
export const STRAP_TOP = H / 2 + STRAP_RISE + STRAP_T;

export type TagModelOptions = TagArtworkOptions & {
    strapColor: string;
    /** Accepted for compatibility; the bezel metal comes from the preset. */
    metalColor: string;
};

export type TagModelQuality = {
    /** Pixels per design unit of the color map (default ART_SCALE). */
    scale?: number;
    /** Pixels per design unit of the surface + height maps. */
    detailScale?: number;
};

export type TagModel = {
    group: THREE.Group;
    setArtwork: (options: TagModelOptions) => void;
    dispose: () => void;
};

// ---- Shapes -------------------------------------------------------------------
const wx = (x: number) => (x - FACE_W / 2) * U;
const wy = (y: number) => (FACE_H / 2 - y) * U;

function toPath<T extends THREE.Path>(target: T, cmds: PathCmd[]): T {
    cmds.forEach((cmd) => {
        if (cmd.c === 'Q') {
            target.quadraticCurveTo(
                wx(cmd.cx),
                wy(cmd.cy),
                wx(cmd.x),
                wy(cmd.y),
            );
        } else if (cmd.c === 'M') {
            target.moveTo(wx(cmd.x), wy(cmd.y));
        } else {
            target.lineTo(wx(cmd.x), wy(cmd.y));
        }
    });
    target.closePath();

    return target;
}

function outlineShape(inset: number, holes: PathCmd[][] = []): THREE.Shape {
    const shape = toPath(new THREE.Shape(), roundedPolygon(octagon(inset)));
    holes.forEach((hole) => shape.holes.push(toPath(new THREE.Path(), hole)));

    return shape;
}

/** Face geometry with UVs in the 0…1 artwork space. */
function capGeometry(): THREE.ShapeGeometry {
    const geometry = new THREE.ShapeGeometry(
        outlineShape(FRAME - 0.4, [slotCmds(1.2)]),
        20,
    );
    const pos = geometry.attributes.position;
    const uv = geometry.attributes.uv;

    for (let i = 0; i < pos.count; i++) {
        uv.setXY(i, (pos.getX(i) + W / 2) / W, (pos.getY(i) + H / 2) / H);
    }

    uv.needsUpdate = true;

    return geometry;
}

function extrude(shape: THREE.Shape, depth: number, bevel: number) {
    const geometry = new THREE.ExtrudeGeometry(shape, {
        depth,
        bevelEnabled: bevel > 0,
        bevelThickness: bevel,
        bevelSize: bevel,
        bevelSegments: bevel > 0 ? 4 : 0,
        curveSegments: 10,
    });
    geometry.translate(0, 0, -depth / 2);

    return geometry;
}

/** The bezel ring (outer octagon − print area) and the slot liner. */
function bezelGeometry(): THREE.BufferGeometry {
    const b = BEVEL / U;
    const ring = outlineShape(b, [roundedPolygon(octagon(FRAME - b))]);
    const liner = toPath(new THREE.Shape(), slotCmds(1.6 - b));
    liner.holes.push(toPath(new THREE.Path(), slotCmds(-b)));

    const a = extrude(ring, FRAME_DEPTH, BEVEL);
    const c = extrude(liner, FRAME_DEPTH, BEVEL);

    return mergeGeometries([a, c]);
}

/** Minimal merge (position/normal/uv, non-indexed). */
function mergeGeometries(list: THREE.BufferGeometry[]): THREE.BufferGeometry {
    const parts = list.map((g) => (g.index ? g.toNonIndexed() : g));
    const merged = new THREE.BufferGeometry();

    for (const name of ['position', 'normal', 'uv'] as const) {
        const arrays = parts.map(
            (g) => g.getAttribute(name).array as Float32Array,
        );
        const size = parts[0].getAttribute(name).itemSize;
        const out = new Float32Array(arrays.reduce((s, a) => s + a.length, 0));
        let offset = 0;
        arrays.forEach((a) => {
            out.set(a, offset);
            offset += a.length;
        });
        merged.setAttribute(name, new THREE.BufferAttribute(out, size));
    }

    list.forEach((g) => g.dispose());
    parts.forEach((g) => g.dispose());

    return merged;
}

// ---- Monogram: trace the official image into an extruded badge ------------------
type Loop = [number, number][];

/** Boundary loops of the alpha mask (pixel edges, inside on the right). */
function traceMask(mask: Uint8Array, gw: number, gh: number): Loop[] {
    const inside = (x: number, y: number) =>
        x >= 0 && y >= 0 && x < gw && y < gh && mask[y * gw + x] === 1;
    const key = (x: number, y: number) => y * (gw + 1) + x;
    const out = new Map<number, [number, number][]>();
    const add = (x1: number, y1: number, x2: number, y2: number) => {
        const k = key(x1, y1);
        const list = out.get(k) ?? [];
        list.push([x2, y2]);
        out.set(k, list);
    };

    for (let y = 0; y < gh; y++) {
        for (let x = 0; x < gw; x++) {
            if (!inside(x, y)) {
                continue;
            }

            if (!inside(x, y - 1)) {
                add(x, y, x + 1, y);
            }

            if (!inside(x + 1, y)) {
                add(x + 1, y, x + 1, y + 1);
            }

            if (!inside(x, y + 1)) {
                add(x + 1, y + 1, x, y + 1);
            }

            if (!inside(x - 1, y)) {
                add(x, y + 1, x, y);
            }
        }
    }

    const loops: Loop[] = [];

    for (const [startKey, list] of out) {
        while (list.length) {
            const sx = startKey % (gw + 1);
            const sy = Math.floor(startKey / (gw + 1));
            const loop: Loop = [[sx, sy]];
            let [cx, cy] = list.pop()!;
            let dx = cx - sx;
            let dy = cy - sy;
            let guard = 0;

            while ((cx !== sx || cy !== sy) && guard++ < 200000) {
                loop.push([cx, cy]);
                const next = out.get(key(cx, cy));

                if (!next || !next.length) {
                    break;
                }

                // Ambiguous vertex: turn right (hug the inside).
                let pick = 0;

                if (next.length > 1) {
                    const right = [-dy, dx];
                    const i = next.findIndex(
                        ([nx, ny]) =>
                            nx - cx === right[0] && ny - cy === right[1],
                    );
                    pick = i >= 0 ? i : 0;
                }

                const [nx, ny] = next.splice(pick, 1)[0];
                dx = nx - cx;
                dy = ny - cy;
                cx = nx;
                cy = ny;
            }

            if (loop.length > 8) {
                loops.push(loop);
            }
        }
    }

    return loops;
}

/** Ramer–Douglas–Peucker on a closed loop. */
function simplify(loop: Loop, epsilon: number): Loop {
    const rdp = (points: Loop): Loop => {
        if (points.length < 3) {
            return points;
        }

        const [ax, ay] = points[0];
        const [bx, by] = points[points.length - 1];
        const len = Math.hypot(bx - ax, by - ay) || 1;
        let max = 0;
        let index = 0;

        for (let i = 1; i < points.length - 1; i++) {
            const [px, py] = points[i];
            const d =
                Math.abs((bx - ax) * (ay - py) - (ax - px) * (by - ay)) / len;

            if (d > max) {
                max = d;
                index = i;
            }
        }

        if (max <= epsilon) {
            return [points[0], points[points.length - 1]];
        }

        return [
            ...rdp(points.slice(0, index + 1)).slice(0, -1),
            ...rdp(points.slice(index)),
        ];
    };
    const half = Math.floor(loop.length / 2);
    const a = rdp(loop.slice(0, half + 1));
    const b = rdp([...loop.slice(half), loop[0]]);

    return [...a.slice(0, -1), ...b.slice(0, -1)];
}

function area(loop: Loop): number {
    let sum = 0;

    for (let i = 0; i < loop.length; i++) {
        const [x1, y1] = loop[i];
        const [x2, y2] = loop[(i + 1) % loop.length];
        sum += x1 * y2 - x2 * y1;
    }

    return sum / 2;
}

function contains(loop: Loop, [px, py]: [number, number]): boolean {
    let hit = false;

    for (let i = 0, j = loop.length - 1; i < loop.length; j = i++) {
        const [xi, yi] = loop[i];
        const [xj, yj] = loop[j];

        if (
            yi > py !== yj > py &&
            px < ((xj - xi) * (py - yi)) / (yj - yi) + xi
        ) {
            hit = !hit;
        }
    }

    return hit;
}

/** Monogram badge geometry, 1 world unit wide, centered; groups 0 = top, 1 = sides. */
function monogramGeometry(
    img: HTMLImageElement,
    depth: number,
): THREE.BufferGeometry | null {
    const gw = 360;
    const gh = Math.round((gw * img.naturalHeight) / img.naturalWidth);
    const canvas = document.createElement('canvas');
    canvas.width = gw;
    canvas.height = gh;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });

    if (!ctx) {
        return null;
    }

    ctx.drawImage(img, 0, 0, gw, gh);
    const data = ctx.getImageData(0, 0, gw, gh).data;
    const mask = new Uint8Array(gw * gh);

    for (let i = 0; i < gw * gh; i++) {
        mask[i] = data[i * 4 + 3] > 120 ? 1 : 0;
    }

    const loops = traceMask(mask, gw, gh)
        .map((l) => simplify(l, 0.55))
        .filter((l) => l.length >= 3 && Math.abs(area(l)) > 6);
    // Screen-space clockwise (positive area, y down) = outer outline.
    const outers = loops.filter((l) => area(l) > 0);
    const holes = loops.filter((l) => area(l) < 0);
    const scale = 1 / gw;
    const hgt = gh * scale;
    const toV = ([x, y]: [number, number]) =>
        new THREE.Vector2(x * scale - 0.5, hgt / 2 - y * scale);
    const shapes = outers.map((outer) => {
        const shape = new THREE.Shape(outer.map(toV));
        holes
            .filter((hole) => contains(outer, hole[0]))
            .forEach((hole) => shape.holes.push(new THREE.Path(hole.map(toV))));

        return shape;
    });

    if (!shapes.length) {
        return null;
    }

    const bevel = depth * 0.45;
    const geometry = new THREE.ExtrudeGeometry(shapes, {
        depth,
        bevelEnabled: true,
        bevelThickness: bevel,
        bevelSize: 0.0025,
        bevelSegments: 2,
        curveSegments: 1,
    });
    // Planar UVs onto the image (sides pick up the gold rim colors).
    const pos = geometry.attributes.position;
    const uv = geometry.attributes.uv;

    for (let i = 0; i < pos.count; i++) {
        uv.setXY(i, pos.getX(i) + 0.5, (pos.getY(i) + hgt / 2) / hgt);
    }

    uv.needsUpdate = true;
    geometry.computeVertexNormals();

    return geometry;
}

/** Surface (G rough, B metal) + bump of the monogram image itself. */
function monogramMaps(img: HTMLImageElement): {
    color: HTMLCanvasElement;
    surface: HTMLCanvasElement;
    height: HTMLCanvasElement;
} {
    const w = 1024;
    const h = Math.round((w * img.naturalHeight) / img.naturalWidth);
    const make = () => {
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;

        return [c, c.getContext('2d', { willReadFrequently: true })!] as const;
    };
    const [color, cctx] = make();
    const [surface, sctx] = make();
    const [height, hctx] = make();

    cctx.drawImage(img, 0, 0, w, h);
    const src = cctx.getImageData(0, 0, w, h);
    const hex = Number.parseInt(MONOGRAM_TINT.slice(1), 16);
    const tint = {
        r: ((hex >> 16) & 255) / 255,
        g: ((hex >> 8) & 255) / 255,
        b: (hex & 255) / 255,
    };
    const sData = sctx.createImageData(w, h);
    const hData = hctx.createImageData(w, h);
    const d = src.data;

    for (let i = 0; i < w * h; i++) {
        const o = i * 4;
        const r = d[o];
        const g = d[o + 1];
        const b = d[o + 2];
        const lum = (0.3 * r + 0.59 * g + 0.11 * b) / 255;
        const sat = (Math.max(r, g, b) - Math.min(r, g, b)) / 255;
        const gold = Math.min(1, Math.max(0, (lum - 0.28) * 3 + sat * 1.5));
        // Rose-gold tint on the metal, carbon stays carbon.
        const carbon = 0.55 + gold * 0.45;
        d[o] = Math.min(
            255,
            r * (1 - gold) * carbon + r * tint.r * 1.08 * gold,
        );
        d[o + 1] = Math.min(
            255,
            g * (1 - gold) * carbon + g * tint.g * 1.02 * gold,
        );
        d[o + 2] = Math.min(255, b * (1 - gold) * carbon + b * tint.b * gold);
        d[o + 3] = 255;
        sData.data[o] = 0;
        sData.data[o + 1] = Math.round((0.42 - gold * 0.24) * 255);
        sData.data[o + 2] = Math.round(gold * 255);
        sData.data[o + 3] = 255;
        const hv = Math.round((0.35 + gold * 0.5) * 255);
        hData.data[o] = hv;
        hData.data[o + 1] = hv;
        hData.data[o + 2] = hv;
        hData.data[o + 3] = 255;
    }

    cctx.putImageData(src, 0, 0);
    sctx.putImageData(sData, 0, 0);
    hctx.putImageData(hData, 0, 0);

    return { color, surface, height };
}

// ---- Strap: flat woven webbing ---------------------------------------------------
/** The strap's center line in the YZ plane (a closed loop). */
function strapPath(): THREE.Vector2[] {
    const top = H / 2;
    const yBar = SLOT_Y + (SLOT.halfH + 0.6) * U; // underside of the top bar
    const zFace = FRAME_DEPTH / 2 + BEVEL + STRAP_T / 2 + 0.002;
    const zPair = STRAP_T * 0.62;
    const yEnd = top + STRAP_RISE;
    const pts: THREE.Vector2[] = [];
    const smooth = (t: number) => t * t * (3 - 2 * t);
    // (y, z) pairs; front strand top → down.
    const strand = (sign: number) => {
        const list: THREE.Vector2[] = [];

        for (let i = 0; i <= 60; i++) {
            const y = yEnd - (yEnd - yBar) * (i / 60);
            const t = smooth(Math.min(1, Math.max(0, (y - top - 0.02) / 0.34)));
            list.push(
                new THREE.Vector2(y, sign * (zFace * (1 - t) + zPair * t)),
            );
        }

        return list;
    };

    pts.push(...strand(1));

    // Wrap under the bar, through the slot (front → back).
    for (let i = 1; i < 24; i++) {
        const phi = (Math.PI * i) / 24;
        pts.push(
            new THREE.Vector2(
                yBar - Math.sin(phi) * zFace * 0.6,
                Math.cos(phi) * zFace,
            ),
        );
    }

    pts.push(...strand(-1).reverse());

    // Folded end at the top (back → front).
    for (let i = 1; i < 16; i++) {
        const a = -Math.PI / 2 + (Math.PI * i) / 16;
        pts.push(
            new THREE.Vector2(yEnd + Math.cos(a) * zPair, Math.sin(a) * zPair),
        );
    }

    return pts;
}

function strapGeometry(): THREE.BufferGeometry {
    const path = strapPath();
    const n = path.length;
    const positions: number[] = [];
    const normals: number[] = [];
    const uvs: number[] = [];
    const indices: number[] = [];
    let length = 0;
    const along: number[] = [0];

    for (let i = 1; i <= n; i++) {
        length += path[i % n].distanceTo(path[i - 1]);
        along.push(length);
    }

    // Per sample: the local normal in YZ (perpendicular to the tangent).
    const frames = path.map((p, i) => {
        const prev = path[(i - 1 + n) % n];
        const next = path[(i + 1) % n];
        const t = new THREE.Vector2().subVectors(next, prev).normalize();

        return { p, nrm: new THREE.Vector2(-t.y, t.x) };
    });

    // 4 sides of the rectangular section: outer, inner (faces) + 2 edges.
    const sides: {
        a: [number, number];
        b: [number, number];
        u: [number, number];
    }[] = [
        { a: [-1, 1], b: [1, 1], u: [0, 1] },
        { a: [1, -1], b: [-1, -1], u: [1, 0] },
        { a: [1, 1], b: [1, -1], u: [0.98, 1] },
        { a: [-1, -1], b: [-1, 1], u: [0, 0.02] },
    ];

    sides.forEach((side) => {
        const base = positions.length / 3;

        for (let i = 0; i <= n; i++) {
            const { p, nrm } = frames[i % n];
            const v = along[i] / 0.32;

            for (const [k, [sx, st]] of [side.a, side.b].entries()) {
                positions.push(
                    sx * STRAP_HALF,
                    p.x + nrm.x * st * (STRAP_T / 2),
                    p.y + nrm.y * st * (STRAP_T / 2),
                );
                uvs.push(side.u[k], v);
                normals.push(0, 0, 0);
            }
        }

        for (let i = 0; i < n; i++) {
            const a = base + i * 2;
            indices.push(a, a + 2, a + 1, a + 1, a + 2, a + 3);
        }
    });

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute(
        'position',
        new THREE.Float32BufferAttribute(positions, 3),
    );
    geometry.setAttribute(
        'normal',
        new THREE.Float32BufferAttribute(normals, 3),
    );
    geometry.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
    geometry.setIndex(indices);
    geometry.computeVertexNormals();

    return geometry;
}

/** Woven nylon webbing: fine ribs across the band + two selvedges. */
function webbingCanvas(): HTMLCanvasElement {
    const canvas = document.createElement('canvas');
    canvas.width = 128;
    canvas.height = 128;
    const ctx = canvas.getContext('2d')!;
    ctx.fillStyle = '#7a7a7a';
    ctx.fillRect(0, 0, 128, 128);
    let seed = 3;
    const rand = () => {
        seed = (seed * 1664525 + 1013904223) >>> 0;

        return seed / 4294967296;
    };

    for (let y = 0; y < 128; y += 4) {
        for (let x = 0; x < 128; x += 8) {
            const offset = (y / 4) % 2 ? 4 : 0;
            const g = 150 + Math.round(rand() * 40);
            ctx.fillStyle = `rgb(${g},${g},${g})`;
            ctx.fillRect(x + offset, y, 7, 3);
            ctx.fillStyle = 'rgba(0,0,0,0.35)';
            ctx.fillRect(x + offset, y + 3, 7, 1);
        }
    }

    // Selvedges.
    ctx.fillStyle = 'rgba(0,0,0,0.45)';
    ctx.fillRect(0, 0, 6, 128);
    ctx.fillRect(122, 0, 6, 128);

    return canvas;
}

// ---- Lighting ------------------------------------------------------------------------
/** RoomEnvironment + PMREM image-based lighting and two soft lights. */
export function addStudioLighting(
    renderer: THREE.WebGLRenderer,
    scene: THREE.Scene,
): () => void {
    const pmrem = new THREE.PMREMGenerator(renderer);
    const room = new RoomEnvironment();
    const envTarget = pmrem.fromScene(room, 0.03);
    scene.environment = envTarget.texture;
    scene.environmentIntensity = 1;

    const key = new THREE.DirectionalLight(0xfff6ea, 1.6);
    key.position.set(3, 5, 6);
    scene.add(key);
    const rim = new THREE.DirectionalLight(0xffe7cf, 1.1);
    rim.position.set(-4, 2, -5);
    scene.add(rim);
    const fill = new THREE.DirectionalLight(0xffffff, 0.45);
    fill.position.set(-5, -1, 4);
    scene.add(fill);

    return () => {
        envTarget.dispose();
        pmrem.dispose();
        room.dispose();
    };
}

/** Renderer defaults shared by every tag canvas (ACES, sRGB). */
export function configureRenderer(renderer: THREE.WebGLRenderer): void {
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.12;
}

/**
 * Texture resolution for the live viewers: full on desktop, lighter on
 * phones (small canvases, tight GPU memory).
 */
export function textureQuality(): TagModelQuality {
    const small =
        typeof window !== 'undefined' &&
        Math.min(window.innerWidth, window.screen?.width ?? Infinity) < 640;

    return small
        ? { scale: 3.4, detailScale: 1.8 }
        : { scale: 5, detailScale: 2.5 };
}

// ---- The model -----------------------------------------------------------------------
export function createTagModel(
    renderer: THREE.WebGLRenderer,
    options: TagModelOptions,
    /** Called after a late redraw (artwork image loaded). */
    onRedraw?: () => void,
    quality: TagModelQuality = {},
): TagModel {
    const maxAniso = Math.min(renderer.capabilities.getMaxAnisotropy(), 16);
    const scale = quality.scale ?? ART_SCALE;
    const detail = quality.detailScale ?? Math.max(2, scale / 2);
    const textures: THREE.Texture[] = [];
    const texture = (source: HTMLCanvasElement, color = true) => {
        const t = new THREE.CanvasTexture(source);
        t.colorSpace = color ? THREE.SRGBColorSpace : THREE.NoColorSpace;
        t.anisotropy = maxAniso;
        t.minFilter = THREE.LinearMipmapLinearFilter;
        t.generateMipmaps = true;
        textures.push(t);

        return t;
    };

    const group = new THREE.Group();

    // Core: white rigid PVC (visible in the slot wall).
    const coreMaterial = new THREE.MeshPhysicalMaterial({
        color: 0xeeece6,
        roughness: 0.5,
        metalness: 0,
        clearcoat: 0.3,
    });
    group.add(
        new THREE.Mesh(
            extrude(outlineShape(FRAME * 0.5, [slotCmds(0.4)]), DEPTH, 0),
            coreMaterial,
        ),
    );

    // Bezel.
    const bezelMaterial = new THREE.MeshPhysicalMaterial({
        color: new THREE.Color(TAG_METALS.rose.pbr),
        metalness: 1,
        roughness: TAG_METALS.rose.roughness,
        clearcoat: 0.6,
        clearcoatRoughness: 0.05,
    });
    group.add(new THREE.Mesh(bezelGeometry(), bezelMaterial));

    // Faces: color + surface (rough/metal) + height maps per side.
    type Face = {
        spec: TagFaceSpec;
        color: HTMLCanvasElement;
        surface: HTMLCanvasElement;
        height: HTMLCanvasElement;
        maps: THREE.Texture[];
        material: THREE.MeshPhysicalMaterial;
        mesh: THREE.Mesh;
        badge: THREE.Mesh | null;
        sign: 1 | -1;
    };
    const cap = capGeometry();
    const makeFace = (spec: TagFaceSpec, sign: 1 | -1): Face => {
        const color = renderFace(spec, 'color', scale, { meshMonogram: true });
        const surface = renderFace(spec, 'surface', detail, {
            meshMonogram: true,
        });
        const height = renderFace(spec, 'height', detail, {
            meshMonogram: true,
        });
        const colorMap = texture(color);
        const surfaceMap = texture(surface, false);
        const heightMap = texture(height, false);
        const material = new THREE.MeshPhysicalMaterial({
            map: colorMap,
            roughnessMap: surfaceMap,
            metalnessMap: surfaceMap,
            bumpMap: heightMap,
            bumpScale: 1.4,
            roughness: 1,
            metalness: 1,
            clearcoat: 0.85,
            clearcoatRoughness: 0.1,
            // A printed card: keep the white-room IBL from washing the inks.
            envMapIntensity: 0.42,
        });
        const mesh = new THREE.Mesh(cap, material);

        if (sign < 0) {
            mesh.rotation.y = Math.PI;
        }

        mesh.position.z = sign * CAP_Z;
        group.add(mesh);

        return {
            spec,
            color,
            surface,
            height,
            maps: [colorMap, surfaceMap, heightMap],
            material,
            mesh,
            badge: null,
            sign,
        };
    };

    const front = makeFace(frontSpec(options), 1);
    const back = makeFace(backSpec(options), -1);

    // Raised monogram badges (built once the image is loaded).
    let badgeGeometry: THREE.BufferGeometry | null = null;
    let badgeMaterials: THREE.Material[] = [];
    const BADGE_DEPTH = 0.006;

    const ensureBadge = (): boolean => {
        if (badgeGeometry) {
            return true;
        }

        const img = monogramImage();

        if (!img) {
            return false;
        }

        const geometry = monogramGeometry(img, BADGE_DEPTH);

        if (!geometry) {
            return false;
        }

        const maps = monogramMaps(img);
        const top = new THREE.MeshPhysicalMaterial({
            map: texture(maps.color),
            roughnessMap: texture(maps.surface, false),
            metalnessMap: texture(maps.surface, false),
            bumpMap: texture(maps.height, false),
            bumpScale: 0.8,
            roughness: 1,
            metalness: 1,
            clearcoat: 0.8,
            clearcoatRoughness: 0.08,
        });
        const side = new THREE.MeshPhysicalMaterial({
            color: new THREE.Color(MONOGRAM_TINT).multiply(
                new THREE.Color('#e7c1a2'),
            ),
            metalness: 1,
            roughness: 0.22,
        });
        badgeGeometry = geometry;
        badgeMaterials = [top, side];

        return true;
    };

    const placeBadge = (face: Face) => {
        const layer = face.spec.layers.find(
            (l): l is MonogramLayer =>
                l.type === 'monogram' && l.style === 'metal',
        );

        if (!layer || !ensureBadge() || !badgeGeometry) {
            if (face.badge) {
                face.badge.visible = false;
            }

            return;
        }

        if (!face.badge) {
            face.badge = new THREE.Mesh(badgeGeometry, badgeMaterials);
            group.add(face.badge);
        }

        const badge = face.badge;
        badge.visible = true;
        const s = layer.w * U;
        badge.scale.set(s, s, 1);
        const x = wx(layer.cx);
        const y = wy(layer.cy);

        if (face.sign > 0) {
            badge.rotation.y = 0;
            badge.position.set(x, y, CAP_Z + BADGE_DEPTH * 0.4);
        } else {
            badge.rotation.y = Math.PI;
            badge.position.set(-x, y, -CAP_Z - BADGE_DEPTH * 0.4);
        }
    };

    // Strap.
    const webbing = webbingCanvas();
    const webMap = texture(webbing, false);
    webMap.wrapS = THREE.RepeatWrapping;
    webMap.wrapT = THREE.RepeatWrapping;
    const strapMaterial = new THREE.MeshPhysicalMaterial({
        color: new THREE.Color(options.strapColor),
        roughness: 0.78,
        metalness: 0,
        bumpMap: webMap,
        bumpScale: 2,
        roughnessMap: null,
        sheen: 0.6,
        sheenRoughness: 0.5,
        sheenColor: new THREE.Color('#5a5a60'),
        side: THREE.DoubleSide,
    });
    group.add(new THREE.Mesh(strapGeometry(), strapMaterial));

    const applyMetal = (spec: TagFaceSpec) => {
        const metal = TAG_METALS[spec.metal];
        bezelMaterial.color.set(metal.pbr);
        bezelMaterial.roughness = metal.roughness;
    };

    const redraw = (next: TagModelOptions) => {
        front.spec = frontSpec(next);
        back.spec = backSpec(next);

        for (const face of [front, back]) {
            renderFace(face.spec, 'color', scale, {
                target: face.color,
                meshMonogram: true,
            });
            renderFace(face.spec, 'surface', detail, {
                target: face.surface,
                meshMonogram: true,
            });
            renderFace(face.spec, 'height', detail, {
                target: face.height,
                meshMonogram: true,
            });
            face.maps.forEach((m) => (m.needsUpdate = true));
            placeBadge(face);
        }

        applyMetal(front.spec);
    };

    applyMetal(front.spec);
    placeBadge(front);
    placeBadge(back);

    // Images arrive asynchronously: draw now, redraw once loaded.
    let current = options;
    let disposed = false;
    const ensureImages = (next: TagModelOptions) => {
        if (tagImagesReady(next) && badgeGeometry) {
            return;
        }

        void loadTagImages(next).then(() => {
            if (!disposed && current === next) {
                redraw(next);
                onRedraw?.();
            }
        });
    };
    ensureImages(options);

    return {
        group,
        setArtwork(next) {
            current = next;
            redraw(next);
            ensureImages(next);
            strapMaterial.color.set(next.strapColor);
        },
        dispose() {
            disposed = true;
            const materials = new Set<THREE.Material>();
            const geometries = new Set<THREE.BufferGeometry>();
            group.traverse((object) => {
                if (object instanceof THREE.Mesh) {
                    geometries.add(object.geometry);
                    (Array.isArray(object.material)
                        ? object.material
                        : [object.material]
                    ).forEach((m: THREE.Material) => materials.add(m));
                }
            });
            badgeMaterials.forEach((m) => materials.add(m));
            geometries.forEach((g) => g.dispose());
            materials.forEach((m) => m.dispose());
            textures.forEach((t) => t.dispose());
        },
    };
}
