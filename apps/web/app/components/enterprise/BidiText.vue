<script setup lang="ts">
import { h } from 'vue'
import { bidiSegments } from '~/utils/enterprise-assistant'

/**
 * Text with its left-to-right runs (e-mails, phone numbers, amounts) isolated in `<bdi>`, so they
 * read correctly inside Arabic sentences. Rendered without extra whitespace (the bubble keeps
 * `white-space: pre-line`).
 */
const props = defineProps<{ text: string }>()

const render = () => bidiSegments(props.text).map(part => (part.isolate ? h('bdi', part.text) : part.text))
</script>

<template>
  <render />
</template>
