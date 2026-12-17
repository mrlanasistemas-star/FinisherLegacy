<script setup lang="ts">
/**
 * Branded loader: the octagonal Finisher Legacy Tag drawing its gold rim
 * with the NFC wave pulsing, over an indeterminate "runner on the track"
 * bar. Same visual language as the maintenance screen
 * (resources/views/errors/503.blade.php), scaled down for in-app use.
 * Static under prefers-reduced-motion.
 */
withDefaults(
    defineProps<{
        /** Caption under the bar (already translated). */
        label?: string;
        size?: 'sm' | 'md';
    }>(),
    { size: 'md' },
);
</script>

<template>
    <div
        class="fl-loader flex flex-col items-center text-center"
        :class="size === 'sm' ? 'fl-loader--sm' : ''"
        role="status"
        aria-live="polite"
    >
        <div class="fl-loader__tag" aria-hidden="true">
            <svg viewBox="0 0 132 214" class="fl-loader__svg">
                <defs>
                    <linearGradient
                        id="fl-loader-rim"
                        x1="0"
                        y1="0"
                        x2="1"
                        y2="1"
                    >
                        <stop offset="0" stop-color="#b98f4c" />
                        <stop offset=".45" stop-color="#f3e2c3" />
                        <stop offset=".55" stop-color="#d9b27a" />
                        <stop offset="1" stop-color="#9c7438" />
                    </linearGradient>
                    <clipPath id="fl-loader-face">
                        <path
                            d="M22 2 H110 L130 22 V192 L110 212 H22 L2 192 V22 Z"
                        />
                    </clipPath>
                </defs>
                <path
                    class="fl-loader__body"
                    d="M22 2 H110 L130 22 V192 L110 212 H22 L2 192 V22 Z"
                />
                <g clip-path="url(#fl-loader-face)">
                    <path
                        d="M2 150 L130 112 L130 122 L2 160 Z"
                        fill="#C9AE8B"
                        opacity=".75"
                    />
                </g>
                <rect
                    x="46"
                    y="12"
                    width="40"
                    height="11"
                    rx="5.5"
                    fill="var(--fl-paper)"
                />
                <path
                    class="fl-loader__rim"
                    d="M22 2 H110 L130 22 V192 L110 212 H22 L2 192 V22 Z"
                />
            </svg>
            <img
                class="fl-loader__mono"
                src="/images/brand/logo/fl-monograma.png"
                alt=""
                width="80"
                height="36"
                decoding="async"
            />
            <svg class="fl-loader__nfc" viewBox="0 0 26 26">
                <path d="M8 9 a6 6 0 0 1 0 8" />
                <path d="M12 6 a10 10 0 0 1 0 14" />
                <path d="M16 3 a14 14 0 0 1 0 20" />
            </svg>
            <div class="fl-loader__shadow" />
        </div>
        <div class="fl-loader__track" aria-hidden="true" />
        <p
            class="mt-4 text-xs font-medium tracking-[0.2em] text-muted-foreground uppercase"
        >
            {{ label ?? $t('Cargando…') }}
        </p>
    </div>
</template>

<style scoped>
.fl-loader__tag {
    position: relative;
    width: 66px;
    height: 107px;
    margin-bottom: 26px;
    animation: fl-loader-float 3.2s ease-in-out infinite;
}
.fl-loader--sm .fl-loader__tag {
    width: 44px;
    height: 72px;
    margin-bottom: 18px;
}
.fl-loader__svg {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    overflow: visible;
}
.fl-loader__body {
    fill: #121211;
}
.fl-loader__rim {
    fill: none;
    stroke: url(#fl-loader-rim);
    stroke-width: 4;
    stroke-dasharray: 640;
    stroke-dashoffset: 640;
    animation: fl-loader-draw 1.8s cubic-bezier(0.65, 0, 0.35, 1) infinite;
}
.fl-loader__mono {
    position: absolute;
    left: 50%;
    top: 27%;
    width: 60%;
    transform: translateX(-50%);
}
.fl-loader__nfc {
    position: absolute;
    left: 50%;
    bottom: 9%;
    width: 22%;
    transform: translateX(-50%);
}
.fl-loader__nfc path {
    fill: none;
    stroke: var(--fl-gold);
    stroke-width: 2.2;
    stroke-linecap: round;
    opacity: 0.15;
    animation: fl-loader-wave 1.6s ease-in-out infinite;
}
.fl-loader__nfc path:nth-child(2) {
    animation-delay: 0.2s;
}
.fl-loader__nfc path:nth-child(3) {
    animation-delay: 0.4s;
}
.fl-loader__shadow {
    position: absolute;
    left: 50%;
    bottom: -16px;
    width: 70%;
    height: 8px;
    transform: translateX(-50%);
    background: radial-gradient(closest-side, rgb(23 23 20 / 0.2), transparent);
    animation: fl-loader-shadow 3.2s ease-in-out infinite;
}
.fl-loader__track {
    position: relative;
    width: 148px;
    height: 2px;
    overflow: hidden;
    border-radius: 2px;
    background: var(--fl-line);
}
.fl-loader--sm .fl-loader__track {
    width: 108px;
}
.fl-loader__track::after {
    content: '';
    position: absolute;
    inset: 0 auto 0 0;
    width: 36%;
    border-radius: 2px;
    background: linear-gradient(
        90deg,
        transparent,
        var(--fl-gold),
        var(--fl-gold-soft)
    );
    animation: fl-loader-run 1.4s cubic-bezier(0.45, 0, 0.2, 1) infinite;
}
@keyframes fl-loader-draw {
    0% {
        stroke-dashoffset: 640;
    }
    60%,
    100% {
        stroke-dashoffset: 0;
    }
}
@keyframes fl-loader-float {
    0%,
    100% {
        transform: translateY(0) rotate(-2deg);
    }
    50% {
        transform: translateY(-6px) rotate(2deg);
    }
}
@keyframes fl-loader-shadow {
    0%,
    100% {
        transform: translateX(-50%) scale(1);
        opacity: 1;
    }
    50% {
        transform: translateX(-50%) scale(0.82);
        opacity: 0.6;
    }
}
@keyframes fl-loader-wave {
    0%,
    100% {
        opacity: 0.15;
    }
    40% {
        opacity: 1;
    }
}
@keyframes fl-loader-run {
    from {
        transform: translateX(-110%);
    }
    to {
        transform: translateX(310%);
    }
}
@media (prefers-reduced-motion: reduce) {
    .fl-loader__tag,
    .fl-loader__shadow,
    .fl-loader__nfc path,
    .fl-loader__track::after {
        animation: none;
    }
    .fl-loader__rim {
        animation: none;
        stroke-dashoffset: 0;
    }
    .fl-loader__nfc path {
        opacity: 1;
    }
}
</style>
