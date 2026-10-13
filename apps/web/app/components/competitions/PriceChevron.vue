<script setup lang="ts">
import type { Direction } from '~/types/api/competitions'

/**
 * The logo chevron next to a price (FEEDBACK_R1 §13.2): green and pointing the winning way for the
 * best price, red and pointing the other way for every other price. Renders nothing when the viewer
 * does not know (`isBest = null`). The label («أفضل سعر» / «ليس أفضل سعر») keeps the meaning for screen
 * readers, so colour is never the only signal. Not for start prices, own-offer history or inputs.
 */
const props = withDefaults(defineProps<{
  direction: Direction
  isBest: boolean | null | undefined
  size?: 'sm' | 'md' | 'lg'
}>(), {
  size: 'md',
})

const { t } = useI18n()
const spec = computed(() => priceChevron(props.direction, props.isBest))
const sizeClass = computed(() => ({ sm: 'size-3.5', md: 'size-4', lg: 'size-5' })[props.size])
</script>

<template>
  <AppBrandChevron
    v-if="spec"
    :shape="spec.shape"
    :tone="spec.tone"
    :size-class="sizeClass"
    :label="isBest ? t('offers.price_chevron.best') : t('offers.price_chevron.other')"
    data-testid="price-chevron"
  />
</template>
