/**
 * Canvas artwork for the 3D Finisher Legacy Tag: draws the layer list of
 * components/tag/tagFace.ts (the same one the SVG TagVisualizer draws)
 * into up to three canvases per face:
 *
 * - `color`   → the printed artwork (sRGB map);
 * - `surface` → G = roughness, B = metalness (three.js reads those
 *               channels from roughnessMap / metalnessMap), so gold ink,
 *               pinstripes and the blade reflect like metal;
 * - `height`  → bump map: carbon ridges, embossed watermark, raised ink.
 *
 * The rose-gold FL monogram of the 3D model is a real extruded mesh
 * (tagModel.ts), so the color map only gets its soft contact shadow
 * there; the 2D poster draws the monogram image itself.
 *
 * Images (monogram, legacy destination art) are drawn only once loaded
 * (`loadTagImages`); the model redraws when they arrive. Browser-only:
 * imported from the lazily loaded three.js modules.
 */
import type {
    Layer,
    MonogramLayer,
    NfcLayer,
    Paint,
    Surface,
    TagFaceSpec,
    TextLayer,
} from '@/components/tag/tagFace';
import { backFace, frontFace, usesArt } from '@/components/tag/tagFace';
import {
    FACE_H,
    FACE_W,
    MONOGRAM_RATIO,
    MONOGRAM_SRC,
    NFC_ARCS,
} from '@/components/tag/tagLayout';
import type { TagArt } from '@/components/three/tagStageContext';

export type TagArtworkOptions = {
    name: string;
    subtitle: string | null;
    year: string | null;
    bodyColor: string;
    backColor: string;
    accent: string;
    /** `tag_design` fields (absent → preset / default design). */
    frontArt?: string | null;
    nameLine?: string | null;
    disciplineLine?: string | null;
    backLine?: string | null;
    preset?: string | null;
    phrase?: string | null;
    /** Language printed on the tag (default phrases / lines). */
    locale?: string | null;
};

export const ART_W = FACE_W;
export const ART_H = FACE_H;
/** 5 px per design unit (1000 × 2100) for the color map. */
export const ART_SCALE = 5;

const SANS =
    'Montserrat, "Instrument Sans", ui-sans-serif, system-ui, sans-serif';

// ---- Images (monogram + legacy artwork) ------------------------------------------
const images = new Map<string, HTMLImageElement | null>();
const pending = new Map<string, Promise<HTMLImageElement | null>>();

function loadImage(src: string): Promise<HTMLImageElement | null> {
    if (images.has(src)) {
        return Promise.resolve(images.get(src) ?? null);
    }

    const inflight = pending.get(src);

    if (inflight) {
        return inflight;
    }

    const promise = new Promise<HTMLImageElement | null>((resolve) => {
        const img = new Image();
        img.decoding = 'async';

        // Cross-origin art (CDN / another host) must be CORS-clean for WebGL.
        try {
            if (
                new URL(src, window.location.href).origin !==
                window.location.origin
            ) {
                img.crossOrigin = 'anonymous';
            }
        } catch {
            // Relative / odd URL: same origin.
        }

        img.onload = () => {
            images.set(src, img);
            pending.delete(src);
            resolve(img);
        };
        img.onerror = () => {
            images.set(src, null);
            pending.delete(src);
            resolve(null);
        };
        img.src = src;
    });
    pending.set(src, promise);

    return promise;
}

function cached(src: string | null | undefined): HTMLImageElement | null {
    return src ? (images.get(src) ?? null) : null;
}

/** The loaded monogram image (null until `loadTagImages` resolved). */
export function monogramImage(): HTMLImageElement | null {
    const img = cached(MONOGRAM_SRC);

    return img && img.naturalWidth ? img : null;
}

const artSrc = (options: Pick<TagArt, 'preset' | 'frontArt'>) =>
    usesArt(options as TagArt) ? (options.frontArt ?? null) : null;

/** True once every image this artwork needs has settled (loaded or failed). */
export function tagImagesReady(options: TagArtworkOptions): boolean {
    const art = artSrc(options);

    return images.has(MONOGRAM_SRC) && (!art || images.has(art));
}

/** Loads the monogram + the legacy front artwork (never rejects). */
export async function loadTagImages(options: TagArtworkOptions): Promise<void> {
    const art = artSrc(options);
    await Promise.all([
        loadImage(MONOGRAM_SRC),
        art ? loadImage(art) : Promise.resolve(null),
    ]);
}

/** Waits (bounded) for the brand font + monogram so nothing bakes a fallback. */
export async function loadArtworkFonts(timeoutMs = 1500): Promise<void> {
    if (typeof document === 'undefined') {
        return;
    }

    const fonts = 'fonts' in document;
    const loads = Promise.all([
        fonts ? document.fonts.load(`700 40px ${SANS}`) : Promise.resolve(),
        fonts ? document.fonts.load(`600 20px ${SANS}`) : Promise.resolve(),
        fonts ? document.fonts.load(`500 20px ${SANS}`) : Promise.resolve(),
        loadImage(MONOGRAM_SRC),
    ]).catch(() => undefined);

    await Promise.race([
        loads,
        new Promise((resolve) => setTimeout(resolve, timeoutMs)),
    ]);
}

// ---- Monogram variants (tinted / silhouette), cached ------------------------------
const variants = new Map<string, HTMLCanvasElement>();

function monogramVariant(
    kind: 'tint' | 'flat',
    color: string,
): HTMLCanvasElement | null {
    const img = monogramImage();

    if (!img) {
        return null;
    }

    const key = `${kind}:${color}`;
    const hit = variants.get(key);

    if (hit) {
        return hit;
    }

    const canvas = document.createElement('canvas');
    canvas.width = img.naturalWidth;
    canvas.height = img.naturalHeight;
    const ctx = canvas.getContext('2d');

    if (!ctx) {
        return null;
    }

    ctx.drawImage(img, 0, 0);

    if (kind === 'tint') {
        ctx.globalCompositeOperation = 'multiply';
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.globalCompositeOperation = 'destination-in';
        ctx.drawImage(img, 0, 0);
    } else {
        ctx.globalCompositeOperation = 'source-in';
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, canvas.width, canvas.height);
    }

    variants.set(key, canvas);

    return canvas;
}

// ---- Color helpers ------------------------------------------------------------------
type Rgb = [number, number, number];

function toRgb(hex: string): Rgb {
    const clean = hex.replace('#', '');
    const full =
        clean.length === 3
            ? clean
                  .split('')
                  .map((c) => c + c)
                  .join('')
            : clean.padEnd(6, '0').slice(0, 6);
    const value = Number.parseInt(full, 16);

    if (Number.isNaN(value)) {
        return [42, 41, 37];
    }

    return [(value >> 16) & 255, (value >> 8) & 255, value & 255];
}

function rgba(hex: string, alpha = 1): string {
    const [r, g, b] = toRgb(hex);

    return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

/** Mix a hex color toward white (amount > 0) or black (amount < 0). */
export function shade(hex: string, amount: number): string {
    const target = amount >= 0 ? 255 : 0;
    const t = Math.abs(amount);
    const [r, g, b] = toRgb(hex).map((c) => Math.round(c + (target - c) * t));

    return `rgb(${r}, ${g}, ${b})`;
}

/** Mix two hex colors (t = share of `b`), returned as hex. */
export function mix(a: string, b: string, t: number): string {
    const ca = toRgb(a);
    const cb = toRgb(b);

    return `#${ca
        .map((c, i) =>
            Math.round(c + (cb[i] - c) * t)
                .toString(16)
                .padStart(2, '0'),
        )
        .join('')}`;
}

/** Relative luminance (0 dark … 1 light). */
export function luminance(hex: string): number {
    const [r, g, b] = toRgb(hex).map((c) => {
        const s = c / 255;

        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

// ---- Layer renderer --------------------------------------------------------------------
type Mode = 'color' | 'surface' | 'height';

const BASE_SURFACE: Surface = { metal: 0, rough: 0.46, height: 0.5 };

function surfaceStyle(mode: Mode, surface: Surface | undefined): string {
    const s = surface ?? BASE_SURFACE;

    if (mode === 'surface') {
        return `rgb(0, ${Math.round(s.rough * 255)}, ${Math.round(s.metal * 255)})`;
    }

    const h = Math.round(s.height * 255);

    return `rgb(${h}, ${h}, ${h})`;
}

function paint(
    ctx: CanvasRenderingContext2D,
    p: Paint,
): string | CanvasGradient {
    if (typeof p === 'string') {
        return p;
    }

    const g =
        p.kind === 'linear'
            ? ctx.createLinearGradient(p.x1, p.y1, p.x2, p.y2)
            : ctx.createRadialGradient(p.cx, p.cy, 0, p.cx, p.cy, p.r);
    p.stops.forEach(([offset, color, opacity]) =>
        g.addColorStop(offset, rgba(color, opacity ?? 1)),
    );

    return g;
}

/** Draws spaced caps centered on x (spacing in design units). */
function spaced(
    ctx: CanvasRenderingContext2D,
    text: string,
    x: number,
    y: number,
    spacing: number,
) {
    const chars = [...text];
    const widths = chars.map((c) => ctx.measureText(c).width);
    const total =
        widths.reduce((sum, w) => sum + w, 0) + spacing * (chars.length - 1);
    let cursor = x - total / 2;
    ctx.textAlign = 'left';

    chars.forEach((c, i) => {
        ctx.fillText(c, cursor, y);
        cursor += widths[i] + spacing;
    });
}

function drawText(
    ctx: CanvasRenderingContext2D,
    layer: TextLayer,
    mode: Mode,
    scale: number,
) {
    ctx.font = `${layer.weight} ${layer.size}px ${SANS}`;
    ctx.textBaseline = 'alphabetic';
    const fill =
        mode === 'color'
            ? paint(ctx, layer.fill)
            : surfaceStyle(mode, layer.surface);

    layer.lines.forEach((text, i) => {
        ctx.save();
        ctx.translate(layer.x, layer.y + i * layer.size * layer.lineHeight);
        ctx.transform(layer.condense, 0, -layer.skew, 1, 0, 0);

        if (layer.shadow && mode === 'color') {
            ctx.shadowColor = 'rgba(0,0,0,0.6)';
            ctx.shadowBlur = 2.2 * scale;
            ctx.shadowOffsetY = 0.8 * scale;
        }

        ctx.fillStyle = fill;
        spaced(ctx, text, 0, 0, layer.size * layer.spacing);
        ctx.restore();
    });
}

function drawNfc(ctx: CanvasRenderingContext2D, layer: NfcLayer, mode: Mode) {
    ctx.save();
    ctx.translate(layer.x, layer.y);
    ctx.scale(layer.scale, layer.scale);
    const style =
        mode === 'color'
            ? paint(ctx, layer.color)
            : surfaceStyle(mode, layer.surface);
    ctx.strokeStyle = style;
    ctx.fillStyle = style;
    ctx.lineWidth = 2.4;
    ctx.lineCap = 'round';
    NFC_ARCS.forEach((d) => ctx.stroke(new Path2D(d)));
    ctx.beginPath();
    ctx.arc(-8, 0, 2.2, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
}

function drawMonogram(
    ctx: CanvasRenderingContext2D,
    layer: MonogramLayer,
    mode: Mode,
    scale: number,
    meshMonogram: boolean,
) {
    const img = monogramImage();

    if (!img) {
        return;
    }

    const w = layer.w;
    const h = w * (img.naturalHeight / img.naturalWidth || MONOGRAM_RATIO);
    const x = layer.cx - w / 2;
    const y = layer.cy - h / 2;

    if (layer.style === 'emboss') {
        const flat = (color: string) => monogramVariant('flat', color);
        const base = flat(layer.tint);
        const light = flat('#ffffff');
        const dark = flat('#000000');

        if (!base || !light || !dark) {
            return;
        }

        ctx.save();
        ctx.globalAlpha = layer.opacity ?? 0.75;

        if (mode === 'color') {
            // Highlight up-left, shadow down-right, body in the base tone.
            ctx.globalAlpha *= 0.16;
            ctx.drawImage(light, x - 0.7, y - 0.7, w, h);
            ctx.globalAlpha = (layer.opacity ?? 0.75) * 0.7;
            ctx.drawImage(dark, x + 0.8, y + 0.9, w, h);
            ctx.globalAlpha = layer.opacity ?? 0.75;
            ctx.drawImage(base, x, y, w, h);
        } else if (mode === 'height') {
            ctx.drawImage(flat('#b0b0b0') ?? base, x, y, w, h);
        } else {
            ctx.drawImage(flat('#007500') ?? base, x, y, w, h);
        }

        ctx.restore();

        return;
    }

    // Metal monogram.
    if (meshMonogram) {
        if (mode === 'color') {
            // Contact shadow of the raised mesh.
            const dark = monogramVariant('flat', '#000000');

            if (dark) {
                ctx.save();
                ctx.filter = `blur(${(1.4 * scale).toFixed(1)}px)`;
                ctx.globalAlpha = 0.7;
                ctx.drawImage(dark, x + 1.2, y + 2.2, w, h);
                ctx.restore();
            }
        }

        return;
    }

    if (mode !== 'color') {
        const flat = monogramVariant(
            'flat',
            mode === 'surface' ? '#0042e6' : '#c8c8c8',
        );

        if (flat) {
            ctx.drawImage(flat, x, y, w, h);
        }

        return;
    }

    const tinted = monogramVariant('tint', layer.tint) ?? img;
    ctx.save();
    ctx.shadowColor = 'rgba(0,0,0,0.65)';
    ctx.shadowBlur = 2.4 * scale;
    ctx.shadowOffsetY = 1.4 * scale;
    ctx.drawImage(tinted, x, y, w, h);
    ctx.restore();
}

function drawLayer(
    ctx: CanvasRenderingContext2D,
    layer: Layer,
    mode: Mode,
    scale: number,
    meshMonogram: boolean,
) {
    switch (layer.type) {
        case 'shape': {
            if (layer.only2d) {
                return;
            }

            ctx.save();
            ctx.globalAlpha = layer.opacity ?? 1;
            const path = new Path2D(layer.d);

            if (layer.blur) {
                ctx.filter = `blur(${(layer.blur * scale).toFixed(1)}px)`;
            }

            if (layer.fill !== undefined) {
                if (mode === 'color') {
                    ctx.fillStyle = paint(ctx, layer.fill);
                } else if (layer.surface) {
                    ctx.fillStyle = surfaceStyle(mode, layer.surface);
                } else {
                    ctx.restore();

                    return;
                }

                ctx.fill(path);
            }

            if (layer.stroke !== undefined) {
                ctx.strokeStyle =
                    mode === 'color'
                        ? paint(ctx, layer.stroke)
                        : surfaceStyle(mode, layer.surface);
                ctx.lineWidth = layer.width ?? 1;
                ctx.lineJoin = 'round';
                ctx.stroke(path);
            }

            ctx.restore();

            return;
        }
        case 'text':
            drawText(ctx, layer, mode, scale);

            return;
        case 'nfc':
            drawNfc(ctx, layer, mode);

            return;
        case 'monogram':
            drawMonogram(ctx, layer, mode, scale, meshMonogram);

            return;
        case 'art': {
            const img = cached(layer.src);

            if (img && img.naturalWidth && mode === 'color') {
                ctx.drawImage(img, layer.x, layer.y, layer.w, layer.h);
            }

            return;
        }
    }
}

function prepare(
    scale: number,
    target?: HTMLCanvasElement,
): [HTMLCanvasElement, CanvasRenderingContext2D] {
    const canvas = target ?? document.createElement('canvas');
    canvas.width = Math.round(FACE_W * scale);
    canvas.height = Math.round(FACE_H * scale);
    const ctx = canvas.getContext('2d');

    if (!ctx) {
        throw new Error('2D canvas unavailable');
    }

    ctx.setTransform(scale, 0, 0, scale, 0, 0);
    ctx.textBaseline = 'alphabetic';
    ctx.textAlign = 'left';
    ctx.globalAlpha = 1;
    ctx.globalCompositeOperation = 'source-over';
    ctx.shadowColor = 'transparent';
    ctx.shadowBlur = 0;
    ctx.filter = 'none';

    return [canvas, ctx];
}

function grain(
    ctx: CanvasRenderingContext2D,
    seedStart: number,
    amount = 3200,
) {
    let seed = seedStart;
    const rand = () => {
        seed = (seed * 1664525 + 1013904223) >>> 0;

        return seed / 4294967296;
    };

    for (let i = 0; i < amount; i++) {
        ctx.fillStyle =
            rand() > 0.5 ? 'rgba(255,255,255,0.03)' : 'rgba(0,0,0,0.05)';
        ctx.fillRect(rand() * FACE_W, rand() * FACE_H, 0.5, 0.5);
    }
}

/** Renders one face spec into a canvas (`mode` picks the map). */
export function renderFace(
    spec: TagFaceSpec,
    mode: Mode,
    scale: number,
    options: { target?: HTMLCanvasElement; meshMonogram?: boolean } = {},
): HTMLCanvasElement {
    const [canvas, ctx] = prepare(scale, options.target);

    if (mode !== 'color') {
        ctx.fillStyle = surfaceStyle(mode, BASE_SURFACE);
        ctx.fillRect(0, 0, FACE_W, FACE_H);
    }

    spec.layers.forEach((layer) =>
        drawLayer(ctx, layer, mode, scale, options.meshMonogram ?? false),
    );

    if (mode === 'color') {
        grain(ctx, 7);
    }

    return canvas;
}

/** Natural size of the legacy art (for its placement), when loaded. */
function artSize(options: TagArtworkOptions) {
    const img = cached(artSrc(options));

    return img && img.naturalWidth
        ? { w: img.naturalWidth, h: img.naturalHeight }
        : null;
}

export function frontSpec(options: TagArtworkOptions): TagFaceSpec {
    return frontFace(options, artSize(options));
}

export function backSpec(options: TagArtworkOptions): TagFaceSpec {
    return backFace(options);
}

/** Compatibility helpers (color map of each face, 2D monogram). */
export function drawFront(
    options: TagArtworkOptions,
    scale = ART_SCALE,
    target?: HTMLCanvasElement,
): HTMLCanvasElement {
    return renderFace(frontSpec(options), 'color', scale, { target });
}

export function drawBack(
    options: TagArtworkOptions,
    scale = ART_SCALE,
    target?: HTMLCanvasElement,
): HTMLCanvasElement {
    return renderFace(backSpec(options), 'color', scale, { target });
}

/** Soft radial contact shadow. */
export function drawShadow(): HTMLCanvasElement {
    const canvas = document.createElement('canvas');
    canvas.width = 256;
    canvas.height = 128;
    const ctx = canvas.getContext('2d');

    if (!ctx) {
        return canvas;
    }

    ctx.translate(128, 64);
    ctx.scale(2, 1);
    const g = ctx.createRadialGradient(0, 0, 0, 0, 0, 62);
    g.addColorStop(0, 'rgba(23,23,20,0.55)');
    g.addColorStop(0.45, 'rgba(23,23,20,0.22)');
    g.addColorStop(1, 'rgba(23,23,20,0)');
    ctx.fillStyle = g;
    ctx.beginPath();
    ctx.arc(0, 0, 62, 0, Math.PI * 2);
    ctx.fill();

    return canvas;
}
