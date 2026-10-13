<script setup lang="ts">
/**
 * W18 Q&A (SCREENS §2.4, FEEDBACK_R1 §9.3), by `viewer_role`: the issuer board (announcements, replies
 * with public or private visibility, the room's closing date) or the participant view, which invitees
 * (sent or viewed, with or without a plan) use too.
 */
const ctx = useCompetitionContext()
</script>

<template>
  <CompetitionsIssuerQaBoard v-if="ctx.viewerRole.value === 'issuer'" />
  <CompetitionsParticipantQa v-else-if="ctx.viewerRole.value === 'participant' || ctx.viewerRole.value === 'invitee'" />
</template>
