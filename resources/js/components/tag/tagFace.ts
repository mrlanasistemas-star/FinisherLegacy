/**
 * The Finisher Legacy Tag artwork as a list of LAYERS (design units,
 * 200 × 420, origin top-left), described once and drawn by two renderers:
 *
 * - TagVisualizer.vue → SVG elements (2D posters, tiles, admin preview);
 * - three/tagArtwork.ts → canvas textures of the 3D model (color, plus
 *   metalness/roughness and height maps from each layer's `surface`).
 *
 * Paths are SVG path strings (canvas draws them with Path2D), so both
 * renderers paint exactly the same shapes. Carbon patterns (twill stripes,
 * forged-carbon flakes) are generated here as plain paths, deterministic
 * (seeded), so every render of a design is identical.
 */
import type { TagArt } from '@/components/three/tagStageContext';
import {
    BACK,
    BACK_SPACING,
    BRAND_LINE,
    BRAND_SPACING,
    DISCIPLINE_SPACING,
    FACE_H,
    FACE_W,
    FRONT,
    FRONT_ART,
    FRONT_TAP,
    NAME_SPACING,
    PHRASE_SPACING,
    artPlacement,
    disciplineSize,
    estimateSans,
    fitLine,
    layoutPhrase,
    nameSize,
    tagText,
    tapLine,
} from './tagLayout';
import type { TagMetal, TagPreset } from './tagPresets';
import {
    MONOGRAM_TINT,
    TAG_INK,
    TAG_METALS,
    localizePhrase,
    presetOf,
} from './tagPresets';

export type Stop = readonly [offset: number, color: string, opacity?: number];

export type Paint =
    | string
    | {
          kind: 'linear';
          x1: number;
          y1: number;
          x2: number;
          y2: number;
          stops: readonly Stop[];
      }
    | {
          kind: 'radial';
          cx: number;
          cy: number;
          r: number;
          stops: readonly Stop[];
      };

/** How a layer looks to light in 3D: metalness, roughness, relief (0…1). */
export type Surface = { metal: number; rough: number; height: number };

export type ShapeLayer = {
    type: 'shape';
    d: string;
    fill?: Paint;
    stroke?: Paint;
    width?: number;
    opacity?: number;
    surface?: Surface;
    /** Only drawn in 2D (sheen/specular fakes the 3D gets from real light). */
    only2d?: boolean;
    /** Soft blur (design units) — glows. */
    blur?: number;
};

export type MonogramLayer = {
    type: 'monogram';
    cx: number;
    cy: number;
    w: number;
    /** `metal`: the raised rose-gold monogram; `emboss`: a faint watermark. */
    style: 'metal' | 'emboss';
    tint: string;
    opacity?: number;
};

export type TextLayer = {
    type: 'text';
    lines: string[];
    /** Center x, baseline of the first line. */
    x: number;
    y: number;
    size: number;
    lineHeight: number;
    weight: number;
    /** Letter spacing in em. */
    spacing: number;
    /** Horizontal scale (condensed) and italic skew (tan of the angle). */
    condense: number;
    skew: number;
    fill: Paint;
    shadow?: boolean;
    surface?: Surface;
};

export type NfcLayer = {
    type: 'nfc';
    x: number;
    y: number;
    scale: number;
    color: Paint;
    surface?: Surface;
};

export type ArtLayer = {
    type: 'art';
    src: string;
    x: number;
    y: number;
    w: number;
    h: number;
};

export type Layer =
    ShapeLayer | MonogramLayer | TextLayer | NfcLayer | ArtLayer;

export type TagFaceSpec = {
    layers: Layer[];
    /** Metal of the bezel. */
    metal: TagMetal;
    preset: TagPreset;
};

// ---- Surfaces ---------------------------------------------------------------
const PRINT: Surface = { metal: 0, rough: 0.46, height: 0.5 };
const SATIN: Surface = { metal: 0.15, rough: 0.32, height: 0.5 };
const INK: Surface = { metal: 0.9, rough: 0.26, height: 0.62 };
const RIDGE: Surface = { metal: 0, rough: 0.5, height: 0.56 };
const GROOVE: Surface = { metal: 0, rough: 0.42, height: 0.44 };

// ---- Helpers -----------------------------------------------------------------
const n = (v: number) => Number(v.toFixed(2));

function poly(points: [number, number][]): string {
    return (
        points.map(([x, y], i) => `${i ? 'L' : 'M'}${n(x)} ${n(y)}`).join(' ') +
        ' Z'
    );
}

function line(points: [number, number][]): string {
    return points
        .map(([x, y], i) => `${i ? 'L' : 'M'}${n(x)} ${n(y)}`)
        .join(' ');
}

function linear(
    x1: number,
    y1: number,
    x2: number,
    y2: number,
    stops: Stop[],
): Paint {
    return { kind: 'linear', x1, y1, x2, y2, stops };
}

function metalPaint(
    metal: TagMetal,
    x1 = 0,
    y1 = 0,
    x2 = 200,
    y2 = 140,
): Paint {
    const m = TAG_METALS[metal];

    return linear(x1, y1, x2, y2, [
        [0, m.mid],
        [0.22, m.light],
        [0.45, m.mid],
        [0.7, m.dark],
        [0.86, m.light],
        [1, m.mid],
    ]);
}

const inkPaint = (y1: number, y2: number): Paint =>
    linear(0, y1, 0, y2, [
        [0, TAG_INK.light],
        [0.55, TAG_INK.mid],
        [1, TAG_INK.dark],
    ]);

function rng(seed: number) {
    let s = seed >>> 0;

    return () => {
        s = (s * 1664525 + 1013904223) >>> 0;

        return s / 4294967296;
    };
}

const cache = new Map<string, string>();

/**
 * Carbon twill: parallel diagonal stripes covering the face, `angle` in
 * degrees from horizontal (rising to the right).
 */
export function stripesPath(
    angle: number,
    spacing: number,
    ratio: number,
    phase = 0,
): string {
    const key = `s${angle}-${spacing}-${ratio}-${phase}`;
    const hit = cache.get(key);

    if (hit) {
        return hit;
    }

    const a = (angle * Math.PI) / 180;
    const dir = { x: Math.cos(a), y: -Math.sin(a) };
    const nor = { x: Math.sin(a), y: Math.cos(a) };
    const c = { x: FACE_W / 2, y: FACE_H / 2 };
    const L = 250;
    const parts: string[] = [];

    for (let s = -L + phase * spacing; s < L; s += spacing) {
        const w = spacing * ratio;
        const p = (o: number, t: number): [number, number] => [
            c.x + nor.x * o + dir.x * t,
            c.y + nor.y * o + dir.y * t,
        ];
        parts.push(poly([p(s, -L), p(s, L), p(s + w, L), p(s + w, -L)]));
    }

    const d = parts.join(' ');
    cache.set(key, d);

    return d;
}

/** Forged carbon: chopped-fiber flakes in `groups` shades. */
export function forgedPaths(seed = 7, count = 230, groups = 4): string[] {
    const key = `f${seed}-${count}-${groups}`;
    const hit = cache.get(key);

    if (hit) {
        return hit.split('|');
    }

    const rand = rng(seed);
    const buckets: string[][] = Array.from({ length: groups }, () => []);

    for (let i = 0; i < count; i++) {
        const cx = rand() * (FACE_W + 30) - 15;
        const cy = rand() * (FACE_H + 30) - 15;
        const len = 8 + rand() * 18;
        const wid = 3.5 + rand() * 7;
        const ang = rand() * Math.PI;
        const ca = Math.cos(ang);
        const sa = Math.sin(ang);
        // An irregular chopped flake: 6 jittered points around a rectangle.
        const local: [number, number][] = [
            [-len / 2, -wid / 2],
            [0, -wid / 2 - rand() * 2.5],
            [len / 2, -wid / 2 + rand() * 2],
            [len / 2 + rand() * 2.5, wid / 2],
            [0, wid / 2 + rand() * 2.5],
            [-len / 2 - rand() * 2.5, wid / 2 - rand() * 2],
        ];
        const pts = local.map(
            ([x, y]) =>
                [cx + x * ca - y * sa, cy + x * sa + y * ca] as [
                    number,
                    number,
                ],
        );
        buckets[Math.floor(rand() * groups)].push(poly(pts));
    }

    const paths = buckets.map((b) => b.join(' '));
    cache.set(key, paths.join('|'));

    return paths;
}

/** A diagonal band from the left edge (yL) to the right edge (yR). */
function band(yL: number, yR: number, thickness: number): string {
    return poly([
        [-6, yL],
        [206, yR],
        [206, yR + thickness],
        [-6, yL + thickness],
    ]);
}

// ---- Base + pattern per preset -------------------------------------------------
function baseLayers(preset: TagPreset, back: boolean): Layer[] {
    const [c0, c1, c2] = preset.base;
    const layers: Layer[] = [
        {
            type: 'shape',
            d: poly([
                [-6, -6],
                [206, -6],
                [206, 426],
                [-6, 426],
            ]),
            fill: linear(0, 0, 200, 420, [
                [0, c0],
                [0.5, c1],
                [1, c2],
            ]),
            surface: PRINT,
        },
    ];

    if (preset.pattern === 'twill') {
        const dark = preset.slug === 'carmesi' ? 0.26 : 0.42;
        layers.push(
            {
                type: 'shape',
                d: stripesPath(62, 3.6, 0.5),
                fill: '#000000',
                opacity: back ? dark * 0.8 : dark,
                surface: GROOVE,
            },
            {
                type: 'shape',
                d: stripesPath(62, 3.6, 0.16, 0.62),
                fill: '#ffffff',
                opacity: preset.slug === 'carmesi' ? 0.07 : 0.06,
                surface: RIDGE,
            },
        );
    } else {
        const shades = ['#232326', '#2e2e32', '#1b1b1e', '#3a3a3f'];
        forgedPaths(back ? 19 : 7, 420).forEach((d, i) => {
            layers.push({
                type: 'shape',
                d,
                fill: shades[i % shades.length],
                opacity: i === 3 ? 0.45 : 0.85,
                surface: i === 3 ? RIDGE : PRINT,
            });
        });
        // Fiber sheen inside the flakes.
        layers.push({
            type: 'shape',
            d: stripesPath(28, 1.6, 0.35),
            fill: '#000000',
            opacity: 0.18,
            surface: GROOVE,
        });
    }

    return layers;
}

/** Swooshes, panels and gold pinstripes of each approved design. */
function decorLayers(preset: TagPreset): Layer[] {
    const metal = TAG_METALS[preset.metal];
    const gold = (d: string, width: number, opacity = 1): ShapeLayer => ({
        type: 'shape',
        d,
        stroke: linear(0, 0, 200, 0, [
            [0, metal.dark],
            [0.35, metal.light],
            [0.6, metal.mid],
            [1, metal.light],
        ]),
        width,
        opacity,
        surface: INK,
    });

    switch (preset.slug) {
        case 'carmesi':
            return [
                // Lighter crimson wedge from the top-left corner.
                {
                    type: 'shape',
                    d: poly([
                        [-6, -6],
                        [132, -6],
                        [-6, 168],
                    ]),
                    fill: linear(0, 0, 90, 120, [
                        [0, '#d42245'],
                        [1, '#a3152f'],
                    ]),
                    opacity: 0.75,
                    surface: SATIN,
                },
                // Lower dark facets (smooth satin, no stripes).
                {
                    type: 'shape',
                    d: poly([
                        [-6, 332],
                        [206, 244],
                        [206, 426],
                        [-6, 426],
                    ]),
                    fill: linear(0, 250, 0, 420, [
                        [0, '#5e0919'],
                        [1, '#2a030a'],
                    ]),
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: poly([
                        [70, 426],
                        [206, 300],
                        [206, 426],
                    ]),
                    fill: '#7a0d22',
                    opacity: 0.55,
                    surface: SATIN,
                },
                // The bright satin swoosh + gold pinstripe on its top edge.
                {
                    type: 'shape',
                    d: band(296, 200, 30),
                    fill: linear(0, 300, 200, 200, [
                        [0, '#a5142f'],
                        [0.55, '#d82a4e'],
                        [1, '#8c0f27'],
                    ]),
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: band(326, 230, 6),
                    fill: '#4a0612',
                    opacity: 0.7,
                    surface: SATIN,
                },
                gold(
                    line([
                        [-6, 296],
                        [206, 200],
                    ]),
                    1.7,
                ),
                gold(
                    line([
                        [-6, 334],
                        [206, 246],
                    ]),
                    0.7,
                    0.6,
                ),
            ];
        case 'rose':
            return [
                {
                    type: 'shape',
                    d: poly([
                        [-6, -6],
                        [104, -6],
                        [-6, 128],
                    ]),
                    fill: linear(0, 0, 80, 100, [
                        [0, '#e6a7aa'],
                        [1, '#b9767c'],
                    ]),
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: poly([
                        [-6, 372],
                        [206, 282],
                        [206, 426],
                        [-6, 426],
                    ]),
                    fill: linear(0, 290, 0, 420, [
                        [0, '#141416'],
                        [1, '#08080a'],
                    ]),
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: poly([
                        [60, 426],
                        [206, 312],
                        [206, 426],
                    ]),
                    fill: '#1c1c1f',
                    opacity: 0.85,
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: band(318, 226, 38),
                    fill: linear(0, 320, 200, 230, [
                        [0, '#b87880'],
                        [0.5, '#e3a5a7'],
                        [1, '#a5646b'],
                    ]),
                    surface: SATIN,
                },
                gold(
                    line([
                        [-6, 318],
                        [206, 226],
                    ]),
                    1.5,
                ),
                gold(
                    line([
                        [-6, 364],
                        [206, 272],
                    ]),
                    0.8,
                    0.75,
                ),
            ];
        case 'grafito-oro':
            return [
                {
                    type: 'shape',
                    d: poly([
                        [-6, 40],
                        [38, 18],
                        [70, 190],
                        [-6, 246],
                    ]),
                    fill: '#0c0c0d',
                    opacity: 0.55,
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: poly([
                        [-6, 292],
                        [86, 248],
                        [128, 426],
                        [-6, 426],
                    ]),
                    fill: linear(0, 260, 100, 420, [
                        [0, '#1d1d20'],
                        [1, '#0b0b0c'],
                    ]),
                    opacity: 0.92,
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: poly([
                        [128, 426],
                        [206, 330],
                        [206, 426],
                    ]),
                    fill: '#121214',
                    opacity: 0.9,
                    surface: SATIN,
                },
                gold(
                    line([
                        [-6, 270],
                        [140, 206],
                    ]),
                    1.1,
                    0.9,
                ),
                // The gold blade on the right edge.
                {
                    type: 'shape',
                    d: poly([
                        [194, 150],
                        [201, 144],
                        [189, 250],
                        [201, 244],
                        [168, 392],
                        [179, 274],
                        [166, 280],
                    ]),
                    fill: linear(160, 150, 200, 390, [
                        [0, '#fbe2a8'],
                        [0.4, '#d9a453'],
                        [0.7, '#a7712f'],
                        [1, '#f0c97f'],
                    ]),
                    surface: INK,
                },
            ];
        case 'carbono-forjado':
        default:
            return [
                {
                    type: 'shape',
                    d: poly([
                        [-6, 324],
                        [84, 288],
                        [102, 274],
                        [206, 236],
                        [206, 426],
                        [-6, 426],
                    ]),
                    fill: linear(0, 260, 0, 420, [
                        [0, '#121214'],
                        [1, '#060607'],
                    ]),
                    surface: SATIN,
                },
                {
                    type: 'shape',
                    d: poly([
                        [-6, 356],
                        [96, 314],
                        [206, 280],
                        [206, 426],
                        [-6, 426],
                    ]),
                    fill: '#17171a',
                    opacity: 0.8,
                    surface: SATIN,
                },
                gold(
                    line([
                        [-6, 324],
                        [84, 288],
                        [102, 274],
                        [206, 236],
                    ]),
                    1.7,
                ),
            ];
    }
}

function vignette(): Layer {
    return {
        type: 'shape',
        d: poly([
            [-6, -6],
            [206, -6],
            [206, 426],
            [-6, 426],
        ]),
        fill: {
            kind: 'radial',
            cx: 100,
            cy: 200,
            r: 250,
            stops: [
                [0.45, '#000000', 0],
                [1, '#000000', 0.42],
            ],
        },
    };
}

/** A soft diagonal sheen — 2D only (3D gets real reflections). */
function sheen(): Layer {
    return {
        type: 'shape',
        d: poly([
            [-6, -6],
            [206, -6],
            [206, 426],
            [-6, 426],
        ]),
        fill: linear(0, 0, 200, 160, [
            [0.25, '#ffffff', 0],
            [0.5, '#ffffff', 0.09],
            [0.75, '#ffffff', 0],
        ]),
        only2d: true,
    };
}

function brandLine(y: number): TextLayer {
    const size = 8.2;

    return {
        type: 'text',
        lines: [BRAND_LINE],
        x: 100,
        y,
        size,
        lineHeight: 1,
        weight: 600,
        spacing: BRAND_SPACING,
        condense: 1,
        skew: 0,
        fill: inkPaint(-size, 0),
        surface: INK,
    };
}

// ---- Faces -----------------------------------------------------------------------
export type FaceInput = Pick<
    TagArt,
    | 'name'
    | 'subtitle'
    | 'year'
    | 'accent'
    | 'frontArt'
    | 'nameLine'
    | 'disciplineLine'
    | 'backLine'
    | 'preset'
    | 'phrase'
    | 'locale'
>;

/** Legacy destination art is used only when there is no preset. */
export function usesArt(input: FaceInput): boolean {
    return !input.preset && !!input.frontArt;
}

export function frontFace(
    input: FaceInput,
    art?: { w: number; h: number } | null,
): TagFaceSpec {
    const preset = presetOf(input.preset);
    const layers: Layer[] = [];

    if (usesArt(input) && input.frontArt) {
        return artFront(input, preset, art ?? { w: 900, h: 1310 });
    }

    layers.push(...baseLayers(preset, false), ...decorLayers(preset));
    // A default phrase is printed in the visitor's language (never mixed).
    const phrase = (localizePhrase(input.phrase, input.locale) ?? '')
        .trim()
        .toLocaleUpperCase('es-MX');

    if (phrase) {
        const wm = preset.bigWatermark
            ? { cx: 100, cy: 266, w: 158 }
            : FRONT.watermark;
        layers.push({
            type: 'monogram',
            ...wm,
            style: 'emboss',
            tint: '#000000',
            opacity: preset.bigWatermark ? 0.5 : 0.38,
        });
        const box = preset.phraseBox ?? {
            y: FRONT.phraseY,
            maxH: FRONT.phraseMaxH,
        };
        const block = layoutPhrase(phrase, box.maxH);
        const step = block.size * block.lineHeight;
        const top = box.y - (step * block.lines.length) / 2 + block.size * 0.82;
        layers.push(
            {
                type: 'monogram',
                cx: 100,
                cy: FRONT.monogramY,
                w: FRONT.monogramW,
                style: 'metal',
                tint: MONOGRAM_TINT,
            },
            {
                type: 'text',
                lines: block.lines,
                x: 100,
                y: top,
                size: block.size,
                lineHeight: block.lineHeight,
                weight: 700,
                spacing: PHRASE_SPACING,
                condense: FRONT.condense,
                skew: FRONT.skew,
                fill: inkPaint(-block.size * 0.8, block.size * 0.1),
                shadow: true,
                surface: INK,
            },
            brandLine(FRONT.brandY),
            {
                type: 'nfc',
                x: 102,
                y: FRONT.nfcY,
                scale: 0.62,
                color: inkPaint(-12, 12),
                surface: INK,
            },
        );
    } else {
        const tap = tapLine(input.locale);
        const size = fitLine(tap, estimateSans, {
            max: 10,
            min: 6,
            spacing: 0.36,
            width: 150,
        });
        layers.push(
            {
                type: 'monogram',
                cx: 100,
                cy: FRONT_TAP.monogramY,
                w: FRONT.monogramW,
                style: 'metal',
                tint: MONOGRAM_TINT,
            },
            {
                type: 'nfc',
                x: 102,
                y: FRONT_TAP.nfcY,
                scale: 0.85,
                color: inkPaint(-16, 16),
                surface: INK,
            },
            {
                type: 'text',
                lines: [tap],
                x: 100,
                y: FRONT_TAP.tapY,
                size,
                lineHeight: 1,
                weight: 500,
                spacing: 0.36,
                condense: 1,
                skew: 0,
                fill: inkPaint(-size, 0),
                surface: INK,
            },
            {
                type: 'shape',
                d: poly([
                    [90, FRONT_TAP.ruleY],
                    [110, FRONT_TAP.ruleY],
                    [110, FRONT_TAP.ruleY + 0.9],
                    [90, FRONT_TAP.ruleY + 0.9],
                ]),
                fill: TAG_INK.mid,
                surface: INK,
            },
        );
    }

    layers.push(vignette(), sheen());

    return { layers, metal: preset.metal, preset };
}

/** A collection with destination artwork and no preset (legacy data). */
function artFront(
    input: FaceInput,
    preset: TagPreset,
    art: { w: number; h: number },
): TagFaceSpec {
    const text = tagText(input);
    const place = artPlacement(art.w, art.h);
    const fadeTop = Math.max(FRONT_ART.artTop, place.y);
    const layers: Layer[] = [
        ...baseLayers(presetOf('grafito-oro'), false).slice(0, 1),
        { type: 'art', src: input.frontArt ?? '', ...place },
        {
            type: 'shape',
            d: poly([
                [-6, -6],
                [206, -6],
                [206, fadeTop],
                [-6, fadeTop],
            ]),
            fill: '#0b0b0c',
            surface: PRINT,
        },
        {
            type: 'shape',
            d: poly([
                [-6, fadeTop - 0.5],
                [206, fadeTop - 0.5],
                [206, fadeTop + FRONT_ART.artFade],
                [-6, fadeTop + FRONT_ART.artFade],
            ]),
            fill: linear(0, fadeTop, 0, fadeTop + FRONT_ART.artFade, [
                [0, '#0b0b0c', 1],
                [0.55, '#0b0b0c', 0.45],
                [1, '#0b0b0c', 0],
            ]),
        },
        {
            type: 'monogram',
            cx: 100,
            cy: FRONT_ART.monogramY,
            w: FRONT_ART.monogramW,
            style: 'metal',
            tint: MONOGRAM_TINT,
        },
        {
            type: 'shape',
            d: poly([
                [100 - FRONT_ART.ruleW / 2, FRONT_ART.ruleY],
                [100 + FRONT_ART.ruleW / 2, FRONT_ART.ruleY],
                [100 + FRONT_ART.ruleW / 2, FRONT_ART.ruleY + 0.8],
                [100 - FRONT_ART.ruleW / 2, FRONT_ART.ruleY + 0.8],
            ]),
            fill: TAG_INK.mid,
            surface: INK,
        },
    ];
    const size = nameSize(text.name, estimateSans);
    layers.push({
        type: 'text',
        lines: [text.name],
        x: 100,
        y: FRONT_ART.nameY,
        size,
        lineHeight: 1,
        weight: 600,
        spacing: NAME_SPACING,
        condense: 1,
        skew: 0,
        fill: '#f1e6d4',
        shadow: true,
        surface: PRINT,
    });

    if (text.discipline) {
        const small = disciplineSize(text.discipline, estimateSans);
        layers.push({
            type: 'text',
            lines: [text.discipline],
            x: 100,
            y: FRONT_ART.disciplineY,
            size: small,
            lineHeight: 1,
            weight: 500,
            spacing: DISCIPLINE_SPACING,
            condense: 1,
            skew: 0,
            fill: TAG_COLORS_GOLD_SOFT,
            surface: INK,
        });
    }

    layers.push(vignette(), sheen());

    return { layers, metal: preset.metal, preset };
}

const TAG_COLORS_GOLD_SOFT = '#e6d1b5';

export function backFace(input: FaceInput): TagFaceSpec {
    const preset = presetOf(input.preset);
    const text = tagText(input);
    const size = Math.min(
        ...text.back.map((l) =>
            fitLine(l, estimateSans, {
                max: 9.5,
                min: 6,
                spacing: BACK_SPACING,
                width: 150,
            }),
        ),
    );
    const layers: Layer[] = [
        ...baseLayers(preset, true),
        // A calm dark field behind the copy.
        {
            type: 'shape',
            d: poly([
                [-6, 236],
                [206, 196],
                [206, 426],
                [-6, 426],
            ]),
            fill: linear(0, 200, 0, 420, [
                [0, '#000000', 0.35],
                [1, '#000000', 0.6],
            ]),
            surface: SATIN,
        },
        {
            type: 'shape',
            d: line([
                [-6, 236],
                [206, 196],
            ]),
            stroke: metalPaint(preset.metal, 0, 0, 200, 0),
            width: 1.2,
            surface: INK,
        },
        {
            type: 'monogram',
            cx: 100,
            cy: BACK.monogramY,
            w: BACK.monogramW,
            style: 'metal',
            tint: MONOGRAM_TINT,
        },
        {
            type: 'text',
            lines: text.back,
            x: 100,
            y: BACK.lineY + 26,
            size,
            lineHeight: BACK.lineGap / size,
            weight: 600,
            spacing: BACK_SPACING,
            condense: 1,
            skew: 0,
            fill: inkPaint(-size, 0),
            surface: INK,
        },
        {
            type: 'nfc',
            x: 102,
            y: BACK.nfcY + 16,
            scale: 0.9,
            color: inkPaint(-16, 16),
            surface: INK,
        },
        brandLine(BACK.brandY),
        vignette(),
        sheen(),
    ];

    return { layers, metal: preset.metal, preset };
}

/** Metal gradient of the bezel (2D). */
export function bezelPaint(metal: TagMetal): Paint {
    return metalPaint(metal, 0, 0, FACE_W, FACE_H * 0.62);
}
