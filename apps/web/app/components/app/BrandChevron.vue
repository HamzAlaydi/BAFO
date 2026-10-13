<script setup lang="ts">
/**
 * One chevron of the BAFO mark (icon_master.svg) used as a signal (FEEDBACK_R1 §13.1): the down
 * chevron is the heavier one (stroke 32/200), the up chevron the lighter one (22/200), each centred
 * in its own `0 0 200 200` box. Green is brand green (green-bright on dark), red the brand red (red-300
 * on dark). Never mirrored in RTL: the shape carries the meaning, so it must not flip.
 */
const props = withDefaults(defineProps<{
  shape: 'down' | 'up'
  tone: 'green' | 'red'
  /** Tailwind size classes, e.g. `size-4`. */
  sizeClass?: string
  /** Accessible name; decorative when omitted. */
  label?: string
}>(), {
  sizeClass: 'size-4',
})

const geometry = computed(() => (props.shape === 'down'
  ? { points: '45,55 100,145 155,55', width: 32 }
  : { points: '55,130 100,70 145,130', width: 22 }))
</script>

<template>
  <svg
    viewBox="0 0 200 200"
    :class="[sizeClass, tone === 'green' ? 'stroke-chevron-green' : 'stroke-chevron-red']"
    class="shrink-0"
    :role="label ? 'img' : undefined"
    :aria-label="label"
    :aria-hidden="label ? undefined : 'true'"
    focusable="false"
    :data-shape="shape"
    :data-tone="tone"
  >
    <polyline
      :points="geometry.points"
      fill="none"
      :stroke-width="geometry.width"
      stroke-linecap="round"
      stroke-linejoin="round"
    />
  </svg>
</template>
