/**
 * Shared geometry + layout of the Finisher Legacy Tag (approved design
 * 2026-12, docs/cambios/image*.png), used by the SVG drawing
 * (TagVisualizer.vue), the canvas textures (three/tagArtwork.ts) and the
 * 3D mesh (three/tagModel.ts) so all of them read as the same object:
 *
 * - FACE: a vertical card ≈ 1 : 2.1 (200 × 420 design units) with
 *   CHAMFERED (cut, octagonal) corners — not rounded — and a horizontal
 *   rounded slot near the top for the flat black webbing strap.
 * - FRAME: a thin polished metal bezel around the edge (rose gold,
 *   champagne gold or silver, see tagPresets.ts).
 * - Rigid PVC card 1.0–1.5 mm, HD print, gloss finish.
 *
 * The artwork itself (palettes, carbon patterns, swooshes, phrase) is
 * described once as a list of layers in tagFace.ts.
 *
 * Text layout uses the `estimateSans` approximation everywhere (SVG and
 * canvas), so line breaks and sizes are identical in 2D and 3D.
 */
import { TAG_LINES, tagLocale } from './tagPresets';

/** Width of `text` at font size 1 (design units). */
export type Measure = (text: string) => number;

/** Face size in design units (≈ 1 : 2.1, like the approved renders). */
export const FACE_W = 200;
export const FACE_H = 420;
/** 45° corner cut (design units along each edge). */
export const CHAMFER = 30;
/** Tiny machined radius at every vertex of the octagon. */
export const VERTEX_R = 2.6;
/** Visible width of the metal bezel on the face. */
export const FRAME = 4.4;

/** Horizontal slot (rounded rectangle) near the top edge. */
export const SLOT = { cx: 100, cy: 30, halfW: 31, halfH: 9, r: 6.5 } as const;

/** Flat webbing strap: width across the slot. */
export const STRAP_W = 46;

/** Usable text width on the face. */
export const TAG_TEXT_W = 156;

/** Brand manual §5.2 palette (+ the new metallic inks). */
export const TAG_COLORS = {
    gold: '#c9ae8b',
    goldSoft: '#e6d1b5',
    carbon: '#0b0b0c',
    carbonLight: '#18181a',
} as const;

/** Spanish default back line (see TAG_LINES for every language). */
export const DEFAULT_BACK_LINE = TAG_LINES.es.back;
export const BRAND_LINE = 'FINISHER LEGACY';
/** Front line of the no-phrase variant, in the tag's language. */
export function tapLine(locale?: string | null): string {
    return TAG_LINES[tagLocale(locale)].tap;
}

/**
 * The back line in the tag's language: empty or one of the default lines
 * (any language) → the default of `locale`; a custom line as typed.
 */
export function backLineFor(
    backLine: string | null | undefined,
    locale?: string | null,
): string {
    const typed = backLine?.trim().toLocaleUpperCase('es-MX') ?? '';
    const isDefault =
        !typed ||
        Object.values(TAG_LINES).some((lines) => lines.back === typed);

    return isDefault ? TAG_LINES[tagLocale(locale)].back : typed;
}
export const MONOGRAM_SRC = '/images/brand/logo/fl-monograma.png';
/** fl-monograma.png is 800 × 361. */
export const MONOGRAM_RATIO = 361 / 800;

/** Front layout with a phrase (image2.png). */
export const FRONT = {
    monogramY: 102,
    monogramW: 110,
    /** Phrase block: vertical center + max height. */
    phraseY: 184,
    phraseMaxH: 84,
    phraseW: 166,
    phraseMax: 23,
    phraseMin: 10,
    /** Bold italic condensed caps. */
    condense: 0.78,
    skew: 0.2,
    brandY: 364,
    nfcY: 392,
    watermark: { cx: 120, cy: 324, w: 88 },
} as const;

/** Front layout without phrase — "ACERCA TU CELULAR" / "TAP NFC" (image.png). */
export const FRONT_TAP = {
    monogramY: 108,
    nfcY: 340,
    tapY: 370,
    ruleY: 384,
} as const;

/** Front of a legacy destination artwork (collections with front art). */
export const FRONT_ART = {
    monogramY: 74,
    monogramW: 64,
    ruleY: 98,
    ruleW: 20,
    nameY: 118,
    disciplineY: 132,
    artTop: 138,
    artFade: 56,
} as const;

/** Back layout. */
export const BACK = {
    monogramY: 150,
    monogramW: 96,
    ruleY: 190,
    ruleW: 22,
    lineY: 218,
    lineGap: 15,
    nfcY: 300,
    brandY: 380,
} as const;

const NARROW = new Set([..."iljtfrI.,:;!|'’ "]);
const WIDE = new Set([...'mwMWÑQOGD@']);

/** Approximate Montserrat caps width (em), without letter spacing. */
export const estimateSans: Measure = (text) =>
    [...text].reduce(
        (sum, c) =>
            sum +
            (c === ' ' ? 0.3 : NARROW.has(c) ? 0.32 : WIDE.has(c) ? 0.9 : 0.7),
        0,
    );

/** Bold caps run ~6% wider than the regular estimate. */
export const estimateBold: Measure = (text) => estimateSans(text) * 1.06;

/**
 * The collection name without a trailing year ("Cozumel 2026" → "Cozumel")
 * — the year belongs to the discipline line.
 */
export function displayName(name: string, year: string | null): string {
    const trimmed = name.trim() || 'Tu colección';

    if (year && trimmed.endsWith(year)) {
        return trimmed.slice(0, -year.length).trim() || trimmed;
    }

    return trimmed;
}

/** Size that fits one line of spaced caps (letter spacing in em). */
export function fitLine(
    text: string,
    measure: Measure,
    { width = TAG_TEXT_W, max = 12, min = 7, spacing = 0.18 } = {},
): number {
    const chars = [...text].length;
    const em = measure(text) + spacing * Math.max(chars - 1, 0);

    return Math.max(min, Math.min(max, width / Math.max(em, 0.01)));
}

export const NAME_SPACING = 0.26;
export const DISCIPLINE_SPACING = 0.32;
export const BACK_SPACING = 0.32;
export const BRAND_SPACING = 0.3;
export const PHRASE_SPACING = 0.04;

export function nameSize(text: string, measure: Measure): number {
    return fitLine(text, measure, { max: 14, min: 7, spacing: NAME_SPACING });
}

export function disciplineSize(text: string, measure: Measure): number {
    return fitLine(text, measure, {
        max: 7.2,
        min: 5,
        spacing: DISCIPLINE_SPACING,
    });
}

/** "TU HISTORIA SIGUE VIVA" → ["TU HISTORIA", "SIGUE VIVA"] (balanced). */
export function splitBackLine(text: string): string[] {
    const words = text.trim().split(/\s+/).filter(Boolean);

    if (words.length < 3 || text.length <= 14) {
        return [text.trim()];
    }

    let best = 1;
    let bestDiff = Infinity;

    for (let i = 1; i < words.length; i++) {
        const diff = Math.abs(
            words.slice(0, i).join(' ').length -
                words.slice(i).join(' ').length,
        );

        if (diff < bestDiff) {
            bestDiff = diff;
            best = i;
        }
    }

    return [words.slice(0, best).join(' '), words.slice(best).join(' ')];
}

/**
 * The phrase as 1–4 balanced lines at the largest size that fits the
 * phrase block (bold condensed caps). Deterministic: SVG and canvas get
 * the same breaks.
 */
export function layoutPhrase(
    phrase: string,
    maxH: number = FRONT.phraseMaxH,
): {
    lines: string[];
    size: number;
    lineHeight: number;
} {
    const words = phrase.trim().split(/\s+/).filter(Boolean);
    const width = (line: string) =>
        (estimateBold(line) +
            PHRASE_SPACING * Math.max([...line].length - 1, 0)) *
        FRONT.condense;
    let best = { lines: [words.join(' ')], size: 0, lineHeight: 1.12 };

    for (let count = 1; count <= Math.min(4, words.length); count++) {
        const lines = balancedSplit(words, count, width);
        const widest = Math.max(...lines.map(width));
        const lineHeight = 1.12;
        const size = Math.min(
            FRONT.phraseMax,
            FRONT.phraseW / Math.max(widest, 0.01),
            maxH / (count * lineHeight),
        );

        // Prefer fewer lines unless more lines are clearly larger.
        if (size > best.size * 1.08) {
            best = { lines, size, lineHeight };
        }
    }

    return {
        ...best,
        size: Math.max(FRONT.phraseMin, best.size),
    };
}

/** Splits words into `count` lines minimizing the widest line. */
function balancedSplit(
    words: string[],
    count: number,
    width: (line: string) => number,
): string[] {
    if (count <= 1) {
        return [words.join(' ')];
    }

    let best: string[] = [words.join(' ')];
    let bestWidth = Infinity;
    const walk = (start: number, left: number, acc: string[]) => {
        if (left === 1) {
            const lines = [...acc, words.slice(start).join(' ')];
            const widest = Math.max(...lines.map(width));

            if (widest < bestWidth) {
                bestWidth = widest;
                best = lines;
            }

            return;
        }

        for (let end = start + 1; end <= words.length - left + 1; end++) {
            walk(end, left - 1, [...acc, words.slice(start, end).join(' ')]);
        }
    };
    walk(0, count, []);

    return best;
}

// ---- Outline geometry ------------------------------------------------------
export type Pt = { x: number; y: number };

/** A path as move/line/quad commands (SVG and THREE.Shape both use it). */
export type PathCmd =
    | { c: 'M' | 'L'; x: number; y: number }
    | { c: 'Q'; cx: number; cy: number; x: number; y: number };

/** The octagon's 8 vertices (clockwise in screen space), inset by `d`. */
export function octagon(d = 0): Pt[] {
    const c = CHAMFER;
    const base: Pt[] = [
        { x: c, y: 0 },
        { x: FACE_W - c, y: 0 },
        { x: FACE_W, y: c },
        { x: FACE_W, y: FACE_H - c },
        { x: FACE_W - c, y: FACE_H },
        { x: c, y: FACE_H },
        { x: 0, y: FACE_H - c },
        { x: 0, y: c },
    ];

    return d === 0 ? base : insetPolygon(base, d);
}

/** Offsets a convex clockwise (screen) polygon inwards by `d`. */
export function insetPolygon(points: Pt[], d: number): Pt[] {
    const n = points.length;
    const lines = points.map((p, i) => {
        const q = points[(i + 1) % n];
        const dx = q.x - p.x;
        const dy = q.y - p.y;
        const len = Math.hypot(dx, dy) || 1;
        // Inward normal of a clockwise (y-down) polygon.
        const nx = -dy / len;
        const ny = dx / len;

        return {
            p: { x: p.x + nx * d, y: p.y + ny * d },
            dir: { x: dx / len, y: dy / len },
        };
    });

    return lines.map((line, i) => {
        const prev = lines[(i - 1 + n) % n];

        return intersect(prev.p, prev.dir, line.p, line.dir);
    });
}

function intersect(p1: Pt, d1: Pt, p2: Pt, d2: Pt): Pt {
    const det = d1.x * d2.y - d1.y * d2.x;

    if (Math.abs(det) < 1e-9) {
        return p2;
    }

    const t = ((p2.x - p1.x) * d2.y - (p2.y - p1.y) * d2.x) / det;

    return { x: p1.x + d1.x * t, y: p1.y + d1.y * t };
}

/** Polygon with every vertex softened by a quadratic of radius `r`. */
export function roundedPolygon(points: Pt[], r = VERTEX_R): PathCmd[] {
    const n = points.length;
    const cmds: PathCmd[] = [];

    points.forEach((v, i) => {
        const prev = points[(i - 1 + n) % n];
        const next = points[(i + 1) % n];
        const toPrev = unit(prev, v);
        const toNext = unit(next, v);
        const a = { x: v.x + toPrev.x * r, y: v.y + toPrev.y * r };
        const b = { x: v.x + toNext.x * r, y: v.y + toNext.y * r };
        cmds.push({ c: i === 0 ? 'M' : 'L', x: a.x, y: a.y });
        cmds.push({ c: 'Q', cx: v.x, cy: v.y, x: b.x, y: b.y });
    });

    return cmds;
}

function unit(to: Pt, from: Pt): Pt {
    const dx = to.x - from.x;
    const dy = to.y - from.y;
    const len = Math.hypot(dx, dy) || 1;

    return { x: dx / len, y: dy / len };
}

/** The slot as path commands (rounded rectangle). */
export function slotCmds(grow = 0): PathCmd[] {
    const { cx, cy } = SLOT;
    const hw = SLOT.halfW + grow;
    const hh = SLOT.halfH + grow;
    const r = Math.min(SLOT.r + grow, hh);

    return roundedPolygon(
        [
            { x: cx - hw, y: cy - hh },
            { x: cx + hw, y: cy - hh },
            { x: cx + hw, y: cy + hh },
            { x: cx - hw, y: cy + hh },
        ],
        r,
    );
}

const f = (n: number) => Number(n.toFixed(2));

export function cmdsToSvg(cmds: PathCmd[]): string {
    return (
        cmds
            .map((cmd) =>
                cmd.c === 'Q'
                    ? `Q${f(cmd.cx)} ${f(cmd.cy)} ${f(cmd.x)} ${f(cmd.y)}`
                    : `${cmd.c}${f(cmd.x)} ${f(cmd.y)}`,
            )
            .join(' ') + ' Z'
    );
}

/** SVG path of the outer outline (inset `d`), optionally with the slot. */
export function facePath(withSlot = true, d = 0): string {
    const outline = cmdsToSvg(roundedPolygon(octagon(d)));

    return withSlot ? `${outline} ${cmdsToSvg(slotCmds())}` : outline;
}

/** The printed face: inside the metal bezel. */
export function printPath(withSlot = true): string {
    return facePath(withSlot, FRAME);
}

export function slotPath(): string {
    return cmdsToSvg(slotCmds());
}

/** NFC mark (three arcs + dot), centered on (0, 0), ~ 26 units wide. */
export const NFC_ARCS = [
    'M-4 -6 A 8 8 0 0 1 -4 6',
    'M1 -11 A 14 14 0 0 1 1 11',
    'M6 -16 A 20 20 0 0 1 6 16',
];

/**
 * Where a legacy destination artwork goes: cover the art region, never
 * below 85% of its height, anchored to the bottom and centered.
 */
export function artPlacement(
    imageW: number,
    imageH: number,
): { x: number; y: number; w: number; h: number } {
    const regionH = FACE_H - FRONT_ART.artTop;
    const scale = Math.max(
        FACE_W / Math.max(imageW, 1),
        (regionH * 0.85) / Math.max(imageH, 1),
    );
    const w = imageW * scale;
    const h = imageH * scale;

    return { x: (FACE_W - w) / 2, y: FACE_H - h, w, h };
}

/** Resolved header/back text for an artwork. */
export function tagText(options: {
    name: string;
    subtitle?: string | null;
    year?: string | number | null;
    nameLine?: string | null;
    disciplineLine?: string | null;
    backLine?: string | null;
    /** Language of the printed default lines (es by default). */
    locale?: string | null;
}): { name: string; discipline: string | null; back: string[] } {
    const year =
        options.year === null ||
        options.year === undefined ||
        options.year === ''
            ? null
            : String(options.year);
    const name = (
        options.nameLine?.trim() || displayName(options.name, year)
    ).toLocaleUpperCase('es-MX');
    const fallbackDiscipline = [options.subtitle?.split('·')[0]?.trim(), year]
        .filter(Boolean)
        .join(' ');
    const discipline =
        options.disciplineLine?.trim() || fallbackDiscipline || null;

    return {
        name,
        discipline: discipline ? discipline.toLocaleUpperCase('es-MX') : null,
        back: splitBackLine(backLineFor(options.backLine, options.locale)),
    };
}
