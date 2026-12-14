<template>
  <div class="ui-empty-state">
    <div v-if="icon" class="ui-empty-icon">
      <Icon :name="icon" :size="32" />
    </div>
    <div class="ui-empty-title">{{ title }}</div>
    <div v-if="description" class="ui-empty-desc">{{ description }}</div>
    <div v-if="$slots.default" class="ui-empty-action">
      <slot />
    </div>
  </div>
</template>

<script setup>
import Icon from './Icon.vue'

defineProps({
  icon: { type: String, default: '' },
  title: { type: String, default: '暂无数据' },
  description: { type: String, default: '' },
})
</script>

<style scoped>
.ui-empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: var(--sp-8) var(--sp-4);
  text-align: center;
  color: var(--text-3);
}
.ui-empty-icon {
  margin-bottom: var(--sp-3);
  color: var(--text-4);
}
.ui-empty-title {
  font-size: var(--fs-l);
  font-weight: 500;
  color: var(--text-2);
}
.ui-empty-desc {
  margin-top: var(--sp-1);
  font-size: var(--fs-s);
  color: var(--text-3);
}
.ui-empty-action {
  margin-top: var(--sp-4);
}
</style>
