<template>
  <div class="alt-wrap" :class="{ compact }">
    <table class="tb alt-table">
      <thead>
        <tr>
          <th v-if="showMonth" class="c-month">月份</th>
          <th class="c-time">时间</th>
          <th v-if="showOperator" class="c-op">操作人</th>
          <th v-if="showProject" class="c-proj">项目</th>
          <th class="c-name">姓名</th>
          <th>调整内容</th>
          <th class="c-net">调整前 → 调整后实发</th>
          <th class="c-reason">原因</th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="loading">
          <td :colspan="colspan" class="alt-empty">加载中…</td>
        </tr>
        <tr v-else-if="!items.length">
          <td :colspan="colspan" class="alt-empty">{{ emptyText }}</td>
        </tr>
        <tr v-for="it in items" v-else :key="it.id">
          <td v-if="showMonth" class="c-month">{{ it.ym }}</td>
          <td class="c-time">
            <span class="alt-date">{{ it.date }}</span>
            <span class="alt-clock">{{ it.clock }}</span>
          </td>
          <td v-if="showOperator" class="c-op">{{ it.operator || '—' }}</td>
          <td v-if="showProject" class="c-proj" :title="it.project">{{ it.project || '—' }}</td>
          <td class="c-name">{{ it.staff_name || '—' }}</td>
          <td class="c-change">
            <div class="alt-chips">
              <span v-for="(c, i) in it.changesView" :key="i" class="alt-chip">
                <span class="k">{{ c.label }}</span>
                <span class="old">{{ c.old }}</span>
                <span class="ar">→</span>
                <span class="new">{{ c.new }}</span>
              </span>
              <span v-if="!it.changesView.length" class="alt-muted">—</span>
            </div>
          </td>
          <td class="c-net">
            <div class="alt-net">
              <template v-if="it.net.before !== null && it.net.after !== null">
                <span class="before">{{ money(it.net.before) }}</span>
                <span class="ar">→</span>
                <b class="after">{{ money(it.net.after) }}</b>
                <span v-if="it.net.delta !== null" class="delta" :class="it.net.dir">{{ signed(it.net.delta) }}</span>
              </template>
              <template v-else-if="it.net.after !== null">
                <span class="before na" title="旧日志未记录调整前实发">—</span>
                <span class="ar">→</span>
                <b class="after">{{ money(it.net.after) }}</b>
              </template>
              <span v-else class="alt-muted">—</span>
            </div>
          </td>
          <td class="c-reason" :title="it.reason || ''">{{ it.reason || '—' }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { money } from '@/utils/format'
import { formatLogTime, logChangeItems, logNetCompare } from './payrollLogic'

const props = defineProps({
  logs: { type: Array, default: () => [] },
  showMonth: { type: Boolean, default: false },
  showOperator: { type: Boolean, default: true },
  showProject: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
  emptyText: { type: String, default: '暂无微调记录' },
})

const colspan = computed(() => 5 + (props.showMonth ? 1 : 0) + (props.showOperator ? 1 : 0) + (props.showProject ? 1 : 0))

const items = computed(() => (props.logs || []).map((l) => {
  const ts = formatLogTime(l.created_at)
  const [date, clock] = ts ? ts.split(' ') : ['', '']
  return {
    ...l,
    date: date || '—',
    clock: clock || '',
    changesView: logChangeItems(l.changes),
    net: logNetCompare(l.row_before, l.row_after),
  }
}))

function signed(d) {
  if (d === null || d === undefined) return ''
  if (d === 0) return '0.00'
  return (d > 0 ? '+' : '-') + money(Math.abs(d))
}
</script>

<style scoped>
.alt-wrap {
  border: 1px solid var(--border);
  border-radius: var(--r-m);
  overflow: auto;
  background: var(--bg-card);
}
.alt-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 12px;
}
.alt-table thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: var(--bg-subtle);
  color: var(--text-3);
  font-size: 11.5px;
  font-weight: 600;
  white-space: nowrap;
  padding: 7px 10px;
  border: none;
  border-bottom: 1px solid var(--border);
  text-align: left;
}
.alt-table tbody tr { cursor: default; }
.alt-table tbody td {
  padding: 8px 10px;
  border: none;
  border-bottom: 1px solid var(--divider);
  vertical-align: middle;
  color: var(--text-2);
  background: transparent;
  white-space: normal;
}
.alt-table tbody tr:last-child td {
  border-bottom: none;
}
.alt-table tbody tr:hover td {
  background: var(--bg-subtle);
}
.alt-empty {
  text-align: center;
  color: var(--text-3);
  padding: 18px 10px !important;
}
.c-month { white-space: nowrap; color: var(--text-3); font-variant-numeric: tabular-nums; }
.c-time { white-space: nowrap; }
.alt-date { display: block; font-size: 11px; color: var(--text-3); line-height: 1.3; font-variant-numeric: tabular-nums; }
.alt-clock { display: block; font-size: 12.5px; font-weight: 600; color: var(--text-1); line-height: 1.3; font-variant-numeric: tabular-nums; }
.c-op { white-space: nowrap; }
.c-proj { max-width: 120px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.c-name { white-space: nowrap; font-weight: 600; color: var(--text-1); }
.c-reason { max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--text-3); }

/* 调整内容：字段胶囊 旧 → 新 */
.alt-chips { display: flex; flex-wrap: wrap; gap: 4px 6px; }
.alt-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 1px 7px;
  border-radius: 999px;
  background: var(--bg-subtle);
  border: 1px solid var(--divider);
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
  line-height: 1.65;
}
.alt-chip .k { color: var(--text-3); }
.alt-chip .old { color: var(--text-3); text-decoration: line-through; }
.alt-chip .ar { color: var(--text-4); font-size: 10px; }
.alt-chip .new { color: var(--brand-700); font-weight: 600; }

/* 调整前 → 调整后实发：对比与涨跌 */
.alt-net {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.alt-net .before { color: var(--text-3); }
.alt-net .before.na { color: var(--text-4); }
.alt-net .ar { color: var(--text-4); font-size: 10px; }
.alt-net .after { color: var(--text-1); font-size: 13px; font-weight: 700; }
.alt-net .delta {
  font-size: 11px;
  font-weight: 600;
  padding: 0 5px;
  border-radius: 999px;
  line-height: 1.6;
}
.alt-net .delta.up { color: var(--success-text); background: var(--success-bg); }
.alt-net .delta.down { color: var(--danger-text); background: var(--danger-bg); }
.alt-net .delta.flat { color: var(--text-3); background: var(--bg-subtle); }
.alt-muted { color: var(--text-4); }

/* 弹窗内紧凑模式 */
.compact .alt-table { font-size: 11.5px; }
.compact .alt-table thead th { padding: 6px 8px; font-size: 11px; }
.compact .alt-table tbody td { padding: 6px 8px; }
.compact .alt-clock { font-size: 12px; }
.compact .alt-chip { padding: 0 6px; line-height: 1.6; }
.compact .alt-net .after { font-size: 12px; }
.compact .c-reason { max-width: 130px; }
.compact .c-proj { max-width: 90px; }
</style>
