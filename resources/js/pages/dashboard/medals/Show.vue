<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Award, Pencil, QrCode, Trash2 } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/i18n';
import { confirmDestructive } from '@/lib/swal';
import { destroy, edit } from '@/routes/dashboard/medals';
import { show as legacyCodeShow } from '@/routes/legacy-code';
import type { MedalDetail } from '@/types';

const { medal } = defineProps<{
    medal: MedalDetail;
}>();

const { t } = useI18n();

async function handleDelete() {
    const result = await confirmDestructive({
        title: t('¿Archivar esta medalla?'),
        text: t(
            'Se ocultará de tu colección. Esta acción no borra permanentemente tu historial ni afecta placas ya vinculadas.',
        ),
        confirmButtonText: t('Sí, archivar'),
    });

    if (result.isConfirmed) {
        router.delete(destroy(medal.id).url);
    }
}
</script>

<template>
    <Head :title="medal.title" />

    <div class="fl-container max-w-4xl py-8 md:py-12">
        <div class="mb-6 flex items-start justify-between gap-4">
            <div>
                <div class="flex items-center gap-2">
                    <h1
                        class="font-serif text-3xl tracking-tight text-foreground md:text-4xl"
                    >
                        {{ medal.title }}
                    </h1>
                    <Badge
                        v-if="medal.is_official"
                        variant="outline"
                        class="border-fl-gold/30 text-fl-gold-ink"
                    >
                        {{ $t('Resultado oficial') }}
                    </Badge>
                    <Badge
                        v-if="medal.visibility === 'private'"
                        variant="outline"
                        class="border-border text-muted-foreground"
                    >
                        {{ $t('Privada') }}
                    </Badge>
                </div>
                <p
                    v-if="medal.event_name || medal.race_name"
                    class="mt-1 text-sm text-muted-foreground"
                >
                    {{
                        [medal.event_name, medal.race_name]
                            .filter(Boolean)
                            .join(' · ')
                    }}
                </p>
            </div>

            <div class="flex shrink-0 gap-2">
                <Button
                    as-child
                    variant="outline"
                    size="icon"
                    class="border-border text-foreground hover:bg-foreground/5 hover:text-foreground"
                    :aria-label="$t('Editar medalla')"
                >
                    <Link :href="edit(medal.id)">
                        <Pencil class="size-4" />
                    </Link>
                </Button>
                <Button
                    variant="outline"
                    size="icon"
                    class="border-border text-red-700 hover:bg-red-500/10 hover:text-red-700"
                    :aria-label="$t('Archivar medalla')"
                    @click="handleDelete"
                >
                    <Trash2 class="size-4" />
                </Button>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div
                class="overflow-hidden rounded-2xl border border-border bg-card/40"
            >
                <div
                    class="flex items-center justify-between px-4 py-2 text-xs text-muted-foreground/80 uppercase"
                >
                    {{ $t('Frente') }}
                </div>
                <div class="aspect-square bg-background">
                    <img
                        v-if="medal.front_image_url"
                        :src="medal.front_image_url"
                        :alt="$t('{title} — frente', { title: medal.title })"
                        class="size-full object-cover"
                    />
                    <div
                        v-else
                        class="flex size-full items-center justify-center"
                    >
                        <Award class="size-10 text-muted-foreground/80" />
                    </div>
                </div>
            </div>

            <div
                v-if="medal.back_image_url"
                class="overflow-hidden rounded-2xl border border-border bg-card/40"
            >
                <div
                    class="px-4 py-2 text-xs text-muted-foreground/80 uppercase"
                >
                    {{ $t('Reverso') }}
                </div>
                <div class="aspect-square bg-background">
                    <img
                        :src="medal.back_image_url"
                        :alt="$t('{title} — reverso', { title: medal.title })"
                        class="size-full object-cover"
                    />
                </div>
            </div>
        </div>

        <div class="mt-6 grid grid-cols-1 gap-6 sm:grid-cols-3">
            <div
                v-if="medal.event_date"
                class="rounded-xl border border-border bg-card/40 p-4"
            >
                <p class="text-xs text-muted-foreground/80 uppercase">
                    {{ $t('Fecha') }}
                </p>
                <p class="mt-1 font-medium text-foreground">
                    {{ medal.event_date }}
                </p>
            </div>
            <div
                v-if="medal.official_time"
                class="rounded-xl border border-border bg-card/40 p-4"
            >
                <p class="text-xs text-muted-foreground/80 uppercase">
                    {{ $t('Tiempo') }}
                </p>
                <p class="mt-1 font-mono font-medium text-fl-gold-ink">
                    {{ medal.official_time }}
                </p>
            </div>
            <div
                v-if="medal.pace"
                class="rounded-xl border border-border bg-card/40 p-4"
            >
                <p class="text-xs text-muted-foreground/80 uppercase">
                    {{ $t('Ritmo') }}
                </p>
                <p class="mt-1 font-medium text-foreground">{{ medal.pace }}</p>
            </div>
        </div>

        <div v-if="medal.gallery_images.length" class="mt-6">
            <h2
                class="mb-3 text-sm font-semibold tracking-wide text-muted-foreground uppercase"
            >
                {{ $t('Galería') }}
            </h2>
            <div class="grid grid-cols-3 gap-3 sm:grid-cols-5">
                <div
                    v-for="image in medal.gallery_images"
                    :key="image.id"
                    class="aspect-square overflow-hidden rounded-xl border border-border bg-background"
                >
                    <img
                        v-if="image.url"
                        :src="image.url"
                        :alt="$t('Foto de la galería')"
                        class="size-full object-cover"
                    />
                </div>
            </div>
        </div>

        <div v-if="medal.story" class="mt-6">
            <h2
                class="text-sm font-semibold tracking-wide text-muted-foreground uppercase"
            >
                {{ $t('Mi historia') }}
            </h2>
            <p
                class="mt-2 leading-relaxed whitespace-pre-line text-muted-foreground"
            >
                {{ medal.story }}
            </p>
        </div>

        <div
            v-if="medal.legacy_code"
            class="mt-6 flex items-center justify-between rounded-xl border border-fl-gold/20 bg-fl-gold/5 p-4"
        >
            <div class="flex items-center gap-3">
                <QrCode class="size-5 text-fl-gold-ink" />
                <div>
                    <p class="text-sm font-medium text-foreground">
                        {{ $t('Legacy Code vinculado') }}
                    </p>
                    <p class="font-mono text-xs text-muted-foreground">
                        {{ medal.legacy_code.code }}
                    </p>
                </div>
            </div>
            <Button
                as-child
                variant="outline"
                size="sm"
                class="border-fl-gold/30 text-fl-gold-ink hover:bg-fl-gold/10"
            >
                <Link :href="legacyCodeShow(medal.legacy_code.code)">{{
                    $t('Ver')
                }}</Link>
            </Button>
        </div>
    </div>
</template>
