<script setup lang="ts">
/**
 * `/activar/{code}` — the activation experience. One clear next step per
 * state, big buttons, no jargon:
 *   1 Tu tag · 2 Tu cuenta · 3 Activar · 4 ¿De qué carrera? · 5 tu recuerdo
 *
 * Step 3 lets the person choose what the card opens (docs/NFC.md §Tarjetas
 * encadenadas): a new memory, one of their memories (another card of the
 * same medal for Papá, el tío…), a memory they were invited to, or their
 * profile. A chained card ends on the "quedó encadenada" screen.
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    Check,
    Clock,
    Flag,
    Gift,
    LifeBuoy,
    Link2,
    PenLine,
    Sparkles,
    UserRound,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import T from '@/components/i18n/T.vue';
import InputError from '@/components/InputError.vue';
import AppDownloadBanner from '@/components/legacy/AppDownloadBanner.vue';
import LegacyTagArt from '@/components/legacy/LegacyTagArt.vue';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/i18n';
import { contact } from '@/routes';
import {
    complete,
    continueMethod,
    index as activateIndex,
    store,
} from '@/routes/activate';
import { show as storyShow } from '@/routes/legacy/story';
import { formatStoryDate } from '@/types/legacy-tags';
import type { ParticipationOption, TagSummary } from '@/types/legacy-tags';

const props = defineProps<{
    code: string;
    displayCode: string;
    state: 'activatable' | 'mine' | 'taken' | 'unavailable';
    reason: string | null;
    message: string | null;
    source: string;
    tag: TagSummary | null;
    firstName: string | null;
    story: { public_id: string; title: string | null } | null;
    participations: ParticipationOption[];
    linked?: {
        type: 'story' | 'athlete';
        title: string | null;
        url: string | null;
        holder_name: string | null;
        linked_at: string | null;
    } | null;
    linkableStories?: LinkableStory[];
    invite?: LinkInvitePreview | null;
}>();

type LinkableStory = {
    public_id: string;
    title: string;
    cover_url: string | null;
    event_name: string | null;
    race_name: string | null;
    medal_label: string | null;
    linked_cards_count: number;
    year: number | null;
};

type LinkInvitePreview = {
    token: string;
    valid: boolean;
    state: string;
    story_title: string | null;
    event_name: string | null;
    owner_first_name: string | null;
    cover_url: string | null;
    holder_name: string | null;
};

type Mode = 'new' | 'link_story' | 'link_invite' | 'link_profile';

const { t } = useI18n();
const page = usePage();
const isAuthenticated = computed(() => page.props.auth?.user != null);
const collectionName = computed(
    () => props.tag?.collection?.name ?? props.tag?.product_name ?? null,
);

const activating = ref(false);
const stories = computed(() => props.linkableStories ?? []);
const validInvite = computed(() => (props.invite?.valid ? props.invite : null));
const mode = ref<Mode>(validInvite.value ? 'link_invite' : 'new');
const storyId = ref<string | null>(stories.value[0]?.public_id ?? null);
const inviteInput = ref('');
const holderName = ref(validInvite.value?.holder_name ?? '');
const errors = computed(() => page.props.errors ?? {});

/** A pasted /encadenar/{token} link or the bare 40-char token. */
const inviteToken = computed(() => {
    if (validInvite.value) {
        return validInvite.value.token;
    }

    const match = inviteInput.value.trim().match(/([A-Za-z0-9]{40})\/?$/);

    return match ? match[1] : '';
});

const canSubmit = computed(() => {
    if (mode.value === 'link_story') {
        return storyId.value !== null;
    }

    if (mode.value === 'link_invite') {
        return inviteToken.value !== '';
    }

    return true;
});

const modes = computed(() => {
    const list: Array<{
        key: Mode;
        icon: typeof Sparkles;
        title: string;
        body: string;
    }> = [
        {
            key: 'new',
            icon: Sparkles,
            title: t('Crear un recuerdo nuevo'),
            body: t('Tu propia historia: tu carrera, fotos y dedicatoria.'),
        },
    ];

    if (stories.value.length > 0) {
        list.push({
            key: 'link_story',
            icon: Link2,
            title: t('Encadenar a un recuerdo mío'),
            body: t(
                'Otra tarjeta de la misma medalla, para tu papá, tu tío o quien tú quieras. Abre el mismo recuerdo.',
            ),
        });
    }

    list.push(
        {
            key: 'link_invite',
            icon: Gift,
            title: t('Encadenar con una invitación'),
            body: t(
                'Alguien te compartió su recuerdo: tu tarjeta abrirá su medalla.',
            ),
        },
        {
            key: 'link_profile',
            icon: UserRound,
            title: t('Encadenar a mi perfil'),
            body: t('La tarjeta abre tu perfil público de atleta.'),
        },
    );

    return list;
});

function activate() {
    activating.value = true;
    const body: Record<string, string | null> = {
        source: props.source,
        mode: mode.value,
    };

    if (mode.value !== 'new') {
        body.holder_name = holderName.value.trim() || null;
    }

    if (mode.value === 'link_story') {
        body.story_public_id = storyId.value;
    }

    if (mode.value === 'link_invite') {
        body.invite_token = inviteToken.value;
    }

    router.post(store(props.code).url, body, {
        preserveScroll: true,
        onFinish: () => (activating.value = false),
    });
}

const linkedFor = computed(() =>
    props.linked?.holder_name
        ? t('para {holder}', { holder: props.linked.holder_name })
        : null,
);

const race = useForm({
    race_mode: (props.participations.length > 0
        ? 'participation'
        : 'manual') as 'participation' | 'manual' | 'later',
    event_participant_id: props.participations[0]?.id ?? null,
    event_name: '',
    distance: '',
    race_date: '',
    location: '',
    result_time: '',
});

function chooseLater() {
    race.race_mode = 'later';
    submitRace();
}

function submitRace() {
    race.post(complete(props.code).url, { preserveScroll: true });
}

const steps = computed(() => [
    { key: 'tag', label: t('Tu tag'), done: true },
    {
        key: 'account',
        label: t('Tu cuenta'),
        done: isAuthenticated.value,
    },
    { key: 'activate', label: t('Activar'), done: props.state === 'mine' },
    { key: 'race', label: t('Tu carrera'), done: props.linked != null },
]);

const currentStep = computed(() => steps.value.findIndex((s) => !s.done));

const inputClass =
    'mt-1.5 h-12 w-full rounded-xl border border-border bg-white px-3 text-base text-foreground outline-none placeholder:text-muted-foreground/50 focus:border-fl-gold focus:ring-4 focus:ring-fl-gold/20';
</script>

<template>
    <Head
        :title="
            collectionName
                ? $t('Activa tu {name}', { name: collectionName })
                : $t('Activa tu Finisher Legacy')
        "
    >
        <meta name="robots" content="noindex, nofollow" />
    </Head>

    <section class="fl-container pt-6 pb-16 sm:pt-12">
        <div class="mx-auto max-w-md">
            <!-- Progress -->
            <ol
                v-if="state === 'activatable' || state === 'mine'"
                class="mb-6 flex items-center gap-2"
                :aria-label="$t('Pasos para activar')"
            >
                <li
                    v-for="(step, i) in steps"
                    :key="step.key"
                    class="flex flex-1 flex-col gap-1.5"
                    :aria-current="i === currentStep ? 'step' : undefined"
                >
                    <span
                        class="h-1 rounded-full transition-colors"
                        :class="
                            step.done
                                ? 'bg-fl-gold'
                                : i === currentStep
                                  ? 'bg-fl-black'
                                  : 'bg-fl-line'
                        "
                    />
                    <span
                        class="text-[11px] font-medium"
                        :class="
                            i === currentStep
                                ? 'text-foreground'
                                : 'text-muted-foreground'
                        "
                        >{{ step.label }}</span
                    >
                </li>
            </ol>

            <!-- 1 · Tu tag -->
            <div
                class="relative overflow-hidden rounded-[var(--fl-radius-hero)] bg-fl-black px-6 pt-8 pb-6 text-white"
            >
                <div
                    class="pointer-events-none absolute inset-0 opacity-60"
                    style="
                        background: radial-gradient(
                            120% 80% at 50% 0%,
                            rgb(201 164 92 / 0.28),
                            transparent 60%
                        );
                    "
                    aria-hidden="true"
                />
                <div class="relative mx-auto w-32 sm:w-36">
                    <LegacyTagArt :tag="tag" />
                </div>
                <div class="relative mt-5 text-center">
                    <p
                        class="text-[11px] font-semibold tracking-[0.22em] text-fl-gold-soft uppercase"
                    >
                        Finisher Legacy
                    </p>
                    <h1
                        class="fl-display mt-2 text-3xl leading-tight text-white"
                    >
                        {{ collectionName ?? $t('Tu tag') }}
                    </h1>
                    <p
                        v-if="tag?.collection?.tagline"
                        class="mt-2 text-sm text-white/70"
                    >
                        {{ tag.collection.tagline }}
                    </p>
                    <p
                        class="legacy-numeric mt-3 font-mono text-xs tracking-[0.18em] text-white/50"
                    >
                        {{ displayCode }}
                    </p>
                </div>
            </div>

            <!-- Activatable: 2 Tu cuenta + 3 Activar -->
            <template v-if="state === 'activatable'">
                <div class="mt-8">
                    <h2 class="fl-display text-2xl">
                        {{
                            isAuthenticated
                                ? firstName
                                    ? $t(
                                          '{name}, este tag está listo para ser tuyo',
                                          { name: firstName },
                                      )
                                    : $t('Este tag está listo para ser tuyo')
                                : $t('Hazlo tuyo en un minuto')
                        }}
                    </h2>
                    <p
                        class="mt-2 text-sm leading-relaxed text-muted-foreground"
                    >
                        {{
                            isAuthenticated
                                ? $t(
                                      'Al activarlo, queda ligado a tu cuenta y abre tu recuerdo cada vez que alguien lo acerque a su teléfono.',
                                  )
                                : $t(
                                      'Crea tu cuenta o inicia sesión. Te traemos de vuelta aquí para terminar.',
                                  )
                        }}
                    </p>
                </div>

                <div
                    v-if="!isAuthenticated"
                    class="mt-6 flex flex-col items-center gap-4"
                >
                    <Link
                        :href="
                            continueMethod({ code, provider: 'register' }).url
                        "
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-full bg-fl-black px-6 text-sm font-semibold text-white transition hover:bg-fl-graphite focus-visible:ring-4 focus-visible:ring-fl-gold/40 focus-visible:outline-none"
                    >
                        <T>Crear cuenta</T>
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </Link>
                    <Link
                        :href="continueMethod({ code, provider: 'login' }).url"
                        class="text-sm font-medium text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        <T>Ya tengo cuenta · Iniciar sesión</T>
                    </Link>
                </div>

                <div v-else class="mt-6">
                    <fieldset>
                        <legend
                            class="text-xs font-semibold tracking-[0.18em] text-muted-foreground uppercase"
                        >
                            <T>¿Qué abrirá esta tarjeta?</T>
                        </legend>
                        <div class="mt-3 grid gap-3">
                            <label
                                v-for="(m, i) in modes"
                                :key="m.key"
                                v-reveal="{ index: i, y: 12 }"
                                class="group flex cursor-pointer items-start gap-3 rounded-2xl border bg-white p-4 transition duration-200"
                                :class="
                                    mode === m.key
                                        ? 'border-fl-gold shadow-fl-float ring-2 ring-fl-gold/30'
                                        : 'border-border hover:-translate-y-0.5 hover:border-fl-gold/60'
                                "
                            >
                                <input
                                    v-model="mode"
                                    type="radio"
                                    name="mode"
                                    :value="m.key"
                                    class="sr-only"
                                />
                                <span
                                    class="grid size-10 shrink-0 place-items-center rounded-xl transition-colors"
                                    :class="
                                        mode === m.key
                                            ? 'bg-fl-gold text-fl-black'
                                            : 'bg-fl-cream text-fl-gold-ink'
                                    "
                                >
                                    <component
                                        :is="m.icon"
                                        class="size-5"
                                        aria-hidden="true"
                                    />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="block font-semibold text-foreground"
                                        >{{ m.title }}</span
                                    >
                                    <span
                                        class="mt-0.5 block text-sm leading-snug text-muted-foreground"
                                        >{{ m.body }}</span
                                    >
                                </span>
                                <Check
                                    v-if="mode === m.key"
                                    class="mt-1 size-5 shrink-0 text-fl-gold-ink"
                                    aria-hidden="true"
                                />
                            </label>
                        </div>
                    </fieldset>

                    <Transition
                        enter-active-class="transition duration-300 ease-out"
                        enter-from-class="opacity-0 -translate-y-1"
                        leave-active-class="transition duration-150 ease-in"
                        leave-to-class="opacity-0"
                        mode="out-in"
                    >
                        <!-- B · pick one of my memories -->
                        <fieldset
                            v-if="mode === 'link_story'"
                            key="story"
                            class="mt-5"
                        >
                            <legend class="text-sm font-semibold">
                                <T>Elige el recuerdo</T>
                            </legend>
                            <div class="mt-3 grid gap-2.5">
                                <label
                                    v-for="s in stories"
                                    :key="s.public_id"
                                    class="flex cursor-pointer items-center gap-3 rounded-2xl border bg-white p-2.5 pr-4 transition"
                                    :class="
                                        storyId === s.public_id
                                            ? 'border-fl-gold ring-2 ring-fl-gold/30'
                                            : 'border-border hover:border-fl-gold/60'
                                    "
                                >
                                    <input
                                        v-model="storyId"
                                        type="radio"
                                        name="story"
                                        :value="s.public_id"
                                        class="sr-only"
                                    />
                                    <span
                                        class="size-16 shrink-0 overflow-hidden rounded-xl bg-fl-cream"
                                    >
                                        <img
                                            v-if="s.cover_url"
                                            :src="s.cover_url"
                                            alt=""
                                            loading="lazy"
                                            class="size-full object-cover"
                                        />
                                        <span
                                            v-else
                                            class="grid size-full place-items-center text-fl-gold-ink"
                                        >
                                            <Flag
                                                class="size-5"
                                                aria-hidden="true"
                                            />
                                        </span>
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span
                                            class="block truncate font-semibold text-foreground"
                                            >{{ s.title }}</span
                                        >
                                        <span
                                            class="mt-0.5 block truncate text-sm text-muted-foreground"
                                            >{{
                                                [
                                                    s.event_name !== s.title
                                                        ? s.event_name
                                                        : null,
                                                    s.race_name,
                                                    s.year,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ') ||
                                                s.medal_label
                                            }}</span
                                        >
                                        <span
                                            v-if="s.linked_cards_count > 0"
                                            class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-fl-gold-ink"
                                        >
                                            <Link2
                                                class="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {{
                                                s.linked_cards_count === 1
                                                    ? $t('1 tarjeta encadenada')
                                                    : $t(
                                                          '{count} tarjetas encadenadas',
                                                          {
                                                              count: s.linked_cards_count,
                                                          },
                                                      )
                                            }}
                                        </span>
                                    </span>
                                </label>
                            </div>
                            <InputError :message="errors.story_public_id" />
                        </fieldset>

                        <!-- C · an invitation -->
                        <div
                            v-else-if="mode === 'link_invite'"
                            key="invite"
                            class="mt-5"
                        >
                            <div
                                v-if="validInvite"
                                class="flex items-center gap-3 rounded-2xl border border-fl-gold/40 bg-fl-cream/60 p-3"
                            >
                                <span
                                    class="size-14 shrink-0 overflow-hidden rounded-xl bg-white"
                                >
                                    <img
                                        v-if="validInvite.cover_url"
                                        :src="validInvite.cover_url"
                                        alt=""
                                        class="size-full object-cover"
                                    />
                                    <span
                                        v-else
                                        class="grid size-full place-items-center text-fl-gold-ink"
                                    >
                                        <Gift
                                            class="size-5"
                                            aria-hidden="true"
                                        />
                                    </span>
                                </span>
                                <p class="min-w-0 text-sm leading-snug">
                                    {{
                                        validInvite.owner_first_name
                                            ? $t(
                                                  '{name} te invitó a encadenar tu tarjeta a',
                                                  {
                                                      name: validInvite.owner_first_name,
                                                  },
                                              )
                                            : $t(
                                                  'Te invitaron a encadenar tu tarjeta a',
                                              )
                                    }}
                                    <strong class="block truncate">{{
                                        validInvite.story_title ??
                                        $t('su perfil')
                                    }}</strong>
                                </p>
                            </div>
                            <div v-else>
                                <label
                                    for="invite-code"
                                    class="text-sm font-medium"
                                    ><T>Enlace de invitación</T></label
                                >
                                <input
                                    id="invite-code"
                                    v-model="inviteInput"
                                    type="text"
                                    autocomplete="off"
                                    autocapitalize="off"
                                    spellcheck="false"
                                    :placeholder="
                                        $t(
                                            'Pega aquí el enlace que te compartieron',
                                        )
                                    "
                                    :class="inputClass"
                                />
                                <p class="mt-1.5 text-xs text-muted-foreground">
                                    <T
                                        >Es el enlace /encadenar/… que te mandó
                                        quien te invitó.</T
                                    >
                                </p>
                                <InputError :message="errors.invite_token" />
                            </div>
                        </div>
                    </Transition>

                    <div v-if="mode !== 'new'" class="mt-5">
                        <label for="holder" class="text-sm font-medium"
                            ><T>¿Para quién es esta tarjeta?</T>
                            <span class="font-normal text-muted-foreground"
                                >· <T>opcional</T></span
                            ></label
                        >
                        <input
                            id="holder"
                            v-model="holderName"
                            type="text"
                            maxlength="80"
                            autocomplete="off"
                            :placeholder="$t('Papá, Tío Juan, Mi entrenador…')"
                            :class="inputClass"
                        />
                        <InputError :message="errors.holder_name" />
                    </div>

                    <button
                        type="button"
                        class="mt-6 inline-flex h-11 w-full items-center justify-center gap-2 rounded-full bg-fl-gold px-6 text-sm font-semibold text-fl-black shadow-fl-float transition hover:bg-fl-gold-dim hover:text-white focus-visible:ring-4 focus-visible:ring-fl-gold/40 focus-visible:outline-none disabled:opacity-60"
                        :disabled="activating || !canSubmit"
                        @click="activate"
                    >
                        <Spinner v-if="activating" class="size-4" />
                        <template v-else-if="mode === 'new'">
                            <Sparkles class="size-4" aria-hidden="true" />
                            <T>Activar mi tag</T>
                        </template>
                        <template v-else>
                            <Link2 class="size-4" aria-hidden="true" />
                            <T>Encadenar tarjeta</T>
                        </template>
                    </button>
                    <p class="mt-3 text-center text-xs text-muted-foreground">
                        {{
                            mode === 'new'
                                ? $t('Solo una persona puede activarlo.')
                                : $t(
                                      'El encadenamiento es permanente: esta tarjeta siempre abrirá lo que elijas.',
                                  )
                        }}
                    </p>
                </div>
            </template>

            <!-- Chained card: done -->
            <template v-else-if="state === 'mine' && linked">
                <div class="mt-8 text-center" v-reveal="{ y: 16 }">
                    <span
                        class="mx-auto grid size-14 place-items-center rounded-full bg-fl-gold text-fl-black shadow-fl-float"
                    >
                        <Link2 class="size-6" aria-hidden="true" />
                    </span>
                    <p
                        class="mt-4 inline-flex items-center gap-1.5 rounded-full bg-fl-cream px-3 py-1 text-xs font-semibold text-fl-gold-ink"
                    >
                        <Check class="size-3.5" aria-hidden="true" />
                        <T>Encadenada</T>
                    </p>
                    <h2 class="fl-display mt-3 text-2xl leading-tight">
                        {{
                            linked.type === 'athlete'
                                ? $t(
                                      'Esta tarjeta quedó encadenada a tu perfil',
                                  )
                                : $t(
                                      'Esta tarjeta quedó encadenada a {story}',
                                      {
                                          story:
                                              linked.title ?? $t('tu recuerdo'),
                                      },
                                  )
                        }}
                    </h2>
                    <p
                        v-if="linkedFor"
                        class="fl-display mt-1 text-lg text-fl-gold-ink"
                    >
                        {{ linkedFor }}
                    </p>
                    <p
                        class="mx-auto mt-3 max-w-sm text-sm leading-relaxed text-muted-foreground"
                    >
                        <T
                            >Cada vez que alguien la acerque a su teléfono, se
                            abrirá ese recuerdo. Es permanente.</T
                        >
                    </p>
                    <a
                        v-if="linked.url"
                        :href="linked.url"
                        class="mt-6 inline-flex h-11 w-full items-center justify-center gap-2 rounded-full bg-fl-black px-6 text-sm font-semibold text-white transition hover:bg-fl-graphite focus-visible:ring-4 focus-visible:ring-fl-gold/40 focus-visible:outline-none"
                    >
                        {{
                            linked.type === 'athlete'
                                ? $t('Ver mi perfil')
                                : $t('Ver el recuerdo')
                        }}
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </a>
                </div>
            </template>

            <!-- 4 · ¿De qué carrera es este recuerdo? -->
            <template v-else-if="state === 'mine'">
                <div class="mt-8">
                    <p
                        class="inline-flex items-center gap-1.5 rounded-full bg-fl-cream px-3 py-1 text-xs font-semibold text-fl-gold-ink"
                    >
                        <Check class="size-3.5" aria-hidden="true" />
                        <T>Activado</T>
                    </p>
                    <h2 class="fl-display mt-3 text-2xl">
                        <T>¿De qué carrera es este recuerdo?</T>
                    </h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        {{
                            $t(
                                'Lo usamos para tu historia. Puedes cambiarlo cuando quieras.',
                            )
                        }}
                    </p>
                </div>

                <form class="mt-6 grid gap-3" @submit.prevent="submitRace">
                    <fieldset class="grid gap-3">
                        <legend class="sr-only"><T>Elige tu carrera</T></legend>
                        <label
                            v-for="p in participations"
                            :key="p.id"
                            class="flex cursor-pointer items-start gap-3 rounded-2xl border bg-white p-4 transition"
                            :class="
                                race.race_mode === 'participation' &&
                                race.event_participant_id === p.id
                                    ? 'border-fl-gold ring-2 ring-fl-gold/30'
                                    : 'border-border hover:border-fl-gold/60'
                            "
                        >
                            <input
                                type="radio"
                                name="race"
                                class="mt-1 size-5 accent-[var(--fl-gold-dim)]"
                                :checked="
                                    race.race_mode === 'participation' &&
                                    race.event_participant_id === p.id
                                "
                                @change="
                                    race.race_mode = 'participation';
                                    race.event_participant_id = p.id;
                                "
                            />
                            <span class="min-w-0">
                                <span
                                    class="block font-semibold text-foreground"
                                    >{{ p.event_name ?? $t('Carrera') }}</span
                                >
                                <span
                                    class="legacy-numeric mt-0.5 block text-sm text-muted-foreground"
                                    >{{
                                        [
                                            p.race ?? p.distance,
                                            formatStoryDate(p.date),
                                            p.time,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}</span
                                >
                            </span>
                        </label>

                        <label
                            class="flex cursor-pointer items-center gap-3 rounded-2xl border bg-white p-4 transition"
                            :class="
                                race.race_mode === 'manual'
                                    ? 'border-fl-gold ring-2 ring-fl-gold/30'
                                    : 'border-border hover:border-fl-gold/60'
                            "
                        >
                            <input
                                type="radio"
                                name="race"
                                class="size-5 accent-[var(--fl-gold-dim)]"
                                :checked="race.race_mode === 'manual'"
                                @change="race.race_mode = 'manual'"
                            />
                            <PenLine
                                class="size-5 text-fl-gold-ink"
                                aria-hidden="true"
                            />
                            <span class="font-semibold"
                                ><T>Otra carrera</T></span
                            >
                        </label>
                    </fieldset>
                    <InputError :message="race.errors.event_participant_id" />

                    <div
                        v-if="race.race_mode === 'manual'"
                        class="grid gap-4 rounded-2xl border border-border bg-fl-paper p-4"
                    >
                        <div>
                            <label for="r-name" class="text-sm font-medium"
                                ><T>Nombre de la carrera</T></label
                            >
                            <input
                                id="r-name"
                                v-model="race.event_name"
                                type="text"
                                maxlength="160"
                                placeholder="Ironman 70.3 Cozumel"
                                :class="inputClass"
                            />
                            <InputError :message="race.errors.event_name" />
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="r-dist" class="text-sm font-medium"
                                    ><T>Distancia</T></label
                                >
                                <input
                                    id="r-dist"
                                    v-model="race.distance"
                                    type="text"
                                    maxlength="60"
                                    placeholder="21 km"
                                    :class="inputClass"
                                />
                            </div>
                            <div>
                                <label for="r-time" class="text-sm font-medium"
                                    ><T>Tu tiempo</T></label
                                >
                                <input
                                    id="r-time"
                                    v-model="race.result_time"
                                    type="text"
                                    inputmode="numeric"
                                    maxlength="12"
                                    placeholder="1:45:30"
                                    :class="[inputClass, 'legacy-numeric']"
                                />
                                <InputError
                                    :message="race.errors.result_time"
                                />
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="r-date" class="text-sm font-medium"
                                    ><T>Fecha</T></label
                                >
                                <input
                                    id="r-date"
                                    v-model="race.race_date"
                                    type="date"
                                    :class="inputClass"
                                />
                                <InputError :message="race.errors.race_date" />
                            </div>
                            <div>
                                <label for="r-loc" class="text-sm font-medium"
                                    ><T>Lugar</T></label
                                >
                                <input
                                    id="r-loc"
                                    v-model="race.location"
                                    type="text"
                                    maxlength="160"
                                    placeholder="Cozumel"
                                    :class="inputClass"
                                />
                            </div>
                        </div>
                    </div>

                    <button
                        type="submit"
                        class="mt-2 inline-flex h-11 w-full items-center justify-center gap-2 rounded-full bg-fl-black px-6 text-sm font-semibold text-white transition hover:bg-fl-graphite focus-visible:ring-4 focus-visible:ring-fl-gold/40 focus-visible:outline-none disabled:opacity-60"
                        :disabled="race.processing"
                    >
                        <Spinner v-if="race.processing" class="size-4" />
                        <template v-else>
                            <Flag class="size-4" aria-hidden="true" />
                            <T>Crear mi recuerdo</T>
                        </template>
                    </button>
                    <button
                        type="button"
                        class="mx-auto inline-flex items-center gap-1.5 py-2 text-sm font-medium text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                        :disabled="race.processing"
                        @click="chooseLater"
                    >
                        <Clock class="size-4" aria-hidden="true" />
                        <T>Lo completo después</T>
                    </button>
                </form>
            </template>

            <!-- Taken by someone else / not activatable -->
            <template v-else>
                <div class="mt-8">
                    <h2 class="fl-display text-2xl">
                        {{
                            state === 'taken'
                                ? $t('Este tag ya tiene dueño')
                                : $t('Este tag no se puede activar')
                        }}
                    </h2>
                    <p
                        class="mt-3 text-base leading-relaxed text-muted-foreground"
                    >
                        {{ message }}
                    </p>
                </div>
                <div class="mt-6 flex flex-col items-start gap-4">
                    <Link
                        :href="contact().url"
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-full bg-fl-black px-6 text-sm font-semibold text-white transition hover:bg-fl-graphite"
                    >
                        <LifeBuoy class="size-4" aria-hidden="true" />
                        <T>Escríbenos</T>
                    </Link>
                    <Link
                        v-if="state === 'taken' && !isAuthenticated"
                        :href="continueMethod({ code, provider: 'login' }).url"
                        class="text-sm font-semibold text-fl-gold-ink underline-offset-4 hover:underline"
                    >
                        <T>¿Es tuyo? Inicia sesión</T>
                    </Link>
                    <Link
                        :href="activateIndex().url"
                        class="text-sm font-medium text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        <T>Probar con otro código</T>
                    </Link>
                </div>
            </template>

            <p
                v-if="story && state === 'mine'"
                class="mt-8 text-center text-xs text-muted-foreground"
            >
                <Link
                    :href="storyShow(story.public_id).url"
                    class="underline underline-offset-4"
                    ><T>Ver mi recuerdo</T></Link
                >
            </p>
        </div>
    </section>
    <AppDownloadBanner />
</template>
