<script setup lang="ts">
import { Info, TriangleAlert, X } from '@lucide/vue'
import type { LiveSignalToast } from '~/composables/useLiveSignals'
import type { Direction } from '~/types/api/competitions'

/**
 * The in-room toast of a live signal (FEEDBACK_R1 §6.2): «عرضك الآن العرض المتصدر», «تجاوزك متنافس
 * آخر…», «تحسّن أفضل عرض» … Success uses the green logo chevron, bad news the amber warning (never red,
 * S2), a neutral note the info icon. The green chevron points the winning way of the direction. It sits at the top of the viewport while the room is open and
 * hides by itself. It is not a live region: the room announces the same text through its throttled
 * polite region, so screen readers hear it once.
 */
const props = defineProps<{ toast: LiveSignalToast | null, direction?: Direction }>()
const emit = defineEmits<{ dismiss: [] }>()
const { t } = useI18n()

const tone = computed(() => (props.toast ? LIVE_SIGNAL_FEEDBACK[props.toast.signal].tone : null))
const toneClasses = computed(() => {
  if (tone.value === 'success') return 'border-primary/40 bg-primary-soft text-primary-soft-fg'
  if (tone.value === 'warning') return 'border-warning/50 bg-warning-soft text-warning-soft-fg'
  return 'border-line bg-surface text-fg'
})
</script>

<template>
  <div
    class="pointer-events-none fixed inset-x-0 top-20 z-40 flex justify-center px-4"
    data-testid="live-signal-toast-region"
  >
    <Transition
      enter-from-class="opacity-0 -translate-y-2"
      enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
      leave-to-class="opacity-0"
      leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
    >
      <div
        v-if="toast"
        :key="toast.id"
        class="pointer-events-auto flex w-full max-w-md items-start gap-3 rounded-lg border p-4 shadow-lg"
        :class="toneClasses"
        :data-signal="toast.signal"
        data-testid="live-signal-toast"
      >
        <AppBrandChevron
          v-if="tone === 'success'"
          :shape="direction === 'auction' ? 'up' : 'down'"
          tone="green"
          size-class="size-6"
          class="mt-0.5"
        />
        <TriangleAlert
          v-else-if="tone === 'warning'"
          :size="22"
          class="mt-0.5 shrink-0 text-warning"
          aria-hidden="true"
        />
        <Info
          v-else
          :size="22"
          class="mt-0.5 shrink-0 text-info"
          aria-hidden="true"
        />
        <div class="min-w-0 flex-1">
          <p class="text-sm font-bold">
            {{ t(`live.signals.${toast.signal}`) }}
          </p>
          <p
            v-if="toast.detail"
            class="mt-0.5 text-xs opacity-80"
          >
            {{ toast.detail }}
          </p>
        </div>
        <UiIconButton
          :icon="X"
          size="sm"
          :label="t('common.actions.dismiss')"
          class="-me-1.5 -mt-1.5"
          @click="emit('dismiss')"
        />
      </div>
    </Transition>
  </div>
</template>
