<script setup lang="ts">
import { Volume2, VolumeX } from '@lucide/vue'

/**
 * «الأصوات والاهتزاز» (FEEDBACK_R1 §6.2): one switch per device in the live room and console header,
 * a 44 px target with the speaker icon. `aria-pressed` carries the state; the label never changes,
 * so screen readers hear "Sounds and vibration, pressed / not pressed".
 */
defineProps<{ enabled: boolean }>()
const emit = defineEmits<{ toggle: [] }>()
const { t } = useI18n()
</script>

<template>
  <button
    type="button"
    class="inline-flex min-h-11 min-w-11 items-center justify-center gap-2 rounded-md border border-line bg-surface px-3 text-sm font-semibold text-fg shadow-xs transition-colors hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
    :aria-pressed="enabled ? 'true' : 'false'"
    :title="enabled ? t('live.feedback.on_hint') : t('live.feedback.off_hint')"
    data-testid="live-feedback-toggle"
    @click="emit('toggle')"
  >
    <component
      :is="enabled ? Volume2 : VolumeX"
      :size="20"
      :class="enabled ? 'text-brand' : 'text-fg-muted'"
      aria-hidden="true"
    />
    <span class="hidden sm:inline">{{ t('live.feedback.label') }}</span>
    <span class="sr-only sm:hidden">{{ t('live.feedback.label') }}</span>
  </button>
</template>
