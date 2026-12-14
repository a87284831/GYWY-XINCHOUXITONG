<template>
  <div class="ui-skeleton" role="status" aria-busy="true">
    <div
      v-for="n in rows"
      :key="n"
      class="ui-skeleton-row"
      :style="{ height: rowHeight, width: n === rows && rows > 1 ? '68%' : '100%' }"
    />
  </div>
</template>

<script setup>
defineProps({
  rows: { type: Number, default: 3 },
  rowHeight: { type: String, default: '16px' },
})
</script>

<style scoped>
.ui-skeleton {
  display: flex;
  flex-direction: column;
  gap: var(--sp-3);
  padding: var(--sp-2) 0;
}
.ui-skeleton-row {
  border-radius: var(--r-s);
  background: linear-gradient(90deg, var(--divider) 25%, var(--bg-subtle) 50%, var(--divider) 75%);
  background-size: 200% 100%;
  animation: ui-skeleton-shimmer 1.4s ease-in-out infinite;
}
@keyframes ui-skeleton-shimmer {
  0% { background-position: 200% 0; }
  100% { background-position: -200% 0; }
}
</style>
