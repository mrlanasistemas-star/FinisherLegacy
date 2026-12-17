<script setup lang="ts">
/**
 * Page-shaped placeholders (shimmer `.fl-skeleton`, app.css) shown by
 * NavigationLoader while a slow Inertia visit resolves, so the next page
 * "arrives" in its own layout instead of a blank screen:
 *
 *   grid     store catalog / category / collections
 *   product  product detail (gallery + buy box)
 *   cart     cart lines + summary
 *   list     my orders / my legacy (cards in a column)
 */
export type SkeletonKind = 'grid' | 'product' | 'cart' | 'list';

defineProps<{ kind: SkeletonKind }>();
</script>

<template>
    <div class="fl-container py-10 md:py-14" aria-hidden="true">
        <!-- grid -->
        <template v-if="kind === 'grid'">
            <div class="fl-skeleton h-3 w-24" />
            <div class="fl-skeleton mt-4 h-9 w-64 max-w-full md:h-11" />
            <div class="mt-8 flex gap-2 overflow-hidden">
                <div
                    v-for="n in 5"
                    :key="n"
                    class="fl-skeleton h-10 w-24 shrink-0 rounded-full"
                />
            </div>
            <div
                class="mt-10 grid grid-cols-2 gap-x-4 gap-y-10 sm:gap-x-6 lg:grid-cols-3 xl:grid-cols-4"
            >
                <div
                    v-for="n in 8"
                    :key="n"
                    :class="n > 4 ? 'hidden lg:block' : ''"
                >
                    <div class="fl-skeleton aspect-[4/5] w-full rounded-card" />
                    <div class="fl-skeleton mt-4 h-4 w-4/5" />
                    <div class="fl-skeleton mt-2 h-3 w-2/5" />
                </div>
            </div>
        </template>

        <!-- product -->
        <div
            v-else-if="kind === 'product'"
            class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)] lg:gap-14"
        >
            <div>
                <div class="fl-skeleton aspect-square w-full rounded-hero" />
                <div class="mt-3 grid grid-cols-4 gap-3">
                    <div
                        v-for="n in 4"
                        :key="n"
                        class="fl-skeleton aspect-square rounded-control"
                    />
                </div>
            </div>
            <div class="lg:pt-6">
                <div class="fl-skeleton h-3 w-28" />
                <div class="fl-skeleton mt-4 h-10 w-11/12" />
                <div class="fl-skeleton mt-3 h-10 w-2/3" />
                <div class="fl-skeleton mt-6 h-7 w-32" />
                <div class="mt-8 space-y-2">
                    <div class="fl-skeleton h-3 w-full" />
                    <div class="fl-skeleton h-3 w-11/12" />
                    <div class="fl-skeleton h-3 w-3/4" />
                </div>
                <div class="mt-8 flex flex-wrap gap-2">
                    <div
                        v-for="n in 4"
                        :key="n"
                        class="fl-skeleton h-11 w-16 rounded-full"
                    />
                </div>
                <div class="fl-skeleton mt-8 h-12 w-full rounded-full" />
            </div>
        </div>

        <!-- cart -->
        <template v-else-if="kind === 'cart'">
            <div class="fl-skeleton h-3 w-16" />
            <div class="fl-skeleton mt-3 h-9 w-56" />
            <div
                class="mt-8 grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-12"
            >
                <div class="divide-y divide-border border-y border-border">
                    <div
                        v-for="n in 3"
                        :key="n"
                        class="flex gap-4 py-6 sm:gap-6"
                    >
                        <div
                            class="fl-skeleton aspect-[4/5] w-24 shrink-0 rounded-card sm:w-32"
                        />
                        <div class="flex flex-1 flex-col">
                            <div class="flex justify-between gap-4">
                                <div class="fl-skeleton h-4 w-1/2" />
                                <div class="fl-skeleton h-4 w-16" />
                            </div>
                            <div class="fl-skeleton mt-2 h-3 w-1/3" />
                            <div class="mt-auto flex justify-between pt-4">
                                <div
                                    class="fl-skeleton h-11 w-32 rounded-full"
                                />
                                <div class="fl-skeleton size-11 rounded-full" />
                            </div>
                        </div>
                    </div>
                </div>
                <div class="fl-card hidden space-y-4 p-6 lg:block">
                    <div class="fl-skeleton h-6 w-28" />
                    <div class="fl-skeleton h-11 w-full" />
                    <div class="fl-skeleton h-3 w-full" />
                    <div class="fl-skeleton h-3 w-full" />
                    <div class="fl-skeleton h-6 w-full" />
                    <div class="fl-skeleton h-12 w-full rounded-full" />
                </div>
            </div>
        </template>

        <!-- list -->
        <template v-else>
            <div class="fl-skeleton h-3 w-20" />
            <div class="fl-skeleton mt-3 h-9 w-60 max-w-full" />
            <div class="mt-8 space-y-4">
                <div
                    v-for="n in 4"
                    :key="n"
                    class="fl-card flex items-center gap-4 p-4 sm:p-5"
                >
                    <div class="fl-skeleton size-14 shrink-0 rounded-control" />
                    <div class="flex-1 space-y-2">
                        <div class="fl-skeleton h-4 w-1/2" />
                        <div class="fl-skeleton h-3 w-1/3" />
                    </div>
                    <div
                        class="fl-skeleton hidden h-8 w-24 rounded-full sm:block"
                    />
                </div>
            </div>
        </template>
    </div>
</template>
