<script setup lang="ts">
/**
 * `/encadenar/{token}` — "Encadena tu tarjeta a mi medalla"
 * (docs/NFC.md §Tarjetas encadenadas). Someone shared their memory: the
 * visitor signs in, then picks one of their own cards (bought online) or
 * types the code printed on it → /activar/{code}?invite={token}, where the
 * link is confirmed.
 */
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { ArrowRight, Gift, Link2, LifeBuoy, Nfc } from '@lucide/vue';
import { computed } from 'vue';
import T from '@/components/i18n/T.vue';
import InputError from '@/components/InputError.vue';
import AppDownloadBanner from '@/components/legacy/AppDownloadBanner.vue';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/i18n';
import { contact } from '@/routes';
import { show as activateShow } from '@/routes/activate';
import { lookup } from '@/routes/link-invite';

const props = defineProps<{
    token: string;
    invite: {
        valid: boolean;
        state: 'active' | 'expired' | 'used' | 'revoked';
        type: 'story' | 'athlete';
        story_title: string | null;
        event_name: string | null;
        race_name: string | null;
        owner_first_name: string | null;
        cover_url: string | null;
        holder_name: string | null;
        expires_at: string | null;
    } | null;
    loginUrl: string;
    registerUrl: string;
    cards: Array<{
        code: string;
        display_code: string;
        product_name: string | null;
        image_url: string | null;
    }>;
}>();

const { t } = useI18n();
const page = usePage();
const isAuthenticated = computed(() => page.props.auth?.user != null);

const form = useForm({ code: '' });

function submit() {
    form.post(lookup(props.token).url, { preserveScroll: true });
}

const headline = computed(() => {
    if (!props.invite) {
        return t('Esta invitación no existe');
    }

    if (!props.invite.valid) {
        return props.invite.state === 'used'
            ? t('Esta invitación ya se usó')
            : props.invite.state === 'revoked'
              ? t('Esta invitación fue desactivada')
              : t('Esta invitación ya venció');
    }

    return props.invite.owner_first_name
        ? t('{name} quiere encadenar tu tarjeta a su recuerdo', {
              name: props.invite.owner_first_name,
          })
        : t('Te invitaron a encadenar tu tarjeta');
});

const subtitle = computed(() =>
    [props.invite?.event_name, props.invite?.race_name]
        .filter(Boolean)
        .join(' · '),
);

const inputClass =
    'mt-1.5 h-12 w-full rounded-xl border border-border bg-white px-3 text-base uppercase tracking-[0.12em] text-foreground outline-none placeholder:normal-case placeholder:tracking-normal placeholder:text-muted-foreground/50 focus:border-fl-gold focus:ring-4 focus:ring-fl-gold/20';
</script>

<template>
    <Head :title="headline">
        <meta name="robots" content="noindex, nofollow" />
    </Head>

    <section class="fl-container pt-6 pb-16 sm:pt-12">
        <div class="mx-auto max-w-md">
            <!-- The memory you are invited to -->
            <div
                v-reveal="{ y: 18 }"
                class="relative overflow-hidden rounded-[var(--fl-radius-hero)] bg-fl-black text-white"
            >
                <img
                    v-if="invite?.cover_url && invite.valid"
                    :src="invite.cover_url"
                    alt=""
                    class="absolute inset-0 size-full object-cover opacity-45"
                />
                <div
                    class="pointer-events-none absolute inset-0"
                    style="
                        background:
                            radial-gradient(
                                120% 80% at 50% 0%,
                                rgb(201 164 92 / 0.3),
                                transparent 60%
                            ),
                            linear-gradient(
                                to top,
                                rgb(10 10 10 / 0.92),
                                rgb(10 10 10 / 0.35)
                            );
                    "
                    aria-hidden="true"
                />
                <div class="relative px-6 pt-10 pb-7 text-center">
                    <span
                        class="mx-auto grid size-14 place-items-center rounded-full bg-fl-gold text-fl-black shadow-fl-float"
                    >
                        <Link2
                            v-if="invite?.valid"
                            class="size-6"
                            aria-hidden="true"
                        />
                        <Gift v-else class="size-6" aria-hidden="true" />
                    </span>
                    <p
                        class="mt-5 text-[11px] font-semibold tracking-[0.22em] text-fl-gold-soft uppercase"
                    >
                        Finisher Legacy
                    </p>
                    <h1
                        class="fl-display mt-2 text-[1.65rem] leading-tight text-white sm:text-3xl"
                    >
                        {{ headline }}
                    </h1>
                    <p
                        v-if="invite?.valid && invite.story_title"
                        class="fl-display mt-3 text-xl text-fl-gold-soft"
                    >
                        «{{ invite.story_title }}»
                    </p>
                    <p
                        v-if="invite?.valid && subtitle"
                        class="mt-1 text-sm text-white/70"
                    >
                        {{ subtitle }}
                    </p>
                    <p
                        v-if="invite?.valid && invite.holder_name"
                        class="mt-4 inline-flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-1 text-xs font-medium text-white/85 backdrop-blur"
                    >
                        {{
                            $t('Tarjeta para {holder}', {
                                holder: invite.holder_name,
                            })
                        }}
                    </p>
                </div>
            </div>

            <!-- Invalid / expired -->
            <template v-if="!invite || !invite.valid">
                <p
                    class="mt-6 text-center text-base leading-relaxed text-muted-foreground"
                >
                    <T
                        >Pide a quien te la mandó que te comparta una invitación
                        nueva desde su recuerdo.</T
                    >
                </p>
                <div class="mt-6 flex justify-center">
                    <Link
                        :href="contact().url"
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-full bg-fl-black px-6 text-sm font-semibold text-white transition hover:bg-fl-graphite"
                    >
                        <LifeBuoy class="size-4" aria-hidden="true" />
                        <T>Escríbenos</T>
                    </Link>
                </div>
            </template>

            <template v-else>
                <div class="mt-8" v-reveal="{ delay: 80 }">
                    <h2 class="fl-display text-2xl">
                        <T>¿Cómo funciona?</T>
                    </h2>
                    <ol class="mt-3 grid gap-2 text-sm text-muted-foreground">
                        <li class="flex gap-2">
                            <span
                                class="legacy-numeric font-semibold text-fl-gold-ink"
                                >1</span
                            >
                            <T>Entra a tu cuenta (o créala en un minuto).</T>
                        </li>
                        <li class="flex gap-2">
                            <span
                                class="legacy-numeric font-semibold text-fl-gold-ink"
                                >2</span
                            >
                            <T
                                >Elige tu tarjeta o escribe el código impreso en
                                ella.</T
                            >
                        </li>
                        <li class="flex gap-2">
                            <span
                                class="legacy-numeric font-semibold text-fl-gold-ink"
                                >3</span
                            >
                            <T
                                >Confirma: tu tarjeta abrirá este recuerdo para
                                siempre.</T
                            >
                        </li>
                    </ol>
                </div>

                <!-- Guest: login gate -->
                <div
                    v-if="!isAuthenticated"
                    class="mt-6 flex flex-col items-center gap-4"
                >
                    <Link
                        :href="registerUrl"
                        class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-full bg-fl-black px-6 text-sm font-semibold text-white transition hover:bg-fl-graphite focus-visible:ring-4 focus-visible:ring-fl-gold/40 focus-visible:outline-none"
                    >
                        <T>Crear cuenta</T>
                        <ArrowRight class="size-4" aria-hidden="true" />
                    </Link>
                    <Link
                        :href="loginUrl"
                        class="text-sm font-medium text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        <T>Ya tengo cuenta · Iniciar sesión</T>
                    </Link>
                </div>

                <template v-else>
                    <div v-if="cards.length" class="mt-6">
                        <p
                            class="text-xs font-semibold tracking-[0.18em] text-muted-foreground uppercase"
                        >
                            <T>Tus tarjetas sin activar</T>
                        </p>
                        <div class="mt-3 grid gap-2.5">
                            <Link
                                v-for="(card, i) in cards"
                                :key="card.code"
                                v-reveal="{ index: i, y: 10 }"
                                :href="
                                    activateShow(
                                        { code: card.code },
                                        { query: { invite: token } },
                                    ).url
                                "
                                class="flex items-center gap-3 rounded-2xl border border-border bg-white p-2.5 pr-4 transition hover:-translate-y-0.5 hover:border-fl-gold/60 hover:shadow-fl-float"
                            >
                                <span
                                    class="size-14 shrink-0 overflow-hidden rounded-xl bg-fl-cream"
                                >
                                    <img
                                        v-if="card.image_url"
                                        :src="card.image_url"
                                        alt=""
                                        loading="lazy"
                                        class="size-full object-cover"
                                    />
                                    <span
                                        v-else
                                        class="grid size-full place-items-center text-fl-gold-ink"
                                    >
                                        <Nfc
                                            class="size-5"
                                            aria-hidden="true"
                                        />
                                    </span>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span
                                        class="block truncate font-semibold text-foreground"
                                        >{{
                                            card.product_name ??
                                            $t('Tu tarjeta')
                                        }}</span
                                    >
                                    <span
                                        class="legacy-numeric mt-0.5 block font-mono text-xs tracking-[0.14em] text-muted-foreground"
                                        >{{ card.display_code }}</span
                                    >
                                </span>
                                <ArrowRight
                                    class="size-4 shrink-0 text-fl-gold-ink"
                                    aria-hidden="true"
                                />
                            </Link>
                        </div>
                    </div>

                    <form class="mt-6" @submit.prevent="submit">
                        <label for="card-code" class="text-sm font-medium">
                            {{
                                cards.length
                                    ? $t('¿Es otra tarjeta? Escribe su código')
                                    : $t(
                                          'Escribe el código impreso en tu tarjeta',
                                      )
                            }}
                        </label>
                        <input
                            id="card-code"
                            v-model="form.code"
                            type="text"
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck="false"
                            maxlength="200"
                            placeholder="ABCD-EFGH-JKMN"
                            :class="inputClass"
                        />
                        <InputError :message="form.errors.code" />
                        <button
                            type="submit"
                            class="mt-4 inline-flex h-11 w-full items-center justify-center gap-2 rounded-full bg-fl-gold px-6 text-sm font-semibold text-fl-black shadow-fl-float transition hover:bg-fl-gold-dim hover:text-white focus-visible:ring-4 focus-visible:ring-fl-gold/40 focus-visible:outline-none disabled:opacity-60"
                            :disabled="
                                form.processing || form.code.trim() === ''
                            "
                        >
                            <Spinner v-if="form.processing" class="size-4" />
                            <template v-else>
                                <Link2 class="size-4" aria-hidden="true" />
                                <T>Continuar</T>
                            </template>
                        </button>
                    </form>
                </template>
            </template>
        </div>
    </section>
    <AppDownloadBanner />
</template>
