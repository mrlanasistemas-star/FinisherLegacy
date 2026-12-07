<script setup lang="ts">
/**
 * TagVisualizer — illustrative SVG render of the Finisher Legacy Tag
 * (approved design 2026-12, docs/cambios/image*.png):
 *
 * - a vertical PVC card ≈ 1 : 2.1 with CHAMFERED corners, a polished metal
 *   bezel (rose gold / champagne / silver) and a horizontal slot with a
 *   flat black woven webbing strap threaded through it;
 * - FRONT: the design preset (tagPresets.ts) drawn from the shared layer
 *   list of tagFace.ts — carbon pattern, swooshes, the metallic FL
 *   monogram IMAGE, the phrase in bold condensed italic caps (or "TAP
 *   NFC"), a faint embossed FL, FINISHER LEGACY and the NFC mark.
 *   Collections that still carry destination art (and no preset) show
 *   that art under a monogram header;
 * - BACK: the same palette, monogram, "TU HISTORIA SIGUE VIVA" and NFC.
 *   The tag carries no QR.
 *
 * The 3D model (three/tagModel.ts) paints the very same layers into its
 * textures. Pointer tilt is mouse-only and disabled under reduced motion.
 */
import { computed, onMounted, ref, useId, watch } from 'vue';
import { useReducedMotion } from '@/composables/useReducedMotion';
import { useI18n } from '@/i18n';
import type { Layer, Paint } from './tagFace';
import { backFace, bezelPaint, frontFace, usesArt } from './tagFace';
import {
    FACE_H,
    FACE_W,
    MONOGRAM_RATIO,
    MONOGRAM_SRC,
    NFC_ARCS,
    SLOT,
    STRAP_W,
    cmdsToSvg,
    facePath,
    printPath,
    slotCmds,
    tagText,
    tapLine,
} from './tagLayout';
import { TAG_METALS, localizePhrase, presetOf } from './tagPresets';

const props = withDefaults(
    defineProps<{
        /** Collection name, e.g. "Signature". */
        name?: string;
        /** Discipline · destination (legacy art header). */
        subtitle?: string | null;
        year?: string | number | null;
        /** Collection accent (validated hex) — unused by the presets. */
        accent?: string | null;
        /** Legacy destination art (only drawn without a preset). */
        frontArt?: string | null;
        nameLine?: string | null;
        disciplineLine?: string | null;
        backLine?: string | null;
        /** Approved design preset (carmesi, rose, grafito-oro, carbono-forjado). */
        preset?: string | null;
        /** Front phrase; null/empty → the "TAP NFC" variant. */
        phrase?: string | null;
        face?: 'front' | 'back';
        tilt?: boolean;
        /** Accessible description; defaults to a sentence built from the props. */
        label?: string | null;
    }>(),
    {
        name: 'Tu colección',
        subtitle: null,
        year: null,
        accent: null,
        frontArt: null,
        nameLine: null,
        disciplineLine: null,
        backLine: null,
        preset: null,
        phrase: null,
        face: 'front',
        tilt: true,
        label: null,
    },
);

const uid = useId().replace(/[^a-zA-Z0-9_-]/g, '');
const id = (key: string | number) => `tv-${uid}-${key}`;
const url = (key: string | number) => `url(#${id(key)})`;

const { t, locale } = useI18n();
const reducedMotion = useReducedMotion();
const rx = ref(0);
const ry = ref(0);

function onMove(event: PointerEvent) {
    if (!props.tilt || reducedMotion.value || event.pointerType !== 'mouse') {
        return;
    }

    const rect = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const px = (event.clientX - rect.left) / rect.width - 0.5;
    const py = (event.clientY - rect.top) / rect.height - 0.5;
    ry.value = px * 14;
    rx.value = -py * 10;
}

function onLeave() {
    rx.value = 0;
    ry.value = 0;
}

const tiltStyle = computed(() => ({
    transform: `rotateX(${rx.value.toFixed(2)}deg) rotateY(${ry.value.toFixed(2)}deg)`,
}));
const edgeShift = computed(() => -ry.value * 0.3);

// ---- Legacy art: natural size → placement ---------------------------------------
const artSize = ref<{ w: number; h: number } | null>(null);
const artFailed = ref(false);
const legacyArt = computed(() => usesArt(props) && !artFailed.value);

function measureArt(src: string | null) {
    artFailed.value = false;
    artSize.value = null;

    if (!src || typeof window === 'undefined' || props.preset) {
        return;
    }

    const img = new Image();
    img.onload = () => {
        if (props.frontArt === src && img.naturalWidth) {
            artSize.value = { w: img.naturalWidth, h: img.naturalHeight };
        }
    };
    img.onerror = () => {
        if (props.frontArt === src) {
            artFailed.value = true;
        }
    };
    img.src = src;
}

onMounted(() => measureArt(props.frontArt));
watch(
    () => [props.frontArt, props.preset],
    () => measureArt(props.frontArt),
);

/** The tag is printed in the page's language (default phrase + lines). */
const input = computed(() => ({ ...props, locale: locale.value }));

const spec = computed(() => {
    if (props.face === 'back') {
        return backFace(input.value);
    }

    return frontFace(
        legacyArt.value ? input.value : { ...input.value, frontArt: null },
        artSize.value,
    );
});

const preset = computed(() => presetOf(props.preset));
const metal = computed(() => TAG_METALS[spec.value.metal]);
const bezelStops = computed(() => {
    const paint = bezelPaint(spec.value.metal);

    return typeof paint === 'string' ? [] : paint.stops;
});

// ---- Layers → SVG items (gradients registered as defs) ---------------------------
type Gradient = { id: string; paint: Exclude<Paint, string> };

const view = computed(() => {
    const gradients: Gradient[] = [];
    const paintRef = (paint: Paint | undefined, key: string): string => {
        if (paint === undefined) {
            return 'none';
        }

        if (typeof paint === 'string') {
            return paint;
        }

        const gid = id(key);
        gradients.push({ id: gid, paint });

        return `url(#${gid})`;
    };

    const items = spec.value.layers.map((layer: Layer, i: number) => {
        switch (layer.type) {
            case 'shape':
                return {
                    ...layer,
                    key: i,
                    fillRef: paintRef(layer.fill, `f${i}`),
                    strokeRef: paintRef(layer.stroke, `s${i}`),
                };
            case 'text':
                return {
                    ...layer,
                    key: i,
                    fillRef: paintRef(layer.fill, `t${i}`),
                };
            case 'nfc':
                return {
                    ...layer,
                    key: i,
                    fillRef: paintRef(layer.color, `n${i}`),
                };
            default:
                return { ...layer, key: i, fillRef: 'none' };
        }
    });

    return { gradients, items };
});

const monogramH = (width: number) => width * MONOGRAM_RATIO;
const tint = (hex: string) => {
    const v = Number.parseInt(hex.slice(1), 16);

    return [(v >> 16) & 255, (v >> 8) & 255, v & 255]
        .map((c) => (c / 255).toFixed(3))
        .join(' ');
};
const tintMatrix = (hex: string) => {
    const [r, g, b] = tint(hex).split(' ');

    return `${r} 0 0 0 0  0 ${g} 0 0 0  0 0 ${b} 0 0  0 0 0 1 0`;
};

const slotLiner = `${cmdsToSvg(slotCmds(1.6))} ${cmdsToSvg(slotCmds(0))}`;
const strapX = SLOT.cx - STRAP_W / 2;
const STRAP_TOP_Y = -104;

const ariaLabel = computed(() => {
    if (props.label !== null && props.label !== undefined) {
        return props.label;
    }

    const text = tagText(input.value);

    if (props.face === 'back') {
        return t(
            'Reverso ilustrativo del Finisher Legacy Tag: monograma FL, «{phrase}» y el símbolo NFC.',
            { phrase: text.back.join(' ') },
        );
    }

    if (legacyArt.value) {
        const name = `${text.name}${text.discipline ? ` · ${text.discipline}` : ''}`;

        return t(
            'Frente ilustrativo del Finisher Legacy Tag {name}, con el arte del destino y correa de nylon negra.',
            { name },
        );
    }

    const phrase = (localizePhrase(props.phrase, locale.value) ?? '').trim();

    return phrase
        ? t(
              'Frente ilustrativo del Finisher Legacy Tag {name}: PVC rígido con marco metálico, monograma FL y la frase «{phrase}».',
              { name: preset.value.name, phrase },
          )
        : t(
              'Frente ilustrativo del Finisher Legacy Tag {name}: PVC rígido con marco metálico, monograma FL y «{line}».',
              { name: preset.value.name, line: tapLine(locale.value) },
          );
});
</script>

<template>
    <div
        class="tag-visualizer relative select-none"
        data-illustrative="true"
        @pointermove="onMove"
        @pointerleave="onLeave"
    >
        <div
            class="tag-visualizer__tilt"
            :class="{ 'is-still': reducedMotion }"
            :style="tiltStyle"
        >
            <svg
                viewBox="-20 -116 240 548"
                class="block h-auto w-full overflow-visible"
                role="img"
                :aria-label="ariaLabel"
            >
                <defs>
                    <template v-for="g in view.gradients" :key="g.id">
                        <linearGradient
                            v-if="g.paint.kind === 'linear'"
                            :id="g.id"
                            gradientUnits="userSpaceOnUse"
                            :x1="g.paint.x1"
                            :y1="g.paint.y1"
                            :x2="g.paint.x2"
                            :y2="g.paint.y2"
                        >
                            <stop
                                v-for="(stop, si) in g.paint.stops"
                                :key="si"
                                :offset="stop[0]"
                                :stop-color="stop[1]"
                                :stop-opacity="stop[2] ?? 1"
                            />
                        </linearGradient>
                        <radialGradient
                            v-else
                            :id="g.id"
                            gradientUnits="userSpaceOnUse"
                            :cx="g.paint.cx"
                            :cy="g.paint.cy"
                            :r="g.paint.r"
                        >
                            <stop
                                v-for="(stop, si) in g.paint.stops"
                                :key="si"
                                :offset="stop[0]"
                                :stop-color="stop[1]"
                                :stop-opacity="stop[2] ?? 1"
                            />
                        </radialGradient>
                    </template>
                    <linearGradient
                        :id="id('bezel')"
                        gradientUnits="userSpaceOnUse"
                        :x1="0"
                        :y1="0"
                        :x2="FACE_W"
                        :y2="FACE_H * 0.62"
                    >
                        <stop
                            v-for="(stop, si) in bezelStops"
                            :key="si"
                            :offset="stop[0]"
                            :stop-color="stop[1]"
                        />
                    </linearGradient>
                    <linearGradient
                        :id="id('strap')"
                        x1="0"
                        y1="0"
                        x2="0"
                        y2="1"
                    >
                        <stop offset="0" stop-color="#2a2a2e" />
                        <stop offset="0.55" stop-color="#151517" />
                        <stop offset="0.9" stop-color="#0c0c0d" />
                        <stop offset="1" stop-color="#050505" />
                    </linearGradient>
                    <pattern
                        :id="id('web')"
                        patternUnits="userSpaceOnUse"
                        width="6"
                        height="2.6"
                    >
                        <rect
                            width="6"
                            height="2.6"
                            fill="#000"
                            fill-opacity="0.35"
                        />
                        <rect
                            width="2.8"
                            height="1.6"
                            fill="#fff"
                            fill-opacity="0.07"
                        />
                        <rect
                            x="3"
                            y="1.3"
                            width="2.8"
                            height="1.2"
                            fill="#fff"
                            fill-opacity="0.05"
                        />
                    </pattern>
                    <filter
                        :id="id('grain')"
                        x="0"
                        y="0"
                        width="100%"
                        height="100%"
                    >
                        <feTurbulence
                            type="fractalNoise"
                            baseFrequency="0.9"
                            numOctaves="2"
                            stitchTiles="stitch"
                        />
                        <feColorMatrix type="saturate" values="0" />
                    </filter>
                    <filter
                        :id="id('shadow')"
                        x="-30%"
                        y="-30%"
                        width="160%"
                        height="160%"
                    >
                        <feGaussianBlur stdDeviation="7" />
                    </filter>
                    <filter
                        :id="id('soft')"
                        x="-20%"
                        y="-20%"
                        width="140%"
                        height="140%"
                    >
                        <feGaussianBlur stdDeviation="1.6" />
                    </filter>
                    <filter
                        :id="id('ink')"
                        x="-10%"
                        y="-30%"
                        width="120%"
                        height="160%"
                    >
                        <feDropShadow
                            dx="0"
                            dy="0.8"
                            stdDeviation="1"
                            flood-color="#000"
                            flood-opacity="0.6"
                        />
                    </filter>
                    <template v-for="item in view.items" :key="`mf${item.key}`">
                        <template v-if="item.type === 'monogram'">
                            <filter
                                v-if="item.style === 'metal'"
                                :id="id(`m${item.key}`)"
                                x="-10%"
                                y="-20%"
                                width="120%"
                                height="150%"
                            >
                                <feColorMatrix
                                    type="matrix"
                                    :values="tintMatrix(item.tint)"
                                />
                                <feDropShadow
                                    dx="0.4"
                                    dy="1.6"
                                    stdDeviation="1.2"
                                    flood-color="#000"
                                    flood-opacity="0.7"
                                />
                            </filter>
                            <template v-else>
                                <filter
                                    v-for="tone in ['l', 'd', 'b']"
                                    :id="id(`m${item.key}${tone}`)"
                                    :key="tone"
                                >
                                    <feFlood
                                        :flood-color="
                                            tone === 'l'
                                                ? '#ffffff'
                                                : tone === 'd'
                                                  ? '#000000'
                                                  : item.tint
                                        "
                                    />
                                    <feComposite
                                        in2="SourceAlpha"
                                        operator="in"
                                    />
                                </filter>
                            </template>
                        </template>
                    </template>
                    <clipPath :id="id('clip')">
                        <path :d="printPath(true)" clip-rule="evenodd" />
                    </clipPath>
                </defs>

                <!-- Contact shadow -->
                <ellipse
                    cx="104"
                    cy="428"
                    rx="86"
                    ry="7"
                    fill="#000"
                    opacity="0.34"
                    :filter="url('shadow')"
                />

                <!-- Back strand of the strap, seen through the slot -->
                <rect
                    :x="strapX"
                    :y="SLOT.cy - SLOT.halfH"
                    :width="STRAP_W"
                    :height="SLOT.halfH * 2"
                    fill="#0a0a0b"
                />

                <!-- Thickness: the metal edge under the face -->
                <path
                    :d="facePath(true)"
                    fill-rule="evenodd"
                    :fill="metal.dark"
                    :transform="`translate(${edgeShift.toFixed(2)} 3)`"
                />

                <!-- Polished bezel -->
                <path
                    :d="facePath(true)"
                    fill-rule="evenodd"
                    :fill="url('bezel')"
                />

                <!-- The print -->
                <g :clip-path="url('clip')">
                    <template v-for="item in view.items" :key="item.key">
                        <path
                            v-if="item.type === 'shape'"
                            :d="item.d"
                            :fill="
                                item.fill !== undefined ? item.fillRef : 'none'
                            "
                            :stroke="
                                item.stroke !== undefined
                                    ? item.strokeRef
                                    : 'none'
                            "
                            :stroke-width="item.width ?? 1"
                            :opacity="item.opacity ?? 1"
                            stroke-linejoin="round"
                        />
                        <image
                            v-else-if="item.type === 'art'"
                            :href="item.src"
                            :x="item.x"
                            :y="item.y"
                            :width="item.w"
                            :height="item.h"
                            preserveAspectRatio="none"
                        />
                        <image
                            v-else-if="
                                item.type === 'monogram' &&
                                item.style === 'metal'
                            "
                            :href="MONOGRAM_SRC"
                            :x="item.cx - item.w / 2"
                            :y="item.cy - monogramH(item.w) / 2"
                            :width="item.w"
                            :height="monogramH(item.w)"
                            :filter="url(`m${item.key}`)"
                        />
                        <g
                            v-else-if="item.type === 'monogram'"
                            :opacity="item.opacity ?? 0.75"
                        >
                            <image
                                :href="MONOGRAM_SRC"
                                :x="item.cx - item.w / 2 - 0.7"
                                :y="item.cy - monogramH(item.w) / 2 - 0.7"
                                :width="item.w"
                                :height="monogramH(item.w)"
                                :filter="url(`m${item.key}l`)"
                                opacity="0.16"
                            />
                            <image
                                :href="MONOGRAM_SRC"
                                :x="item.cx - item.w / 2 + 0.8"
                                :y="item.cy - monogramH(item.w) / 2 + 0.9"
                                :width="item.w"
                                :height="monogramH(item.w)"
                                :filter="url(`m${item.key}d`)"
                                opacity="0.7"
                            />
                            <image
                                :href="MONOGRAM_SRC"
                                :x="item.cx - item.w / 2"
                                :y="item.cy - monogramH(item.w) / 2"
                                :width="item.w"
                                :height="monogramH(item.w)"
                                :filter="url(`m${item.key}b`)"
                            />
                        </g>
                        <g
                            v-else-if="item.type === 'text'"
                            :filter="item.shadow ? url('ink') : undefined"
                        >
                            <g
                                v-for="(textLine, li) in item.lines"
                                :key="li"
                                :transform="`translate(${item.x} ${item.y + li * item.size * item.lineHeight}) matrix(${item.condense} 0 ${-item.skew} 1 0 0)`"
                            >
                                <text
                                    :x="(item.size * item.spacing) / 2"
                                    y="0"
                                    text-anchor="middle"
                                    class="tag-visualizer__caps"
                                    :font-weight="item.weight"
                                    :font-size="item.size"
                                    :letter-spacing="item.size * item.spacing"
                                    :fill="item.fillRef"
                                >
                                    {{ textLine }}
                                </text>
                            </g>
                        </g>
                        <g
                            v-else-if="item.type === 'nfc'"
                            :transform="`translate(${item.x} ${item.y}) scale(${item.scale})`"
                            fill="none"
                            :stroke="item.fillRef"
                            stroke-width="2.4"
                            stroke-linecap="round"
                        >
                            <path v-for="d in NFC_ARCS" :key="d" :d="d" />
                            <circle
                                cx="-8"
                                cy="0"
                                r="2.2"
                                :fill="item.fillRef"
                                stroke="none"
                            />
                        </g>
                    </template>

                    <rect
                        x="0"
                        y="0"
                        :width="FACE_W"
                        :height="FACE_H"
                        :filter="url('grain')"
                        opacity="0.05"
                        style="mix-blend-mode: overlay"
                    />
                </g>

                <!-- Inner groove + bevel highlight -->
                <path
                    :d="printPath(false)"
                    fill="none"
                    stroke="#000"
                    stroke-opacity="0.55"
                    stroke-width="0.7"
                />
                <path
                    :d="facePath(false, 0.9)"
                    fill="none"
                    :stroke="metal.light"
                    stroke-opacity="0.55"
                    stroke-width="0.6"
                />

                <!-- Metal liner of the slot -->
                <path :d="slotLiner" fill-rule="evenodd" :fill="url('bezel')" />

                <!-- Flat webbing strap: shadow, band, weave, fold -->
                <rect
                    :x="strapX + 1.5"
                    y="-6"
                    :width="STRAP_W"
                    :height="SLOT.cy + 6"
                    fill="#000"
                    opacity="0.5"
                    :filter="url('soft')"
                />
                <path
                    :d="`M${strapX} ${SLOT.cy} V${STRAP_TOP_Y + 4} Q${strapX} ${STRAP_TOP_Y} ${strapX + 4} ${STRAP_TOP_Y} H${strapX + STRAP_W - 4} Q${strapX + STRAP_W} ${STRAP_TOP_Y} ${strapX + STRAP_W} ${STRAP_TOP_Y + 4} V${SLOT.cy} Z`"
                    :fill="url('strap')"
                />
                <path
                    :d="`M${strapX} ${SLOT.cy} V${STRAP_TOP_Y + 4} Q${strapX} ${STRAP_TOP_Y} ${strapX + 4} ${STRAP_TOP_Y} H${strapX + STRAP_W - 4} Q${strapX + STRAP_W} ${STRAP_TOP_Y} ${strapX + STRAP_W} ${STRAP_TOP_Y + 4} V${SLOT.cy} Z`"
                    :fill="url('web')"
                />
                <rect
                    :x="strapX"
                    :y="STRAP_TOP_Y + 2"
                    width="2.2"
                    :height="SLOT.cy - STRAP_TOP_Y - 2"
                    fill="#000"
                    opacity="0.45"
                />
                <rect
                    :x="strapX + STRAP_W - 2.2"
                    :y="STRAP_TOP_Y + 2"
                    width="2.2"
                    :height="SLOT.cy - STRAP_TOP_Y - 2"
                    fill="#000"
                    opacity="0.45"
                />
                <rect
                    :x="strapX + 3"
                    :y="STRAP_TOP_Y + 1"
                    :width="STRAP_W - 6"
                    height="1.2"
                    fill="#fff"
                    opacity="0.12"
                />
            </svg>
        </div>
    </div>
</template>

<style scoped>
.tag-visualizer {
    perspective: 1100px;
}

.tag-visualizer__tilt {
    transform-style: preserve-3d;
    transition: transform 420ms cubic-bezier(0.16, 1, 0.3, 1);
    will-change: transform;
}

.tag-visualizer__tilt.is-still {
    transform: none !important;
    transition: none;
}

.tag-visualizer__caps {
    font-family: Montserrat, var(--font-sans);
}

@media (prefers-reduced-motion: reduce) {
    .tag-visualizer__tilt {
        transition: none;
        transform: none !important;
    }
}
</style>
