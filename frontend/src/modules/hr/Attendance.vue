<template>
  <div>
    <div class="card">
      <h3>考勤上传</h3>
      <div class="row">
        <label class="fld">核算月份 <input type="month" v-model="ui.month" @change="onMonthChange" /></label>
        <span v-if="isProj" class="tag blue">本项目：{{ auth.user.project }}</span>
        <label v-else class="fld">项目 <select v-model="attProj">
          <option v-for="p in auth.projects" :key="p">{{ p }}</option>
          <option v-for="g in VIRTUAL_ATT_GROUPS" :key="g.value" :value="g.value">{{ g.label }}（跨项目汇总）</option>
        </select></label>
      </div>
      <div v-if="showSymbolWarn" class="msg" style="display:flex;align-items:center;gap:10px;background:#fffbeb;border:1px solid #fde68a;color:#b45309;margin-bottom:8px">
        <span style="flex:1">本月考勤有 {{ symbolWarnCount }} 个符号当前符号库识别不了，这些日期已按不计勤处理，工资可能偏低；请到「设置 → 考勤符号」补录后重新上传。</span>
        <button type="button" title="关闭提示" @click="warnClosed = true" style="border:none;background:transparent;color:#b45309;font-size:16px;line-height:1;cursor:pointer;padding:0 4px">×</button>
      </div>
      <div class="row">
        <button class="btn" @click="attTemplate">① 下载本月考勤模板</button>
        <input ref="fileEl" type="file" accept=".xlsx,.xls" style="display:none" @change="attUpload" />
        <button class="btn primary" @click="fileEl && fileEl.click()">② 上传考勤表</button>
        <button class="btn" :disabled="!!blockReason('view')" :title="blockReason('view') || '查看本项目本月已上传的考勤'" @click="attView">查看已上传数据</button>
        <button class="btn" :disabled="!!blockReason('lock')" :title="blockReason('lock') || (attLocked ? '解除最终版本锁定' : '锁定为本月最终考勤，锁定后不能重传或删除')" @click="attLock">{{ attLocked ? '🔓 解锁考勤' : '🔒 锁定考勤' }}</button>
        <button v-if="isAdmin" class="btn" :disabled="!hasAnyAtt" :title="allLocked ? '一键解锁本月所有项目的考勤（工资已归档的项目跳过）' : '一键锁定本月所有已上传考勤的项目为最终版本'" @click="attLockAll">{{ allLocked ? '🔓 一键解锁全部项目' : '🔒 一键锁定全部项目' }}</button>
        <button class="btn success" :disabled="!!blockReason('export')" :title="blockReason('export') || '导出本项目本月考勤 Excel'" @click="attExport">导出考勤</button>
        <button class="btn danger sm" :disabled="!!blockReason('delete') || (!isVirtual && !curStatus.has_data)" :title="deleteBtnTitle" @click="attDelete">{{ deleteBtnText }}</button>
      </div>
      <ResultNotice v-if="attNotice" :notice="attNotice">
        <template #actions>
          <button v-if="attNotice.actions?.confirm" class="btn success" data-act="confirm-upload">③ 确认上传</button>
          <button v-if="attNotice.actions?.force" class="btn warn" data-act="force-upload">仍然上传（统计列与格子不一致）</button>
          <button v-if="attNotice.actions?.cancel" class="btn" data-act="cancel-upload">取消</button>
        </template>
      </ResultNotice>
      <div v-if="isVirtual" class="hint">跨项目汇总表：列出全公司{{ projLabel }}（与当月工资核算同口径，管理人员不含物业总部），<b>下载时自动带出各项目已上传的考勤</b>，可直接查看或修改后回传（回传按人合并，只更新该类人员，块内其他人员数据保留）；查看 / 导出 / 删除 在当月已有该类人员考勤数据时可直接操作（无数据月份置灰），删除将把各项目考勤块中该类人员的行剔除（其他人员数据保留，某项目块删空则整块删除）；锁定 请选择具体项目（超级管理员可用「一键锁定全部项目」）。</div>
      <div v-else class="hint">流程：先下载模板→项目人力按符号填写→上传。上传校验：姓名必须在本项目人员档案中；符号必须在符号库内（超管可在"考勤符号库设置"维护）；同月重复上传为<b>整表覆盖</b>——新表完全替换旧数据，旧表有而新表没有的人员会被移除；也可先用"删除本项目本月考勤"整块清空后再传。同一天缺卡/迟到/早退多次时，可在当天格子里重复填写该符号（如「□□」= 缺卡 2 次、「迟迟」= 迟到 2 次），模板公式、预览与核算按实际次数累计。</div>
    </div>
    <div class="card">
      <h3>考勤管理（在线查看 / 修改）</h3>
      <div v-if="viewErr" class="msg err">{{ viewErr }}</div>
      <EmptyState v-else-if="!viewLoaded" icon="clipboard" title="尚未查看考勤" :description="isVirtual ? '点击「查看已上传数据」查看全公司' + projLabel + '的考勤。' : (curStatus.has_data ? '选择项目后点击「查看已上传数据」。' : projLabel + ' ' + ui.month + ' 尚未上传考勤数据，请先下载模板填写并上传。')" />
      <EmptyState v-else-if="!names.length" icon="clipboard" title="暂无考勤数据" :description="projLabel + ' ' + ui.month + ' 暂无考勤数据。'" />
      <template v-else>
        <div class="row" style="margin-bottom:8px">
          <span class="tag blue">{{ projLabel }} {{ ui.month }}</span>
          <span class="tag green">{{ names.length }} 人</span>
          <span class="tag gray">上传：{{ view.meta.uploaded_by || '' }} {{ view.meta.uploaded_at || '' }}</span>
          <span v-if="view.locked" class="tag" style="background:#fef2f2;color:#dc2626;border-color:#fecaca"><Icon name="lock" /> 已锁定</span>
          <span v-else class="tag">未锁定</span>
        </div>
        <div v-if="view.edit_block_reason" class="hint" style="margin-bottom:8px;color:#b45309">{{ view.edit_block_reason }}（当前为只读）</div>
        <div v-if="canEdit" class="row" style="margin-bottom:8px">
          <button class="btn primary" :disabled="!dirtyCount || saving" @click="attSave">{{ saving ? '保存中…' : ('保存修改' + (dirtyCount ? '（' + dirtyCount + ' 行）' : '')) }}</button>
          <button class="btn" :disabled="!dirtyCount || saving" @click="cancelEdit">取消修改</button>
          <span v-if="dirtyCount" class="hint" style="color:#b45309">有 {{ dirtyCount }} 行未保存；保存后实际出勤、各假别/缺卡/迟到早退与迟早/缺卡扣款自动重算</span>
          <span v-if="unknownCellCount" class="hint" style="color:#dc2626">有 {{ unknownCellCount }} 个格子符号无法识别，请修正后再保存</span>
        </div>
        <div v-if="unknownCells.length" class="msg err" style="margin-bottom:8px;display:block">
          <div style="margin-bottom:4px"><b>以下格子符号当前符号库识别不了（按不计勤处理，会导致出勤与扣款偏少）：</b>
            <span v-if="unknownCells.length > 20">共 {{ unknownCells.length }} 处，仅列出前 20 处</span></div>
          <div class="bad-list">
            <span v-for="(c, i) in unknownCells.slice(0, 20)" :key="i" class="bad-chip" @click="focusBadCell(c)">
              {{ c.key }} 第{{ c.day }}日「{{ c.symbol }}」
            </span>
          </div>
          <div class="hint" style="margin-top:4px">点击上面的条目可定位到对应人员与日期格子；修改后自动重新统计。</div>
        </div>
        <datalist id="att-sym-list">
          <option v-for="s in (view.symbols || [])" :key="s.symbol" :value="s.symbol">{{ s.name }}</option>
        </datalist>
        <div class="table-wrap">
          <table class="tb att-edit">
            <thead><tr>
              <th class="sticky-col" :style="stickyStyle('idx')">序号</th>
              <th v-if="isVirtual" class="sticky-col" :style="stickyStyle('project')">项目</th>
              <th class="sticky-col" :style="stickyStyle('dept')">部门</th>
              <th class="sticky-col" :style="stickyStyle('position')">岗位</th>
              <th class="sticky-col last-sticky" :style="stickyStyle('name')">姓名</th>
              <th>员工状态</th><th>入职日期</th>
              <th v-for="d in daysInMonth" :key="d" class="day-col">{{ d }}<div class="wk">{{ weekdayOf(d) }}</div></th>
              <th>应出勤(手填)</th><th>实际出勤(天)</th><th>月度绩效系数</th><th>是否满勤</th>
              <th>事假(天)</th><th>病假(天)</th><th>产假(天)</th><th>带薪假(天)</th><th>缺卡(次)</th><th>旷工(天)</th><th>迟到(次)</th><th>早退(次)</th>
              <th>迟早扣款</th><th>缺卡扣款</th>
              <th v-for="m in MONEY_COLS" :key="m.key">{{ m.label }}</th>
              <th v-for="cf in (view.custom_fields || [])" :key="cf">{{ cf }}</th>
              <th>备注</th>
            </tr></thead>
            <tbody>
              <tr v-for="(key, rowIdx) in names" :key="key" :class="{ 'att-hl': hlName === key }">
                <td class="sticky-col" :style="stickyStyle('idx')">{{ rowIdx + 1 }}</td>
                <td v-if="isVirtual" class="sticky-col" :style="stickyStyle('project')">{{ (editRows[key] || {}).project || '-' }}</td>
                <td class="sticky-col" :style="stickyStyle('dept')">{{ (view.depts || {})[key] || '-' }}</td>
                <td class="sticky-col" :style="stickyStyle('position')">{{ view.rows[key].position || '-' }}</td>
                <td class="sticky-col last-sticky" :style="stickyStyle('name')" @click="hlName = hlName === key ? '' : key">{{ key }}</td>
                <td>{{ view.rows[key].status || '-' }}</td>
                <td>{{ (view.hire_dates || {})[key] || '-' }}</td>
                <td v-for="d in daysInMonth" :key="d" class="day-cell">
                  <input v-if="editableRow(key)" class="cell-in day-in" :class="{ 'cell-bad': isBadCell(key, d - 1) }"
                    :data-bad-cell="isBadCell(key, d - 1) ? key + '|' + (d - 1) : null"
                    :value="(editRows[key] || {}).days?.[d - 1] || ''"
                    :list="'att-sym-list'" maxlength="6" @input="onDayInput(key, d - 1, $event.target.value)" />
                  <span v-else :class="{ 'cell-bad': isBadCell(key, d - 1) }" :data-bad-cell="isBadCell(key, d - 1) ? key + '|' + (d - 1) : null">{{ (editRows[key] || {}).days?.[d - 1] || '' }}</span>
                </td>
                <td class="num">
                  <input v-if="editableRow(key)" type="number" min="0" step="0.5" class="cell-in num-in" :value="numInput((editRows[key] || {}).req_attend)" @input="onFieldInput(key, 'req_attend', $event.target.value)" />
                  <span v-else>{{ dashNum((editRows[key] || {}).req_attend) }}</span>
                </td>
                <td class="num">{{ dashNum(statsOf(key).act_attend) }}</td>
                <td class="num">
                  <input v-if="editableRow(key)" type="number" min="0" step="0.01" class="cell-in num-in" :value="numInput((editRows[key] || {}).coef)" @input="onFieldInput(key, 'coef', $event.target.value)" />
                  <span v-else>{{ dashNum((editRows[key] || {}).coef) }}</span>
                </td>
                <td class="num">{{ fullAttendText(key) }}</td>
                <td class="num">{{ dashNum(statsOf(key).personal) }}</td>
                <td class="num">{{ dashNum(statsOf(key).sick) }}</td>
                <td class="num">{{ dashNum(statsOf(key).maternity) }}</td>
                <td class="num">{{ dashNum(statsOf(key).paid) }}</td>
                <td class="num">{{ dashNum(statsOf(key).miss) }}</td>
                <td class="num">{{ dashNum(statsOf(key).absent) }}</td>
                <td class="num">{{ dashNum(statsOf(key).late) }}</td>
                <td class="num">{{ dashNum(statsOf(key).early) }}</td>
                <td class="num">{{ dashMoney(statsOf(key).late_deduct) }}</td>
                <td class="num">{{ dashMoney(statsOf(key).miss_deduct) }}</td>
                <td v-for="m in MONEY_COLS" :key="m.key" class="num">
                  <input v-if="editableRow(key)" type="number" min="0" step="0.01" class="cell-in num-in" :value="numInput((editRows[key] || {})[m.key])" @input="onFieldInput(key, m.key, $event.target.value)" />
                  <span v-else>{{ dashMoney((editRows[key] || {})[m.key]) }}</span>
                </td>
                <td v-for="cf in (view.custom_fields || [])" :key="cf" class="num">
                  <input v-if="editableRow(key)" type="number" step="0.01" class="cell-in num-in" :value="numInput((editRows[key] || {})['cf_' + cf])" @input="onFieldInput(key, 'cf_' + cf, $event.target.value)" />
                  <span v-else>{{ dashMoney((editRows[key] || {})['cf_' + cf]) }}</span>
                </td>
                <td>
                  <input v-if="editableRow(key)" class="cell-in remark-in" :value="(editRows[key] || {}).remark || ''" @input="onFieldInput(key, 'remark', $event.target.value)" />
                  <span v-else>{{ (editRows[key] || {}).remark || '' }}</span>
                </td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="total-row">
                <td class="sticky-col" :style="stickyStyle('idx')"></td>
                <td v-if="isVirtual" class="sticky-col" :style="stickyStyle('project')"></td>
                <td class="sticky-col" :style="stickyStyle('dept')"></td>
                <td class="sticky-col" :style="stickyStyle('position')"></td>
                <td class="sticky-col last-sticky" :style="stickyStyle('name')">合计</td>
                <td></td><td></td>
                <td v-for="d in daysInMonth" :key="d"></td>
                <td class="num">{{ dashNum(totals.req) }}</td>
                <td class="num">{{ dashNum(totals.act) }}</td>
                <td class="num">{{ totals.coefCount ? (totals.coefSum / totals.coefCount).toFixed(2) : '—' }}</td>
                <td></td>
                <td class="num">{{ dashNum(totals.personal) }}</td>
                <td class="num">{{ dashNum(totals.sick) }}</td>
                <td class="num">{{ dashNum(totals.maternity) }}</td>
                <td class="num">{{ dashNum(totals.paid) }}</td>
                <td class="num">{{ dashNum(totals.miss) }}</td>
                <td class="num">{{ dashNum(totals.absent) }}</td>
                <td class="num">{{ dashNum(totals.late) }}</td>
                <td class="num">{{ dashNum(totals.early) }}</td>
                <td class="num">{{ dashMoney(totals.late_deduct) }}</td>
                <td class="num">{{ dashMoney(totals.miss_deduct) }}</td>
                <td v-for="m in MONEY_COLS" :key="m.key" class="num">{{ dashMoney(totals.money[m.key]) }}</td>
                <td v-for="cf in (view.custom_fields || [])" :key="cf" class="num">{{ dashMoney(totals.cf['cf_' + cf]) }}</td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>
    </div>
    <AttendanceAttachments v-if="!isVirtual" :ym="ui.month" :project="curProj" :reload-key="attReload" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { api, download } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { money } from '@/utils/format'
import { toast } from '@/utils/toast'
import { VIRTUAL_ATT_GROUPS, isVirtualAttGroup, attProjectLabel, attBlockedAction, normalizeAttendanceStatus, pickAttendanceStatus, allProjectsLocked } from './attendanceGroups'
import { buildAttendanceErrorNotice, buildAttendancePreviewNotice, buildAttendanceBusyNotice } from './attendanceNotice'
import ResultNotice from './ResultNotice.vue'
import AttendanceAttachments from './AttendanceAttachments.vue'
import Icon from '@/components/Icon.vue'
import EmptyState from '@/components/EmptyState.vue'

const MONEY_COLS = [
  { key: 'reward', label: '月度奖励' }, { key: 'welfare', label: '已发福利/奖励' }, { key: 'backpay', label: '补发工资' },
  { key: 'meal_sub', label: '餐补' }, { key: 'night_sub', label: '夜班/话费补贴' }, { key: 'title_sub', label: '职称/证书补贴' },
  { key: 'punish', label: '月度扣罚' }, { key: 'other_deduct', label: '其他扣款' }, { key: 'uniform_deduct', label: '工装扣款' },
  { key: 'pen', label: '养老保险' }, { key: 'med', label: '医疗保险' }, { key: 'une', label: '失业保险' },
  { key: 'house', label: '住房公积金' }, { key: 'big', label: '大病' },
]
const CAT_KEYS = { 事假: 'personal', 病假: 'sick', 产假: 'maternity', 年假调休: 'paid', 缺卡: 'miss', 旷工: 'absent', 迟到: 'late', 早退: 'early' }
const SYM_ALIAS = { '∨': '√', V: '√', v: '√', '✓': '√', '✔': '√' }
// 横向滚动时冻结到姓名列：基础信息列固定宽度，左侧偏移按列顺序累加（虚拟组多一列「项目」）
const STICKY_W = { idx: 44, project: 92, dept: 96, position: 96, name: 84 }

const auth = useAuthStore()
const ui = useUiStore()

// 项目账号判定必须按数据范围 scope，而不是角色标识：自定义项目角色（如「薪酬项目账号」
// custom_xxx）的 role 不是 'project'，按 role 判断会认不出来，导致考勤页对项目账号
// 显示出「项目」下拉和「管理人员/案场人员（跨项目汇总）」等本不该有的选项。
const isProj = computed(() => !!(auth.user && auth.user.scope === 'project'))
const isAdmin = computed(() => auth.user && auth.user.role === 'admin')
const curProj = computed(() => (isProj.value ? auth.user.project : attProj.value))
const isVirtual = computed(() => isVirtualAttGroup(curProj.value))
const projLabel = computed(() => attProjectLabel(curProj.value))
function stickyLeft(kind) {
  const order = isVirtual.value ? ['idx', 'project', 'dept', 'position', 'name'] : ['idx', 'dept', 'position', 'name']
  let x = 0
  for (const k of order) {
    if (k === kind) return x
    x += STICKY_W[k]
  }
  return 0
}
function stickyStyle(kind) {
  const w = STICKY_W[kind] + 'px'
  return { left: stickyLeft(kind) + 'px', width: w, minWidth: w, maxWidth: w }
}

const attProj = ref(auth.projects[0] || '')
const fileEl = ref(null)
const attNotice = ref(null)
const pendingFile = ref(null)
// 统计列与格子数不一致时的显式覆盖开关：默认拒绝，用户点"仍然上传"后才带 force_stats
const forceStats = ref(false)
const view = ref({ rows: {}, stats: {}, meta: {}, depts: {} })
const viewLoaded = ref(false)
const viewErr = ref('')
const attLocked = ref(false)
const attReload = ref(0)
const hlName = ref('')
const statusList = ref(null)
const symbolWarnings = ref([])
const warnClosed = ref(false)
const symbolWarnCount = computed(() => symbolWarnings.value.reduce((n, w) => n + (Number(w.count) || 1), 0))
const showSymbolWarn = computed(() => symbolWarnCount.value > 0 && !warnClosed.value)

// ===== 在线编辑状态 =====
const editRows = ref({})
const dirtyKeys = ref({})
const saving = ref(false)
const dirtyCount = computed(() => Object.values(dirtyKeys.value).filter(Boolean).length)
const daysInMonth = computed(() => {
  const m = /^(\d{4})-(\d{2})$/.exec(ui.month || '')
  return m ? new Date(Number(m[1]), Number(m[2]), 0).getDate() : 31
})
function weekdayOf(d) {
  const m = /^(\d{4})-(\d{2})$/.exec(ui.month || '')
  if (!m) return ''
  return ['日', '一', '二', '三', '四', '五', '六'][new Date(Number(m[1]), Number(m[2]) - 1, d).getDay()]
}

const symbolMap = computed(() => {
  const map = {}
  for (const s of (view.value.symbols || [])) map[s.symbol] = s
  return map
})
// 与后端 PayrollCalculator::daySymbol 同口径：单符号/按次符号同符号重复（□□=2次）
function daySymbol(cell) {
  const raw = String(cell ?? '').trim()
  if (!raw) return null
  const exact = symbolMap.value[raw] || symbolMap.value[SYM_ALIAS[raw]]
  if (exact) return [exact, 1]
  const chars = Array.from(raw)
  if (chars.length < 2) return null
  const first = symbolMap.value[chars[0]] || symbolMap.value[SYM_ALIAS[chars[0]]]
  if (!first || !first.repeatable) return null
  if (!chars.every((c) => c === chars[0])) return null
  return [first, chars.length]
}
function computeRowStats(att) {
  const s = { required: 0, required_value: 0, attend: 0, act_attend: 0, personal: 0, sick: 0, maternity: 0, paid: 0, miss: 0, absent: 0, late: 0, early: 0, unknown: 0, req_attend: 0 }
  for (const cell of (att.days || [])) {
    if (!String(cell ?? '').trim()) continue
    const parsed = daySymbol(cell)
    if (!parsed) { s.unknown++; continue }
    const [meta, cnt] = parsed
    if (meta.in_required) { s.required += 1; s.required_value += Number(meta.value ?? 1) }
    if (meta.in_actual) s.attend += Number(meta.value ?? 1)
    const k = CAT_KEYS[meta.category]
    if (k) s[k] += cnt
  }
  const req = Number(att.req_attend)
  s.req_attend = Number.isFinite(req) ? req : 0
  s.act_attend = Math.round(s.attend * 100) / 100
  const rules = view.value.deduction_rules || {}
  const miss = s.miss
  s.miss_deduct = rules.miss_enabled
    ? Math.round((Math.min(miss, 3) * Number(rules.miss_first3 || 0) + Math.max(0, miss - 3) * Number(rules.miss_after3 || 0)) * 100) / 100
    : 0
  s.late_deduct = rules.late_enabled
    ? Math.round((s.late + s.early) * Number(rules.late_per || 0) * 100) / 100
    : 0
  return s
}

// 行序按后端 order（上传表格行序）渲染；旧数据无 order 时退回对象键序
const names = computed(() => {
  const rows = view.value.rows || {}
  const seen = new Set()
  const out = []
  for (const n of view.value.order || []) {
    if (rows[n] != null && !seen.has(n)) { seen.add(n); out.push(n) }
  }
  for (const n of Object.keys(rows)) if (!seen.has(n)) out.push(n)
  return out
})
const curStatus = computed(() => pickAttendanceStatus(statusList.value, curProj.value, attLocked.value))
const hasAnyAtt = computed(() => ((statusList.value && statusList.value.projects) || []).some((p) => p.has_data))
const allLocked = computed(() => allProjectsLocked((statusList.value && statusList.value.projects) || []))
const blockReason = computed(() => (action) => attBlockedAction({ isVirtual: isVirtual.value, hasData: !!curStatus.value.has_data, action }))
const deleteBtnText = computed(() => (isVirtual.value ? `删除全公司本月${projLabel.value}考勤` : `删除本项目本月考勤`))
const deleteBtnTitle = computed(() => {
  if (!curStatus.value.has_data) {
    return isVirtual.value ? '本月暂无该类人员考勤数据，请先上传考勤表' : '该项目本月尚未上传考勤数据'
  }
  return isVirtual.value
    ? `把各项目考勤块中本月${projLabel.value}的行剔除（其他人员数据保留，删空的项目块整块删除）；有项目锁定时需先解锁`
    : '清空本项目本月全部考勤行（只想修正数据可直接重新上传，整表覆盖）'
})

function editableRow(key) {
  const blocks = view.value.row_edit_blocks || {}
  return !blocks[key]
}
const canEdit = computed(() => !!view.value.can_edit && names.value.some((k) => editableRow(k)))

const rowComputed = computed(() => {
  const out = {}
  for (const key of names.value) {
    const att = editRows.value[key]
    if (att) out[key] = computeRowStats(att)
  }
  return out
})
// 可编辑行用实时计算结果；只读行（已锁定/已有核算结果/已归档）用后端存值，保持与工资核算一致
function statsOf(key) {
  if (editableRow(key)) return rowComputed.value[key] || {}
  const s = (view.value.stats || {})[key] || {}
  return {
    ...s,
    act_attend: s.act_attend ?? s.attend ?? 0,
    req_attend: s.req_attend ?? 0,
    miss_deduct: s.miss_deduct ?? 0,
    late_deduct: s.late_deduct ?? 0,
  }
}
const unknownCellCount = computed(() => unknownCells.value.length)
// 无法识别的格子明细（人员 + 日期 + 填入内容）：用于表格标红与顶部清单
const unknownCells = computed(() => {
  const out = []
  for (const key of names.value) {
    const days = (editRows.value[key] || {}).days || []
    for (let i = 0; i < daysInMonth.value; i++) {
      const raw = String(days[i] ?? '').trim()
      if (!raw) continue
      if (!daySymbol(raw)) out.push({ key, day: i + 1, symbol: raw, idx: i })
    }
  }
  return out
})
const badSet = computed(() => {
  const m = {}
  for (const c of unknownCells.value) m[c.key + '|' + c.idx] = c.symbol
  return m
})
function isBadCell(key, idx) { return badSet.value[key + '|' + idx] !== undefined }
// 点击顶部清单条目：高亮该人员行并定位到日期格子
function focusBadCell(c) {
  hlName.value = c.key
  const el = document.querySelector(`[data-bad-cell="${c.key}|${c.idx}"]`)
  if (el && el.scrollIntoView) el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'smooth' })
  if (el && el.focus) el.focus()
}
const totals = computed(() => {
  const t = { req: 0, act: 0, personal: 0, sick: 0, maternity: 0, paid: 0, miss: 0, absent: 0, late: 0, early: 0, late_deduct: 0, miss_deduct: 0, coefSum: 0, coefCount: 0, money: {}, cf: {} }
  for (const m of MONEY_COLS) t.money[m.key] = 0
  for (const cf of (view.value.custom_fields || [])) t.cf['cf_' + cf] = 0
  for (const key of names.value) {
    const att = editRows.value[key] || {}
    const st = statsOf(key)
    t.req += Number(att.req_attend) || 0
    t.act += Number(st.act_attend ?? st.attend) || 0
    for (const k of ['personal', 'sick', 'maternity', 'paid', 'miss', 'absent', 'late', 'early', 'late_deduct', 'miss_deduct']) {
      t[k] += Number(st[k]) || 0
    }
    if (att.coef !== '' && att.coef !== null && att.coef !== undefined && Number.isFinite(Number(att.coef))) {
      t.coefSum += Number(att.coef); t.coefCount += 1
    }
    for (const m of MONEY_COLS) t.money[m.key] += Number(att[m.key]) || 0
    for (const cf of (view.value.custom_fields || [])) t.cf['cf_' + cf] += Number(att['cf_' + cf]) || 0
  }
  return t
})

function dashNum(v) {
  if (v === null || v === undefined || v === '') return '—'
  const n = Number(v)
  if (!Number.isFinite(n) || Math.abs(n) < 0.00001) return '—'
  return n
}
function dashMoney(v) {
  if (v === null || v === undefined || v === '') return '—'
  const n = Number(v)
  if (!Number.isFinite(n) || Math.abs(n) < 0.00001) return '—'
  return money(n)
}
function numInput(v) {
  if (v === null || v === undefined || v === '') return ''
  const n = Number(v)
  return Number.isFinite(n) && Math.abs(n) < 0.00001 ? '' : v
}
function fullAttendText(key) {
  const att = editRows.value[key] || {}
  const req = Number(att.req_attend)
  if (!Number.isFinite(req) || req <= 0) return '—'
  const st = statsOf(key)
  return Number(st.act_attend ?? st.attend ?? 0) >= req ? '是' : '否'
}

function initEditRows() {
  const rows = view.value.rows || {}
  const out = {}
  for (const key of names.value) {
    const r = rows[key] || {}
    const st = (view.value.stats || {})[key] || {}
    const att = {
      name: (view.value.row_names || {})[key] || key,
      project: (view.value.row_projects || {})[key] || view.value.project || '',
      staff_id: r.staff_id || 0,
      days: Array.from({ length: 31 }, (_, i) => (r.days && r.days[i] != null) ? String(r.days[i]) : ''),
      req_attend: r.req_attend ?? st.required_value ?? '',
      coef: r.coef ?? '',
      remark: r.remark ?? '',
    }
    for (const m of MONEY_COLS) att[m.key] = r[m.key] ?? ''
    for (const cf of (view.value.custom_fields || [])) att['cf_' + cf] = r['cf_' + cf] ?? ''
    out[key] = att
  }
  editRows.value = out
  dirtyKeys.value = {}
}
function markDirty(key) { dirtyKeys.value = { ...dirtyKeys.value, [key]: true } }
function onDayInput(key, idx, val) {
  if (!editRows.value[key]) return
  editRows.value[key].days[idx] = val
  markDirty(key)
}
function onFieldInput(key, field, val) {
  if (!editRows.value[key]) return
  editRows.value[key][field] = val
  markDirty(key)
}
function cancelEdit() {
  initEditRows()
  toast('已取消未保存的修改')
}

async function attSave() {
  const keys = Object.keys(dirtyKeys.value).filter((k) => dirtyKeys.value[k])
  if (!keys.length) return
  // 无法识别的格子逐个指出（人员 + 日期 + 填入内容），不只是一句汇总
  const bad = unknownCells.value.filter((c) => keys.includes(c.key))
  if (bad.length) {
    const lines = bad.slice(0, 20).map((c) => `${c.key} 第${c.day}日「${c.symbol}」`).join('\n')
    alert(`以下格子符号无法识别，请先修正再保存：\n${lines}` + (bad.length > 20 ? `\n…共 ${bad.length} 处` : ''))
    return
  }
  const payloadRows = []
  for (const key of keys) {
    const att = editRows.value[key]
    if (!editableRow(key)) { alert(`${key} 当前不可修改`); return }
    if (!(Number(att.req_attend) > 0)) { alert(`${key}：应出勤(手填)必须填写大于 0 的天数`); return }
    const row = {
      name: att.name, project: att.project, staff_id: att.staff_id,
      days: att.days.map((v) => String(v || '').trim()),
      req_attend: att.req_attend, coef: att.coef, remark: att.remark,
    }
    for (const m of MONEY_COLS) row[m.key] = att[m.key]
    for (const cf of (view.value.custom_fields || [])) row['cf_' + cf] = att['cf_' + cf]
    for (const m of MONEY_COLS) {
      const v = att[m.key]
      if (v !== '' && v !== null && v !== undefined && (!Number.isFinite(Number(v)) || Number(v) < 0)) { alert(`${key}：${m.label} 必须为非负数字或留空`); return }
    }
    for (const cf of (view.value.custom_fields || [])) {
      const v = att['cf_' + cf]
      if (v !== '' && v !== null && v !== undefined && !Number.isFinite(Number(v))) { alert(`${key}：${cf} 必须为数字或留空`); return }
    }
    payloadRows.push(row)
  }
  saving.value = true
  try {
    const r = await api('/api/attendance/save', { body: { ym: ui.month, project: curProj.value, rows: payloadRows, version: (view.value && view.value.version) || 0 } })
    toast(`已保存 ${r.updated || payloadRows.length} 行考勤，统计与扣款已自动重算`)
    dirtyKeys.value = {}
    await refreshStatus()
    await refreshWarnings()
    await attView()
  } catch (e) {
    alert(e.message)
  } finally {
    saving.value = false
  }
}

async function refreshStatus() {
  try {
    const data = await api(`/api/attendance/status?ym=${ui.month}`)
    statusList.value = normalizeAttendanceStatus(data)
    attLocked.value = !!curStatus.value.locked
  } catch (e) {
    statusList.value = null
  }
}

async function refreshWarnings() {
  warnClosed.value = false
  try {
    const d = await api(`/api/attendance?ym=${ui.month}&project=${encodeURIComponent(curProj.value)}&warnings_only=1`)
    symbolWarnings.value = (d && d.symbol_warnings) || []
  } catch (e) {
    symbolWarnings.value = []
  }
}

async function attTemplate() {
  download(`/api/attendance/template?ym=${ui.month}&project=${encodeURIComponent(curProj.value)}`, `考勤表模板_${projLabel.value}_${ui.month}.xlsx`)
}

async function attUpload(e) {
  const f = e.target.files[0]
  if (!f) return
  pendingFile.value = f
  forceStats.value = false
  await attDryRun(f)
}

function noticeContext(f) {
  return [f && f.name ? f.name : '', curProj.value, ui.month].filter(Boolean).join(' · ')
}

async function attDryRun(f) {
  attNotice.value = buildAttendanceBusyNotice('正在校验考勤表…', noticeContext(f))
  const form = new FormData()
  form.append('ym', ui.month)
  form.append('project', curProj.value)
  form.append('file', f)
  form.append('dry_run', '1')
  if (forceStats.value) form.append('force_stats', '1')
  try {
    const r = await api('/api/attendance/upload', { form })
    if (!r || typeof r !== 'object' || !('names' in r)) {
      throw new Error(r && r.error ? r.error : '校验失败：服务端返回数据异常，请重试或联系管理员')
    }
    attNotice.value = buildAttendancePreviewNotice(r, {
      mode: 'preview', context: noticeContext(f), isVirtual: isVirtual.value, ym: ui.month, forceStats: forceStats.value,
    })
  } catch (e2) {
    attNotice.value = buildAttendanceErrorNotice(e2, { context: noticeContext(f), forceStats: forceStats.value })
    if (!attNotice.value.actions.force) pendingFile.value = null
  }
}

async function attUploadConfirm() {
  if (!pendingFile.value) return
  const form = new FormData()
  form.append('ym', ui.month)
  form.append('project', curProj.value)
  form.append('file', pendingFile.value)
  if (forceStats.value) form.append('force_stats', '1')
  attNotice.value = buildAttendanceBusyNotice('正在正式上传…', noticeContext(pendingFile.value))
  try {
    const r = await api('/api/attendance/upload', { form })
    attNotice.value = buildAttendancePreviewNotice(r, {
      mode: 'uploaded', context: noticeContext(pendingFile.value), isVirtual: isVirtual.value, ym: ui.month, forceStats: forceStats.value,
    })
    pendingFile.value = null
    forceStats.value = false
    if (fileEl.value) fileEl.value.value = ''
    await refreshStatus()
    await refreshWarnings()
    if (!isVirtual.value) attView()
  } catch (e) {
    attNotice.value = buildAttendanceErrorNotice(e, { context: noticeContext(pendingFile.value), forceStats: forceStats.value })
    pendingFile.value = null
    forceStats.value = false
  }
}

async function attView() {
  viewErr.value = ''
  try {
    const data = await api(`/api/attendance?ym=${ui.month}&project=${encodeURIComponent(curProj.value)}`)
    if (isVirtual.value && (!data.rows || Object.keys(data.rows).length === 0)) {
      viewErr.value = `全公司暂无${projLabel.value}的考勤数据`
      viewLoaded.value = false
      return
    }
    view.value = data
    viewLoaded.value = true
    attLocked.value = !!data.locked
    if (data.symbol_warnings) symbolWarnings.value = data.symbol_warnings
    hlName.value = ''
    initEditRows()
  } catch (e) { viewErr.value = e.message }
}

async function attLock() {
  const willLock = !attLocked.value
  if (willLock) {
    if (!confirm(`确认锁定 ${curProj.value} ${ui.month} 考勤为最终版本？\n锁定后不能重传、删除或在线修改。`)) return
  } else {
    if (!confirm(`确认解锁 ${curProj.value} ${ui.month} 考勤？`)) return
  }
  try {
    await api('/api/attendance/lock', { body: { ym: ui.month, project: curProj.value, locked: willLock } })
    toast(willLock ? '已锁定为最终版本' : '已解锁')
    await refreshStatus()
    attView()
    attReload.value++
  } catch (e) { alert(e.message) }
}

async function attLockAll() {
  const willLock = !allLocked.value
  const msg = willLock
    ? `确认将 ${ui.month} 所有已上传考勤的项目一键锁定为最终版本？\n锁定后不能重传或删除。`
    : `确认一键解锁 ${ui.month} 所有项目的考勤？\n工资已归档的项目会自动跳过。`
  if (!confirm(msg)) return
  try {
    const r = await api('/api/attendance/lock_all', { body: { ym: ui.month, locked: willLock } })
    const skipped = (r.archived_skipped || []).length ? `（已归档跳过：${r.archived_skipped.join('、')}）` : ''
    toast(`${willLock ? '已锁定' : '已解锁'} ${r.changed || 0} 个项目${skipped}`)
    await refreshStatus()
    attView()
    attReload.value++
  } catch (e) { alert(e.message) }
}

async function attDelete() {
  const msg = isVirtual.value
    ? `将删除全公司本月${projLabel.value}的考勤：从各项目考勤块中剔除该类人员的行（其他人员数据保留，删空的项目块整块删除）。\n\n有项目考勤锁定时将整体拒绝删除，需先解锁。删除后不可恢复，确定继续？`
    : `将清空 ${curProj.value} ${ui.month} 的全部考勤数据，删除后不可恢复。确定继续？`
  if (!confirm(msg)) return
  try {
    const r = await api('/api/attendance/delete', { body: { ym: ui.month, project: curProj.value } })
    const s = r.stats || {}
    toast(`已删除 ${s.blocks || 0} 个考勤块、${s.rows || 0} 行考勤数据`)
    await refreshStatus()
    await refreshWarnings()
    viewLoaded.value = false
    view.value = { rows: {}, stats: {}, meta: {}, depts: {} }
    editRows.value = {}
    dirtyKeys.value = {}
    attReload.value++
  } catch (e) { alert(e.message) }
}

async function attExport() {
  let typeValue = ''
  let typeText = '全部人员'
  if (isVirtual.value) {
    typeText = projLabel.value
  } else {
    const types = [['', '全部人员'], ['管理人员', '管理人员'], ['基层人员', '基层人员'], ['案场人员', '案场人员']]
    const sel = prompt('导出哪种人员？\n' + types.map((t, i) => `${i}=${t[1]}`).join('  '), '0')
    if (sel === null) return
    const t = types[parseInt(sel)] || types[0]
    typeValue = t[0]
    typeText = t[1]
  }
  const params = new URLSearchParams({ ym: ui.month, project: curProj.value, staff_type: typeValue })
  try {
    const resp = await fetch('/api/attendance/export?' + params.toString(), { headers: { 'X-Token': auth.token || '' } })
    if (!resp.ok) {
      const e = await resp.json().catch(() => ({ error: '导出失败' }))
      alert(e.error || '导出失败')
      return
    }
    const blob = await resp.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `考勤导出_${projLabel.value}_${ui.month}_${typeText}.xlsx`
    a.click()
    URL.revokeObjectURL(url)
  } catch (e) { alert(e.message) }
}

function onDocClick(e) {
  const act = e.target.closest && e.target.closest('[data-act]')
  if (!act) return
  if (act.dataset.act === 'confirm-upload') attUploadConfirm()
  if (act.dataset.act === 'force-upload') {
    forceStats.value = true
    if (pendingFile.value) attDryRun(pendingFile.value)
  }
  if (act.dataset.act === 'cancel-upload') {
    attNotice.value = null
    pendingFile.value = null
    if (fileEl.value) fileEl.value.value = ''
  }
}

function onMonthChange() {
  viewLoaded.value = false
  attLocked.value = false
  attNotice.value = null
  refreshStatus()
  refreshWarnings()
}

watch(() => ui.month, onMonthChange)
watch(curProj, () => {
  viewLoaded.value = false
  viewErr.value = ''
  attNotice.value = null
  attLocked.value = !!curStatus.value.locked
  editRows.value = {}
  dirtyKeys.value = {}
  refreshWarnings()
})
watch(() => auth.projects, (v) => { if (!isProj.value && !attProj.value && v.length) attProj.value = v[0] })

onMounted(() => {
  document.addEventListener('click', onDocClick)
  if (!isProj.value && !attProj.value && auth.projects.length) attProj.value = auth.projects[0]
  refreshStatus()
  refreshWarnings()
})

onBeforeUnmount(() => document.removeEventListener('click', onDocClick))
</script>

<style scoped>
.att-edit .cell-in { width: 100%; box-sizing: border-box; border: 1px solid transparent; background: transparent; padding: 2px 3px; font-size: 12px; text-align: center; border-radius: 3px; }
.att-edit .cell-in:hover { border-color: #cbd5e1; }
.att-edit .cell-in:focus { border-color: #2563eb; background: #fff; outline: none; }
.att-edit .num-in { width: 58px; text-align: right; }
.att-edit .day-in { width: 28px; padding: 2px 0; }
.att-edit .remark-in { min-width: 90px; text-align: left; }
.att-edit .day-col { min-width: 26px; text-align: center; }
.att-edit .wk { font-size: 10px; color: #94a3b8; font-weight: normal; }
.att-edit th, .att-edit td { white-space: nowrap; }
.att-edit .day-cell { padding: 0 1px; }
.att-edit .total-row td { font-weight: bold; background: #f2f2f2; border-top: 2px solid #cbd5e1; }
.att-edit .total-row td.sticky-col { background: #f2f2f2; }
.att-edit th.sticky-col, .att-edit td.sticky-col { box-sizing: border-box; overflow: hidden; text-overflow: ellipsis; }
.att-edit .last-sticky { box-shadow: 2px 0 5px rgba(15, 23, 42, 0.12); }
.att-edit .cell-bad { border: 1px solid #dc2626 !important; background: #fef2f2 !important; color: #b91c1c; border-radius: 3px; }
.att-edit tr.att-hl td { background: #fffbeb; }
.bad-list { display: flex; flex-wrap: wrap; gap: 6px; }
.bad-chip { display: inline-block; padding: 1px 7px; border: 1px solid #fca5a5; background: #fef2f2; color: #b91c1c; border-radius: 10px; font-size: 12px; cursor: pointer; }
.bad-chip:hover { background: #fee2e2; }
</style>
