<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Boxes } from '@lucide/vue';
import LegacyPlateCard from '@/components/shared/LegacyPlateCard.vue';

type PlateEntitlement = {
    id: number;
    presale_status: string;
    event_name: string | null;
    edition_name: string | null;
    race_name: string | null;
    model_name: string | null;
    price_type: string | null;
    paid_at: string | null;
    plate: {
        id: number;
        serial_number: string | null;
        engraving_display_name: string | null;
        legacy_code: string | null;
        produced_at: string | null;
        delivered_at: string | null;
    } | null;
};

defineProps<{ plates: PlateEntitlement[] }>();
</script>

<template>
    <Head :title="$t('Mis Legacy Plates')" />

    <div class="fl-container py-8 md:py-12">
        <p class="fl-eyebrow">{{ $t('Mi legado') }}</p>
        <h1 class="mt-2 font-serif text-3xl tracking-tight md:text-4xl">
            {{ $t('Mis Legacy Plates') }}
        </h1>
        <p class="mt-2 max-w-2xl text-sm text-muted-foreground">
            {{
                $t(
                    'La pieza física que guarda tu historia deportiva — incluye tus preventas, aunque el evento todavía no haya pasado.',
                )
            }}
        </p>

        <div
            v-if="plates.length"
            class="mt-8 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
        >
            <LegacyPlateCard
                v-for="entitlement in plates"
                :key="entitlement.id"
                :presale-status="entitlement.presale_status"
                :event-name="entitlement.event_name"
                :edition-name="entitlement.edition_name"
                :race-name="entitlement.race_name"
                :model-name="entitlement.model_name"
                :engraving-display-name="
                    entitlement.plate?.engraving_display_name ?? null
                "
                :serial-number="entitlement.plate?.serial_number ?? null"
                :legacy-code="entitlement.plate?.legacy_code ?? null"
            />
        </div>

        <div
            v-else
            class="mt-16 flex flex-col items-center gap-3 py-16 text-center text-muted-foreground/80"
        >
            <Boxes class="size-10" />
            <p>{{ $t('Todavía no tienes una Legacy Plate.') }}</p>
            <Link href="/events" class="text-fl-gold-ink hover:underline">{{
                $t('Explorar eventos')
            }}</Link>
        </div>
    </div>
</template>
