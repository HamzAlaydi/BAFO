<script setup lang="ts">
import { EyeOff } from '@lucide/vue'
import type { IssuerActivityEntry, IssuerLiveMetrics } from '~/types/api/bidding'
import type { Direction } from '~/types/api/competitions'

/**
 * The issuer console while blind (FEEDBACK_R1 §5.4, D-R1-01/02): prices, rankings and bidder identities
 * stay hidden until closing. It shows the five activity counters, and the activity feed: each accepted
 * offer as its receipt time plus «تحسّن أفضل عرض» (green logo chevron) or «عرض جديد لم يحسّن أفضل
 * عرض» (neutral dot). Every value comes from the blind snapshot; nothing is inferred on the client.
 */
const props = defineProps<{
  metrics: IssuerLiveMetrics
  online: number
  activity: IssuerActivityEntry[]
  direction: Direction
  /** Changed `seq`s to highlight for 300 ms (off under reduced motion). */
  fresh?: ReadonlySet<number>
}>()

const { t } = useI18n()
const titleId = useId()

const counters = computed(() => [
  { key: 'offers', value: props.metrics.offers_count },
  { key: 'with_offers', value: props.metrics.participants_with_offers },
  { key: 'joined', value: props.metrics.participants_joined },
  { key: 'online', value: props.online },
  { key: 'best_improvements', value: props.metrics.best_improvements_count ?? null },
])
</script>

<template>
  <section
    class="flex flex-col gap-4"
    data-testid="issuer-blind-panel"
    :aria-labelledby="titleId"
  >
    <UiCard padding="sm">
      <div class="flex items-start gap-3">
        <span
          class="flex size-10 shrink-0 items-center justify-center rounded-md bg-neutral-soft text-neutral-soft-fg"
          aria-hidden="true"
        >
          <EyeOff :size="20" />
        </span>
        <div class="flex min-w-0 flex-col gap-1">
          <h2
            :id="titleId"
            class="text-base font-bold text-fg"
          >
            {{ t('live.console.blind.title') }}
          </h2>
          <p class="text-sm text-fg-muted">
            {{ t('live.console.blind.body') }}
          </p>
        </div>
      </div>
    </UiCard>

    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
      <div
        v-for="counter in counters"
        :key="counter.key"
        class="rounded-lg border border-line bg-surface p-4"
        :data-testid="`blind-counter-${counter.key}`"
      >
        <dt class="text-xs text-fg-muted">
          {{ t(`live.console.blind.counters.${counter.key}`) }}
        </dt>
        <dd class="text-xl font-bold text-fg tabular-nums">
          {{ counter.value ?? '—' }}
        </dd>
      </div>
    </dl>

    <UiCard
      :title="t('live.console.blind.activity_title')"
      padding="sm"
    >
      <UiEmptyState
        v-if="activity.length === 0"
        :title="t('live.console.blind.activity_empty')"
        :icon="EyeOff"
        compact
      />
      <ol
        v-else
        class="flex flex-col divide-y divide-line"
        :aria-label="t('live.console.blind.activity_title')"
        data-testid="blind-activity"
      >
        <li
          v-for="item in activity"
          :key="item.seq"
          class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-sm py-2 text-sm transition-colors duration-300 motion-reduce:transition-none"
          :class="fresh?.has(item.seq) && 'bg-primary-soft'"
          :data-improved="item.improved_best ? 'true' : 'false'"
        >
          <span class="flex min-w-0 items-center gap-2">
            <AppBrandChevron
              v-if="item.improved_best"
              :shape="direction === 'tender' ? 'down' : 'up'"
              tone="green"
              size-class="size-4"
            />
            <span
              v-else
              class="mx-1 size-2 shrink-0 rounded-full bg-fg-subtle"
              aria-hidden="true"
            />
            <span :class="item.improved_best ? 'font-semibold text-fg' : 'text-fg-muted'">
              {{ item.improved_best ? t('live.console.blind.improved') : t('live.console.blind.not_improved') }}
            </span>
          </span>
          <bdi class="text-xs text-fg-muted tabular-nums">{{ t('offers.machine_time', { time: formatMachineTime(item.accepted_at, { date: false }) ?? '—' }) }}</bdi>
        </li>
      </ol>
    </UiCard>
  </section>
</template>
