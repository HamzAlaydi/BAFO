<script setup lang="ts">
import { Monitor, Moon, Sun } from '@lucide/vue'
import type { ThemePreference } from '~/composables/useTheme'
import type { ChoiceOption } from '~/types/ui'

/**
 * W28 «المظهر: فاتح / داكن / حسب النظام» (FEEDBACK_R1 §13.4, D-R1-12): a per-device preference kept in
 * the `bafo_theme` cookie, applied at once and before the first paint on the next visit. "System"
 * follows the device's light or dark setting.
 */
const { t } = useI18n()
const { preference, setPreference, darkModeAvailable } = useTheme()

const options = computed<ChoiceOption<ThemePreference>[]>(() => [
  { value: 'light', label: t('common.theme.light'), icon: Sun },
  { value: 'dark', label: t('common.theme.dark'), icon: Moon },
  { value: 'system', label: t('common.theme.system'), icon: Monitor },
])

const model = computed<ThemePreference | null>({
  get: () => preference.value,
  set: value => value && setPreference(value),
})
</script>

<template>
  <UiCard
    v-if="darkModeAvailable"
    :title="t('profile.appearance.title')"
    :description="t('profile.appearance.description')"
    data-testid="appearance-card"
  >
    <UiSegmented
      v-model="model"
      :options="options"
      :label="t('common.theme.label')"
      name="appearance"
    />
  </UiCard>
</template>
