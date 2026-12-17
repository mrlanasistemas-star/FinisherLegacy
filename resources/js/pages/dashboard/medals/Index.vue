<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Award, PenLine, QrCode } from '@lucide/vue';
import { ref } from 'vue';
import StaggerGroup from '@/components/motion/StaggerGroup.vue';
import MascotEmptyState from '@/components/public/MascotEmptyState.vue';
import QrScannerDialog from '@/components/qr/QrScannerDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/i18n';
import { create, show } from '@/routes/dashboard/medals';
import type { MedalCard } from '@/types';

defineProps<{
    medals: MedalCard[];
}>();

const { regional } = useI18n();

const scannerOpen = ref(false);

function formatDate(value: string | null): string | null {
    if (!value) {
        return null;
    }

    return new Date(`${value}T00:00:00`).toLocaleDateString(regional.value, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}
</script>

<template>
    <Head :title="$t('Mis medallas')" />

    <QrScannerDialog v-model:open="scannerOpen" />

    <div class="fl-container py-8 md:py-12">
        <div class="mb-8 flex items-end justify-between">
            <div>
                <p class="fl-eyebrow">{{ $t('Mi legado') }}</p>
                <h1 class="mt-2 font-serif text-3xl tracking-tight md:text-4xl">
                    {{ $t('Mis medallas') }}
                </h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ $t('Tu vitrina digital de logros.') }}
                </p>
            </div>
        </div>

        <!-- Guided "how to add" panel — the QR path skips typing event/time/pace -->
        <div
            class="mb-8 grid grid-cols-1 gap-3 rounded-2xl border border-fl-gold/15 bg-gradient-to-br from-card/60 to-background p-5 sm:grid-cols-2 sm:p-6"
        >
            <button
                type="button"
                class="fl-hover-lift fl-hover-glow group flex items-center gap-4 rounded-xl border border-fl-gold/30 bg-background/60 p-4 text-left transition-colors"
                @click="scannerOpen = true"
            >
                <div
                    class="flex size-12 shrink-0 items-center justify-center rounded-full bg-fl-gold/10 text-fl-gold-ink transition-transform duration-300 group-hover:scale-110"
                >
                    <QrCode class="size-6" />
                </div>
                <div>
                    <p class="font-semibold text-foreground">
                        {{ $t('Escanear un código Legacy') }}
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{
                            $t(
                                'El evento, tiempo y ritmo se cargan solos. Con tu Legacy Plate basta acercar el teléfono (NFC).',
                            )
                        }}
                    </p>
                </div>
            </button>

            <Link
                :href="create()"
                class="fl-hover-lift group flex items-center gap-4 rounded-xl border border-border bg-background/40 p-4 transition-colors hover:border-foreground/15"
            >
                <div
                    class="flex size-12 shrink-0 items-center justify-center rounded-full bg-foreground/[0.03] text-muted-foreground transition-transform duration-300 group-hover:scale-110"
                >
                    <PenLine class="size-6" />
                </div>
                <div>
                    <p class="font-semibold text-foreground">
                        {{ $t('Agregar manualmente') }}
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{
                            $t('Busca tu evento o captura los datos tú mismo.')
                        }}
                    </p>
                </div>
            </Link>
        </div>

        <MascotEmptyState
            v-if="medals.length === 0"
            :title="$t('Tu colección comienza con una meta.')"
            :description="
                $t(
                    'Acerca tu teléfono a tu Legacy Plate, escanea un código Legacy o registra tu primera medalla a mano.',
                )
            "
        >
            <Button
                as-child
                class="bg-fl-gold text-fl-black hover:bg-fl-gold-soft"
            >
                <Link :href="create()">{{
                    $t('Agregar mi primera medalla')
                }}</Link>
            </Button>
        </MascotEmptyState>

        <StaggerGroup
            v-else
            as="div"
            class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6"
        >
            <Link
                v-for="medal in medals"
                :key="medal.id"
                :href="show(medal.id)"
                class="fl-hover-lift fl-hover-zoom group overflow-hidden rounded-xl border border-border bg-card/40 transition-colors duration-300 hover:border-fl-gold/30"
            >
                <div
                    class="relative aspect-square bg-gradient-to-br from-muted to-background"
                >
                    <img
                        v-if="medal.thumbnail_url"
                        :src="medal.thumbnail_url"
                        :alt="medal.title"
                        loading="lazy"
                        class="size-full object-cover"
                    />
                    <div
                        v-else
                        class="flex size-full items-center justify-center"
                    >
                        <Award class="size-8 text-muted-foreground/80" />
                    </div>
                    <Badge
                        v-if="medal.visibility === 'private'"
                        variant="outline"
                        class="absolute top-2 right-2 border-border bg-background/70 text-[10px] text-muted-foreground"
                    >
                        {{ $t('Privada') }}
                    </Badge>
                    <div
                        class="absolute inset-x-0 bottom-0 bg-gradient-to-t from-background/95 via-background/40 to-transparent px-3 pt-6 pb-2 opacity-0 transition-opacity duration-300 group-hover:opacity-100"
                    >
                        <p
                            v-if="formatDate(medal.event_date)"
                            class="text-sm font-semibold text-fl-gold-ink"
                        >
                            {{ formatDate(medal.event_date) }}
                        </p>
                    </div>
                </div>
                <div class="p-3">
                    <p class="truncate text-sm font-medium text-foreground">
                        {{ medal.title }}
                    </p>
                    <p class="text-xs text-muted-foreground/80">
                        {{
                            [medal.distance_label, medal.event_date]
                                .filter(Boolean)
                                .join(' · ')
                        }}
                    </p>
                </div>
            </Link>
        </StaggerGroup>
    </div>
</template>
