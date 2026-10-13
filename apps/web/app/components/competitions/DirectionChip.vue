<script setup lang="ts">
import type { Direction } from '~/types/api/competitions'

/**
 * Direction chip (SCREENS S2 as amended by FEEDBACK_R1 §13.1): the logo chevron in brand colour plus
 * the noun and the winning rule. Tender: green down chevron + «مناقصة · الأقل سعراً يفوز»; auction: red
 * up chevron + «مزايدة · الأعلى سعراً يفوز». Red is allowed for this brand chevron. The neutral
 * container stays, the text is never dropped, and the chevron is never mirrored in RTL.
 */
const props = withDefaults(defineProps<{
  direction: Direction
  /** Show the winning rule after the noun (default true). */
  withRule?: boolean
  size?: 'sm' | 'md'
}>(), {
  withRule: true,
  size: 'md',
})

const { t } = useI18n()
const glyph = computed(() => directionChevron(props.direction))
</script>

<template>
  <span
    class="inline-flex max-w-full items-center gap-1.5 rounded-full bg-neutral-soft font-semibold whitespace-nowrap text-neutral-soft-fg"
    :class="size === 'sm' ? 'h-6 px-2 text-xs' : 'h-7 px-2.5 text-[0.8125rem]'"
    :data-direction="direction"
  >
    <AppBrandChevron
      :shape="glyph.shape"
      :tone="glyph.tone"
      :size-class="size === 'sm' ? 'size-3.5' : 'size-4'"
    />
    <span class="truncate">
      {{ t(`competitions.direction.${direction}`) }}<template v-if="withRule"> · {{ t(`competitions.direction.rule.${direction}`) }}</template>
    </span>
  </span>
</template>
