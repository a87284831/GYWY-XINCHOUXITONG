<template>
  <div class="pd">
    <div class="pd-title">人员信息</div>
    <div class="pd-grid">
      <div class="pd-item"><span>部门</span><b>{{ row.department || '—' }}</b></div>
      <div class="pd-item"><span>职位</span><b>{{ row.position || '—' }}</b></div>
      <div class="pd-item"><span>入职日期</span><b>{{ row.hire_date || '—' }}</b></div>
      <div class="pd-item"><span>固定月薪</span><b>{{ m(row.fixed) }}</b></div>
      <div class="pd-item"><span>基本工资(标准)</span><b>{{ m(row.base) }}</b></div>
    </div>

    <div class="pd-title">考勤</div>
    <div class="pd-grid">
      <div class="pd-item"><span>应出勤</span><b>{{ num(row.req_att) }}</b></div>
      <div class="pd-item"><span>实际出勤</span><b>{{ num(row.act_att) }}</b></div>
      <div class="pd-item"><span>绩效计薪</span><b>{{ num(row.perf_att) }}</b></div>
      <div class="pd-item"><span>绩效系数</span><b>{{ num(row.coef) }}</b></div>
      <div class="pd-item"><span>病假天数</span><b>{{ num(row.sick_days) }}</b></div>
    </div>

    <div class="pd-title">薪资构成</div>
    <div class="pd-grid">
      <div class="pd-item"><span>基本工资(折算)</span><b>{{ m(row.base_pay) }}</b></div>
      <div class="pd-item"><span>绩效工资</span><b>{{ m(row.perf_pay) }}</b></div>
      <div class="pd-item"><span>病假工资</span><b>{{ m(row.sick_pay) }}</b></div>
      <div class="pd-item"><span>夜班/话费</span><b>{{ m(row.night) }}</b></div>
      <div class="pd-item"><span>餐补</span><b>{{ m(row.meal) }}</b></div>
      <div class="pd-item"><span>其他补贴</span><b>{{ m(row.title_sub) }}</b></div>
      <div class="pd-item"><span>奖励</span><b>{{ m(row.reward) }}</b></div>
      <div class="pd-item"><span>补发工资</span><b>{{ m(row.backpay) }}</b></div>
      <div class="pd-item"><span>已发福利</span><b>{{ m(row.welfare) }}</b></div>
    </div>

    <div class="pd-title">扣款与个税</div>
    <div class="pd-grid">
      <div class="pd-item"><span>扣罚</span><b>{{ m(row.punish) }}</b></div>
      <div class="pd-item"><span>迟早扣</span><b>{{ m(row.late_d) }}</b></div>
      <div class="pd-item"><span>缺卡扣</span><b>{{ m(row.miss_d) }}</b></div>
      <div class="pd-item"><span>其他扣</span><b>{{ m(row.other_d) }}</b></div>
      <div class="pd-item"><span>工装扣</span><b>{{ m(row.uniform_d) }}</b></div>
      <div class="pd-item"><span>社保合计</span><b>{{ m(row.soc_total) }}</b></div>
      <div class="pd-item"><span>附加扣除</span><b>{{ m(row.spec_total) }}</b></div>
      <div class="pd-item"><span>本月个税</span><b>{{ m(row.actual_tax) }}</b></div>
      <div class="pd-item"><span>个税补差</span><b>{{ m(row.tax_diff) }}</b></div>
    </div>

    <div class="pd-title">汇总</div>
    <div class="pd-grid">
      <div class="pd-item"><span>应发合计</span><b>{{ m(row.gross) }}</b></div>
      <div class="pd-item"><span>实发工资</span><b class="pd-net">{{ m(row.net) }}</b></div>
    </div>
  </div>
</template>

<script setup>
import { money } from '@/utils/format'

defineProps({ row: { type: Object, required: true } })

/** 金额：0/空显示浅灰破折号，与主表口径一致 */
function m(v) {
  const n = Number(v) || 0
  return n === 0 ? '—' : money(n)
}
/** 数值（天数/系数）：0 也照常显示，不做破折号处理 */
function num(v) {
  return v === null || v === undefined || v === '' ? '—' : v
}
</script>

<style scoped>
.pd { display: grid; grid-template-columns: repeat(5, 1fr); gap: 0 26px; }
.pd-title {
  grid-column: 1 / -1; display: flex; align-items: center; gap: 8px;
  font-size: 11px; font-weight: 700; color: var(--brand-700); letter-spacing: .05em;
  margin: 10px 0 5px;
}
.pd-title:first-child { margin-top: 0; }
.pd-title::after { content: ""; flex: 1; height: 1px; background: var(--divider); }
.pd-grid { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(5, 1fr); gap: 6px 26px; }
.pd-item {
  display: flex; justify-content: space-between; align-items: baseline; gap: 10px;
  font-size: 12px; color: var(--text-3); border-bottom: 1px dashed var(--divider); padding-bottom: 3px;
}
.pd-item b { font-weight: 600; color: var(--text-1); font-variant-numeric: tabular-nums; white-space: nowrap; }
.pd-item b.pd-net { color: var(--brand-700); font-weight: 700; }
@media (max-width: 1100px) {
  .pd, .pd-grid { grid-template-columns: repeat(3, 1fr); }
}
</style>
