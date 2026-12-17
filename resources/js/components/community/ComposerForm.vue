<script setup lang="ts">
/**
 * The focused composer form — lives inside the Dialog (desktop) / bottom
 * Sheet (mobile) opened from Composer.vue's collapsed pill. Posts through
 * the same CreateMoment action the mobile app uses (validation, photo
 * processing, ownership checks). Photos only: the moment upload pipeline
 * does not accept video yet, so the UI doesn't pretend it does.
 */
import { useForm, usePage } from '@inertiajs/vue3';
import {
    CalendarDays,
    Camera,
    ChevronLeft,
    ChevronRight,
    Globe2,
    ImagePlus,
    Lock,
    Medal,
    PenLine,
    ShoppingBag,
    Sparkles,
    Timer,
    Users,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';
import AthleteAvatar from '@/components/community/AthleteAvatar.vue';
import FancySelect from '@/components/forms/FancySelect.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useI18n } from '@/i18n';
import { store } from '@/routes/community/posts';
import type { PostKind, VisibilityOption } from '@/types';
import type { ComposerData } from './Composer.vue';

const props = defineProps<{
    composer: ComposerData;
    visibilityOptions: VisibilityOption[];
    limits: { caption_max: number; max_photos: number; photo_max_kb?: number };
    initialKind?: PostKind;
}>();

const emit = defineEmits<{ published: []; close: [] }>();

const page = usePage();
const user = computed(() => page.props.auth.user!);
const profile = computed(() => page.props.auth.profile);
const { t, tc } = useI18n();

const kinds = computed<
    {
        value: PostKind;
        label: string;
        icon: typeof PenLine;
        hint: string;
    }[]
>(() => [
    {
        value: 'moment',
        label: t('Momento'),
        icon: Sparkles,
        hint: t('Un entrenamiento, una marca o un recuerdo.'),
    },
    {
        value: 'race_result',
        label: t('Resultado'),
        icon: Timer,
        hint: t('Comparte tu tiempo oficial de una carrera.'),
    },
    {
        value: 'photo',
        label: t('Foto'),
        icon: Camera,
        hint: t('Las fotos de tu día.'),
    },
    {
        value: 'gear',
        label: t('Mi equipo'),
        icon: ShoppingBag,
        hint: t('El equipo que te acompaña.'),
    },
    {
        value: 'legacy_plate',
        label: 'Legacy Plate',
        icon: Medal,
        hint: t('Tu medalla y su historia.'),
    },
    {
        value: 'text',
        label: t('Texto'),
        icon: PenLine,
        hint: t('Una idea, un ánimo, una meta.'),
    },
]);

const kind = ref<PostKind>(props.initialKind ?? 'text');
const captionInput = ref<HTMLTextAreaElement | null>(null);

const form = useForm<{
    caption: string;
    visibility: string | number | null;
    event_participant_id: string | number | null;
    event_edition_id: string | number | null;
    medal_uuid: string | number | null;
    gear_uuid: string | number | null;
    metrics: {
        title: string;
        distance_km: string;
        duration_minutes: string;
        is_personal_record: boolean;
    };
    photos: File[];
}>({
    caption: '',
    visibility: 'public',
    event_participant_id: null,
    event_edition_id: null,
    medal_uuid: null,
    gear_uuid: null,
    metrics: {
        title: '',
        distance_km: '',
        duration_minutes: '',
        is_personal_record: false,
    },
    photos: [],
});

const previews = ref<string[]>([]);
const fileInput = ref<HTMLInputElement | null>(null);
const sizeError = ref<string | null>(null);

onMounted(() => {
    nextTick(() => captionInput.value?.focus());
});

const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

function addFiles(files: File[]) {
    const maxBytes = (props.limits.photo_max_kb ?? 8192) * 1024;
    const images = files.filter((file) => ACCEPTED_TYPES.includes(file.type));
    const tooBig = images.filter((file) => file.size > maxBytes);
    const room = props.limits.max_photos - form.photos.length;
    const fitting = images.filter((file) => file.size <= maxBytes);
    const accepted = fitting.slice(0, Math.max(room, 0));

    if (images.length < files.length) {
        sizeError.value = t('Solo puedes subir fotos JPG, PNG o WebP.');
    } else if (tooBig.length) {
        sizeError.value = t(
            'Alguna foto pesa más de {size} MB; elige una más ligera.',
            { size: Math.round(maxBytes / 1024 / 1024) },
        );
    } else if (fitting.length > accepted.length) {
        sizeError.value = tc(
            'Puedes subir hasta {count} foto por publicación.|Puedes subir hasta {count} fotos por publicación.',
            props.limits.max_photos,
        );
    } else {
        sizeError.value = null;
    }

    if (!accepted.length) {
        return;
    }

    form.photos = [...form.photos, ...accepted];
    previews.value = [
        ...previews.value,
        ...accepted.map((file) => URL.createObjectURL(file)),
    ];

    if (kind.value === 'text') {
        kind.value = 'photo';
    }
}

function pickPhotos(event: Event) {
    const input = event.target as HTMLInputElement;
    addFiles(Array.from(input.files ?? []));
    input.value = '';
}

function removePhoto(index: number) {
    URL.revokeObjectURL(previews.value[index]);
    form.photos = form.photos.filter((_, i) => i !== index);
    previews.value = previews.value.filter((_, i) => i !== index);
    sizeError.value = null;
}

/** Reorder: the first photo is the cover of the post. */
function movePhoto(from: number, to: number) {
    if (to < 0 || to >= form.photos.length || from === to) {
        return;
    }

    const photos = [...form.photos];
    const urls = [...previews.value];
    const [photo] = photos.splice(from, 1);
    const [url] = urls.splice(from, 1);
    photos.splice(to, 0, photo);
    urls.splice(to, 0, url);
    form.photos = photos;
    previews.value = urls;
}

// Drag & drop: files from the desktop, or thumbnails to reorder.
const dragOver = ref(false);
const dragIndex = ref<number | null>(null);

function onDragOver(event: DragEvent) {
    if (event.dataTransfer?.types.includes('Files')) {
        dragOver.value = true;
    }
}

function onDrop(event: DragEvent) {
    dragOver.value = false;
    const files = Array.from(event.dataTransfer?.files ?? []);

    if (files.length) {
        addFiles(files);
    }
}

function onThumbDrop(index: number) {
    if (dragIndex.value !== null) {
        movePhoto(dragIndex.value, index);
    }

    dragIndex.value = null;
}

onBeforeUnmount(() =>
    previews.value.forEach((url) => URL.revokeObjectURL(url)),
);

function selectKind(next: PostKind) {
    kind.value = next;
}

// A race result belongs to its event: keep the related event in sync.
watch(
    () => form.event_participant_id,
    (id) => {
        const participation = props.composer.participations.find(
            (p) => p.id === Number(id),
        );

        if (participation) {
            form.event_edition_id = participation.event_edition_id;
        }
    },
);

const hasMetrics = computed(
    () =>
        kind.value === 'moment' &&
        !!(
            form.metrics.title ||
            form.metrics.distance_km ||
            form.metrics.duration_minutes ||
            form.metrics.is_personal_record
        ),
);

/** The stored MomentType for the chosen kind (see App\Enums\MomentType::kind()). */
const resolvedType = computed(() => {
    switch (kind.value) {
        case 'race_result':
            return 'race_completed';
        case 'photo':
            return 'photo';
        case 'gear':
            return 'gear';
        case 'legacy_plate':
            return 'legacy_plate';
        case 'moment':
            if (form.medal_uuid) {
                return 'medal_claimed';
            }

            if (hasMetrics.value) {
                return form.metrics.is_personal_record
                    ? 'personal_record'
                    : 'training';
            }

            return 'memory';
        default:
            return 'text';
    }
});

const missing = computed<string | null>(() => {
    if (kind.value === 'race_result' && !form.event_participant_id) {
        return t('Elige la carrera de tu resultado.');
    }

    if (kind.value === 'photo' && !form.photos.length) {
        return t('Agrega al menos una foto.');
    }

    if (kind.value === 'gear' && !form.gear_uuid) {
        return t('Elige un producto de Mi equipo.');
    }

    if (kind.value === 'legacy_plate' && !form.medal_uuid && !form.gear_uuid) {
        return t('Elige la medalla de tu Legacy Plate.');
    }

    if (
        (kind.value === 'text' || kind.value === 'moment') &&
        !form.caption.trim() &&
        !form.photos.length &&
        !form.medal_uuid &&
        !hasMetrics.value
    ) {
        return t('Escribe algo para publicar.');
    }

    return null;
});

function submit() {
    if (missing.value) {
        return;
    }

    const usesMedal = kind.value === 'moment' || kind.value === 'legacy_plate';
    const usesGear = kind.value === 'gear' || kind.value === 'legacy_plate';

    form.transform((data) => ({
        type: resolvedType.value,
        caption: data.caption,
        visibility: data.visibility,
        event_participant_id:
            kind.value === 'race_result' ? data.event_participant_id : null,
        event_edition_id: data.event_edition_id,
        medal_uuid: usesMedal ? data.medal_uuid : null,
        gear_uuid: usesGear ? data.gear_uuid : null,
        metrics: hasMetrics.value
            ? {
                  title: data.metrics.title || null,
                  distance_km: data.metrics.distance_km || null,
                  duration_seconds: data.metrics.duration_minutes
                      ? Math.round(Number(data.metrics.duration_minutes) * 60)
                      : null,
                  is_personal_record: data.metrics.is_personal_record ? 1 : 0,
              }
            : null,
        photos: data.photos,
    })).post(store().url, {
        preserveScroll: true,
        preserveState: true,
        forceFormData: true,
        // Show the new post on top: refresh the feed from its first page.
        only: ['posts', 'me'],
        reset: ['posts'],
        onError: () =>
            toast.error(t('No pudimos publicar. Revisa los campos marcados.')),
        onSuccess: () => {
            previews.value.forEach((url) => URL.revokeObjectURL(url));
            previews.value = [];
            form.reset();
            kind.value = 'text';
            emit('published');
            emit('close');
        },
    });
}

const visibilityIcon = { public: Globe2, followers: Users, private: Lock };

const visibilitySelectOptions = computed(() =>
    props.visibilityOptions.map((option) => ({
        value: option.value,
        label: option.label,
        description: option.description,
        icon: visibilityIcon[option.value],
    })),
);

const participationOptions = computed(() =>
    props.composer.participations.map((p) => ({
        value: p.id,
        label: p.label,
        description: p.date ?? undefined,
    })),
);
const editionOptions = computed(() =>
    props.composer.editions.map((e) => ({
        value: e.id,
        label: e.label,
        description: e.date ?? undefined,
    })),
);
const medalOptions = computed(() =>
    props.composer.medals.map((m) => ({ value: m.uuid, label: m.title })),
);
const gearOptions = computed(() =>
    props.composer.gear.map((g) => ({ value: g.uuid, label: g.label })),
);

const activeKind = computed(() =>
    kinds.value.find((k) => k.value === kind.value)!,
);
</script>

<template>
    <form
        class="relative flex min-h-0 flex-1 flex-col"
        @submit.prevent="submit"
        @dragover.prevent="onDragOver"
        @dragleave.self="dragOver = false"
        @drop.prevent="onDrop"
    >
        <div
            v-if="dragOver"
            class="pointer-events-none absolute inset-2 z-20 flex flex-col items-center justify-center rounded-card border-2 border-dashed border-fl-gold bg-fl-cream/90 text-sm font-semibold text-fl-gold-ink"
        >
            <ImagePlus class="mb-2 size-8" />
            {{ $t('Suelta tus fotos aquí') }}
        </div>
        <div class="min-h-0 flex-1 overflow-y-auto px-4 pt-4 pb-4 sm:px-6">
            <!-- Photos: dropzone, or cover + reorderable thumbnails -->
            <button
                v-if="!previews.length"
                type="button"
                class="group mb-4 flex w-full flex-col items-center justify-center rounded-card border-2 border-dashed border-border bg-fl-paper text-center transition-colors hover:border-fl-gold/60 hover:bg-fl-cream/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                :class="kind === 'photo' ? 'py-12' : 'py-5'"
                @click="fileInput?.click()"
            >
                <span
                    class="flex items-center justify-center rounded-full bg-card shadow-fl-micro transition-transform group-hover:scale-105"
                    :class="kind === 'photo' ? 'size-14' : 'size-10'"
                >
                    <ImagePlus
                        class="text-fl-gold-ink"
                        :class="kind === 'photo' ? 'size-6' : 'size-5'"
                    />
                </span>
                <span class="mt-3 text-sm font-semibold text-foreground">{{
                    $t('Arrastra tus fotos aquí')
                }}</span>
                <span class="mt-0.5 text-xs text-muted-foreground">{{
                    $t(
                        'o toca para elegirlas · hasta {count} · JPG, PNG o WebP||segunda línea, continúa «Arrastra tus fotos aquí»; el número es el máximo de fotos',
                        { count: limits.max_photos },
                    )
                }}</span>
            </button>
            <div v-else class="mb-4">
                <div
                    class="relative aspect-[4/5] max-h-[46vh] w-full overflow-hidden rounded-card bg-fl-cream sm:aspect-square"
                >
                    <img
                        :src="previews[0]"
                        :alt="$t('Portada de la publicación')"
                        class="size-full object-cover"
                    />
                    <span
                        class="absolute top-2 left-2 rounded-full bg-black/55 px-2.5 py-1 text-[11px] font-semibold text-white"
                        >{{ $t('Portada') }}</span
                    >
                </div>
                <ul
                    class="mt-2 flex gap-2 overflow-x-auto p-1"
                    :aria-label="
                        $t('Fotos seleccionadas (arrastra para reordenar)')
                    "
                >
                    <li
                        v-for="(src, index) in previews"
                        :key="src"
                        class="group/thumb relative size-20 shrink-0 cursor-grab overflow-hidden rounded-control bg-muted ring-offset-2 active:cursor-grabbing"
                        :class="[
                            index === 0 ? 'ring-2 ring-foreground' : '',
                            dragIndex === index ? 'opacity-40' : '',
                        ]"
                        draggable="true"
                        @dragstart="dragIndex = index"
                        @dragend="dragIndex = null"
                        @dragover.prevent
                        @drop.prevent.stop="onThumbDrop(index)"
                    >
                        <img
                            :src="src"
                            :alt="$t('Foto {number}', { number: index + 1 })"
                            class="size-full object-cover"
                            draggable="false"
                        />
                        <button
                            type="button"
                            class="absolute top-1 right-1 flex size-6 items-center justify-center rounded-full bg-black/60 text-white hover:bg-black/80"
                            :aria-label="
                                $t('Quitar foto {number}', {
                                    number: index + 1,
                                })
                            "
                            @click="removePhoto(index)"
                        >
                            <X class="size-3.5" />
                        </button>
                        <span
                            class="absolute inset-x-1 bottom-1 flex justify-between sm:opacity-0 sm:group-focus-within/thumb:opacity-100 sm:group-hover/thumb:opacity-100"
                        >
                            <button
                                type="button"
                                class="flex size-6 items-center justify-center rounded-full bg-white/90 text-foreground disabled:invisible"
                                :disabled="index === 0"
                                :aria-label="
                                    $t('Mover foto {number} a la izquierda', {
                                        number: index + 1,
                                    })
                                "
                                @click="movePhoto(index, index - 1)"
                            >
                                <ChevronLeft class="size-3.5" />
                            </button>
                            <button
                                type="button"
                                class="flex size-6 items-center justify-center rounded-full bg-white/90 text-foreground disabled:invisible"
                                :disabled="index === previews.length - 1"
                                :aria-label="
                                    $t('Mover foto {number} a la derecha', {
                                        number: index + 1,
                                    })
                                "
                                @click="movePhoto(index, index + 1)"
                            >
                                <ChevronRight class="size-3.5" />
                            </button>
                        </span>
                    </li>
                    <li
                        v-if="previews.length < limits.max_photos"
                        class="shrink-0"
                    >
                        <button
                            type="button"
                            class="flex size-20 flex-col items-center justify-center gap-1 rounded-control border-2 border-dashed border-border text-[11px] text-muted-foreground hover:border-fl-gold/60 hover:text-foreground"
                            @click="fileInput?.click()"
                        >
                            <ImagePlus class="size-4" />
                            {{ $t('Agregar') }}
                        </button>
                    </li>
                </ul>
            </div>
            <InputError
                class="-mt-2 mb-3"
                :message="
                    sizeError ||
                    form.errors.photos ||
                    (form.errors as Record<string, string>)['photos.0']
                "
            />

            <div class="flex items-center gap-3">
                <AthleteAvatar
                    :name="user.name"
                    :photo-url="profile?.photo_url"
                    size="sm"
                />
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold">
                        {{ user.name }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ activeKind.hint }}
                    </p>
                </div>
            </div>

            <label for="composer-caption" class="sr-only">{{
                $t('¿Qué quieres compartir?')
            }}</label>
            <textarea
                id="composer-caption"
                ref="captionInput"
                v-model="form.caption"
                rows="3"
                :maxlength="limits.caption_max"
                :placeholder="$t('Escribe una descripción…')"
                class="mt-3 w-full resize-none rounded-control border border-input bg-card px-3.5 py-3 text-[15px] shadow-fl-micro placeholder:text-muted-foreground focus:border-foreground/30 focus:ring-2 focus:ring-ring/30 focus:outline-none"
                aria-describedby="composer-caption-error"
            />
            <InputError
                id="composer-caption-error"
                :message="form.errors.caption"
            />

            <!-- Kind picker -->
            <div
                class="-mx-1 mt-3 flex [scrollbar-width:none] gap-1.5 overflow-x-auto px-1 pb-1"
                role="radiogroup"
                :aria-label="$t('Tipo de publicación')"
            >
                <button
                    v-for="item in kinds"
                    :key="item.value"
                    type="button"
                    role="radio"
                    :aria-checked="kind === item.value"
                    class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-full border px-3 text-xs font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="
                        kind === item.value
                            ? 'border-foreground bg-foreground text-background'
                            : 'border-border text-muted-foreground hover:border-foreground/30 hover:text-foreground'
                    "
                    @click="selectKind(item.value)"
                >
                    <component :is="item.icon" class="size-3.5" />
                    {{ item.label }}
                </button>
            </div>

            <div class="mt-3 space-y-3">
                <!-- Race result -->
                <div v-if="kind === 'race_result'">
                    <FancySelect
                        v-if="composer.participations.length"
                        id="composer-participation"
                        v-model="form.event_participant_id"
                        :options="participationOptions"
                        :aria-label="$t('Tu carrera')"
                        :placeholder="$t('Elige tu carrera')"
                    />
                    <p
                        v-else
                        class="rounded-control bg-fl-paper p-3 text-sm text-muted-foreground"
                    >
                        {{
                            $t(
                                'Aún no tienes resultados registrados. Aparecerán aquí después de tu próxima carrera.',
                            )
                        }}
                    </p>
                </div>

                <!-- Moment: medal or training numbers -->
                <div
                    v-if="kind === 'moment'"
                    class="space-y-2 rounded-card border border-border bg-fl-paper p-3"
                >
                    <FancySelect
                        v-if="composer.medals.length"
                        v-model="form.medal_uuid"
                        :options="medalOptions"
                        :aria-label="$t('Medalla (opcional)')"
                        :placeholder="$t('Medalla (opcional)')"
                    />
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <Input
                            v-model="form.metrics.title"
                            maxlength="80"
                            :placeholder="$t('Título (ej. Fondo largo)')"
                            :aria-label="$t('Título')"
                            class="sm:col-span-3"
                        />
                        <Input
                            v-model="form.metrics.distance_km"
                            type="number"
                            inputmode="decimal"
                            min="0"
                            step="0.01"
                            :placeholder="$t('Distancia (km)')"
                            :aria-label="$t('Distancia en kilómetros')"
                        />
                        <Input
                            v-model="form.metrics.duration_minutes"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            step="1"
                            :placeholder="$t('Tiempo (min)')"
                            :aria-label="$t('Tiempo en minutos')"
                        />
                        <label
                            class="flex h-10 items-center gap-2 rounded-control border border-input bg-card px-3 text-sm"
                        >
                            <Checkbox
                                :model-value="form.metrics.is_personal_record"
                                @update:model-value="
                                    (v) =>
                                        (form.metrics.is_personal_record = !!v)
                                "
                            />
                            {{ $t('Marca personal') }}
                        </label>
                    </div>
                </div>

                <!-- Gear -->
                <div v-if="kind === 'gear' || kind === 'legacy_plate'">
                    <FancySelect
                        v-if="kind === 'legacy_plate' && composer.medals.length"
                        v-model="form.medal_uuid"
                        :options="medalOptions"
                        :aria-label="$t('Medalla de tu Legacy Plate')"
                        :placeholder="$t('Medalla de tu Legacy Plate')"
                    />
                    <FancySelect
                        v-else-if="composer.gear.length"
                        v-model="form.gear_uuid"
                        :options="gearOptions"
                        :aria-label="$t('Producto de Mi equipo')"
                        :placeholder="$t('Elige un producto de Mi equipo')"
                    />
                    <p
                        v-else
                        class="rounded-control bg-fl-paper p-3 text-sm text-muted-foreground"
                    >
                        {{
                            kind === 'gear'
                                ? $t(
                                      'Cuando conectes un producto aparecerá aquí.',
                                  )
                                : $t(
                                      'Registra una medalla en Mi legado para mostrar tu Legacy Plate.',
                                  )
                        }}
                    </p>
                </div>

                <!-- Related event -->
                <div
                    v-if="kind !== 'race_result' && composer.editions.length"
                    class="flex items-center gap-2"
                >
                    <CalendarDays
                        class="size-4 shrink-0 text-fl-gold-ink"
                        aria-hidden="true"
                    />
                    <FancySelect
                        id="composer-event"
                        v-model="form.event_edition_id"
                        :options="editionOptions"
                        :aria-label="$t('Evento relacionado (opcional)')"
                        :placeholder="$t('Evento relacionado (opcional)')"
                        size="sm"
                        class="flex-1"
                    />
                    <button
                        v-if="form.event_edition_id"
                        type="button"
                        class="flex size-9 items-center justify-center rounded-full text-muted-foreground hover:bg-muted"
                        :aria-label="$t('Quitar evento')"
                        @click="form.event_edition_id = null"
                    >
                        <X class="size-4" />
                    </button>
                </div>
            </div>
        </div>

        <!-- Footer actions -->
        <div
            class="flex flex-wrap items-center gap-2 border-t border-border px-4 py-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] sm:px-6 sm:pb-3"
        >
            <input
                ref="fileInput"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                multiple
                class="sr-only"
                :aria-label="$t('Agregar fotos')"
                @change="pickPhotos"
            />
            <button
                type="button"
                class="inline-flex min-h-10 items-center gap-1.5 rounded-full px-3 text-sm text-muted-foreground transition-colors hover:bg-muted hover:text-foreground disabled:opacity-40"
                :disabled="form.photos.length >= limits.max_photos"
                @click="fileInput?.click()"
            >
                <ImagePlus class="size-4 text-fl-gold-ink" />
                {{ $t('Fotos') }}
                <span v-if="form.photos.length" class="legacy-numeric text-xs"
                    >{{ form.photos.length }}/{{ limits.max_photos }}</span
                >
            </button>

            <div class="ml-auto flex items-center gap-2">
                <label class="sr-only" for="composer-visibility">{{
                    $t('Quién puede verlo')
                }}</label>
                <FancySelect
                    id="composer-visibility"
                    v-model="form.visibility"
                    :options="visibilitySelectOptions"
                    size="sm"
                    class="h-10 w-36 rounded-full text-xs font-medium"
                />
                <Button
                    type="submit"
                    class="h-10 rounded-full px-5 tracking-wide"
                    :disabled="form.processing || !!missing"
                    :title="missing ?? undefined"
                >
                    {{ form.processing ? $t('Publicando…') : $t('Publicar') }}
                </Button>
            </div>

            <p
                v-if="form.progress"
                class="mt-1 h-1 w-full overflow-hidden rounded-full bg-muted"
                aria-hidden="true"
            >
                <span
                    class="block h-full bg-fl-gold transition-[width]"
                    :style="{ width: `${form.progress.percentage}%` }"
                />
            </p>
        </div>
    </form>
</template>
