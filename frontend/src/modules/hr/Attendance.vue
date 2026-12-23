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
      <h3>考勤统计预览</h3>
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
        <div class="table-wrap">
          <table class="tb">
            <thead><tr>
              <th>姓名</th><th>部门</th><th>职位</th><th>人员状态</th><th>应出勤</th><th>实出勤</th><th>应出勤(符号统计)</th><th>事假</th><th>病假</th><th>产假</th><th>带薪假</th>
              <th>缺卡</th><th>旷工</th><th>迟到</th><th>早退</th><th>绩效系数</th>
              <th>奖励</th><th>已发福利</th><th>补发工资</th><th>餐补</th><th>夜班/话费</th><th>职称/证书</th>
              <th>月度扣罚</th><th>迟早扣款</th><th>缺卡扣款</th><th>其他扣款</th><th>工装扣款</th>
              <th>养老</th><th>医疗</th><th>失业</th><th>公积金</th><th>大病</th>
            </tr></thead>
            <tbody>
              <tr v-for="n in names" :key="n" :class="{ 'att-hl': hlName === n }" @click="hlName = hlName === n ? '' : n">
                <td>{{ n }}</td><td>{{ (view.depts || {})[n] || '-' }}</td><td>{{ view.rows[n].position }}</td><td>{{ view.rows[n].status || '-' }}</td>
                <td class="num">{{ (view.stats[n] || {}).req_attend ?? view.rows[n].req_attend ?? '-' }}</td>
                <td class="num">{{ (view.stats[n] || {}).act_attend ?? view.rows[n].act_attend ?? '-' }}</td>
                <td class="num">{{ (view.stats[n] || {}).required_value ?? (view.stats[n] || {}).required }}</td>
                <td class="num">{{ (view.stats[n] || {}).personal }}</td>
                <td class="num">{{ (view.stats[n] || {}).sick }}</td>
                <td class="num">{{ (view.stats[n] || {}).maternity }}</td>
                <td class="num">{{ (view.stats[n] || {}).paid }}</td>
                <td class="num">{{ (view.stats[n] || {}).miss }}</td>
                <td class="num">{{ (view.stats[n] || {}).absent }}</td>
                <td class="num">{{ (view.stats[n] || {}).late }}</td>
                <td class="num">{{ (view.stats[n] || {}).early }}</td>
                <td class="num">{{ fmtEmpty(view.rows[n].coef) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].reward) }}</td><td class="num">{{ moneyOrDash(view.rows[n].welfare) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].backpay) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].meal_sub) }}</td><td class="num">{{ moneyOrDash(view.rows[n].night_sub) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].title_sub) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].punish) }}</td>
                <td class="num">{{ moneyOrDash((view.stats[n] || {}).late_deduct ?? view.rows[n].late_deduct) }}</td>
                <td class="num">{{ moneyOrDash((view.stats[n] || {}).miss_deduct ?? view.rows[n].miss_deduct) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].other_deduct) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].uniform_deduct) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].pen) }}</td><td class="num">{{ moneyOrDash(view.rows[n].med) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].une) }}</td><td class="num">{{ moneyOrDash(view.rows[n].house) }}</td>
                <td class="num">{{ moneyOrDash(view.rows[n].big) }}</td>
              </tr>
            </tbody>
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
import { moneyOrDash, fmtEmpty } from '@/utils/format'
import { toast } from '@/utils/toast'
import { VIRTUAL_ATT_GROUPS, isVirtualAttGroup, attProjectLabel, attBlockedAction, normalizeAttendanceStatus, pickAttendanceStatus, allProjectsLocked } from './attendanceGroups'
import { buildAttendanceErrorNotice, buildAttendancePreviewNotice, buildAttendanceBusyNotice } from './attendanceNotice'
import ResultNotice from './ResultNotice.vue'
import AttendanceAttachments from './AttendanceAttachments.vue'
import Icon from '@/components/Icon.vue'
import EmptyState from '@/components/EmptyState.vue'

const auth = useAuthStore()
const ui = useUiStore()

const isProj = computed(() => auth.user && auth.user.role === 'project')
const isAdmin = computed(() => auth.user && auth.user.role === 'admin')
const curProj = computed(() => (isProj.value ? auth.user.project : attProj.value))
const isVirtual = computed(() => isVirtualAttGroup(curProj.value))
const projLabel = computed(() => attProjectLabel(curProj.value))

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
// 当月各项目考勤块状态（/api/attendance/status），控制查看/锁定/导出按钮的启用：
// 所有项目与虚拟选项口径统一——无考勤块（未上传）时三按钮置灰，上传成功后放行
// null = 尚未加载/查询失败（此时保守放行，避免状态接口故障把正常操作锁死）；
// 已加载为 { projects: [...], virtual: { __managers__: bool, __case__: bool } }
const statusList = ref(null)
// 顶部未知符号提示条：接口返回 symbol_warnings 非空才显示；关闭只保留本次会话，切换月份/项目重新判断
const symbolWarnings = ref([])
const warnClosed = ref(false)
const symbolWarnCount = computed(() => symbolWarnings.value.reduce((n, w) => n + (Number(w.count) || 1), 0))
const showSymbolWarn = computed(() => symbolWarnCount.value > 0 && !warnClosed.value)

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
// 超管一键锁定/解锁全部项目：本月有已上传考勤的项目才可用；全部已锁定时按钮切为解锁
const hasAnyAtt = computed(() => ((statusList.value && statusList.value.projects) || []).some((p) => p.has_data))
const allLocked = computed(() => allProjectsLocked((statusList.value && statusList.value.projects) || []))
const blockReason = computed(() => (action) => attBlockedAction({ isVirtual: isVirtual.value, hasData: !!curStatus.value.has_data, action }))
// 删除按钮三视角文案：项目账号/管理员删具体项目 = 清空该块；管理员虚拟组 = 全公司剔除该类人员行
const deleteBtnText = computed(() => (isVirtual.value ? `删除全公司本月${projLabel.value}考勤` : `删除本项目本月考勤`))
const deleteBtnTitle = computed(() => {
  if (!curStatus.value.has_data) {
    return isVirtual.value ? '本月暂无该类人员考勤数据，请先上传考勤表' : '该项目本月尚未上传考勤数据'
  }
  return isVirtual.value
    ? `把各项目考勤块中本月${projLabel.value}的行剔除（其他人员数据保留，删空的项目块整块删除）；有项目锁定时需先解锁`
    : '清空本项目本月全部考勤行（只想修正数据可直接重新上传，整表覆盖）'
})

async function refreshStatus() {
  try {
    const data = await api(`/api/attendance/status?ym=${ui.month}`)
    statusList.value = normalizeAttendanceStatus(data)
    attLocked.value = !!curStatus.value.locked
  } catch (e) {
    // 状态查询失败不锁死操作：回到"未知=放行"，由各功能接口自身鉴权/报错
    statusList.value = null
  }
}

async function refreshWarnings() {
  warnClosed.value = false
  try {
    const d = await api(`/api/attendance?ym=${ui.month}&project=${encodeURIComponent(curProj.value)}&warnings_only=1`)
    symbolWarnings.value = (d && d.symbol_warnings) || []
  } catch (e) {
    // 告警查询失败不影响主流程
    symbolWarnings.value = []
  }
}

async function attTemplate() {
  download(`/api/attendance/template?ym=${ui.month}&project=${encodeURIComponent(curProj.value)}`, `考勤表模板_${projLabel.value}_${ui.month}.xlsx`)
}

// 上传：先 dry_run 校验出预览，再确认正式上传（复刻 attUpload/attUploadConfirm 两段式）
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
    // 防御：后端返回非预期结构时不让提示区失去落点
    if (!r || typeof r !== 'object' || !('names' in r)) {
      throw new Error(r && r.error ? r.error : '校验失败：服务端返回数据异常，请重试或联系管理员')
    }
    attNotice.value = buildAttendancePreviewNotice(r, {
      mode: 'preview',
      context: noticeContext(f),
      isVirtual: isVirtual.value,
      ym: ui.month,
      forceStats: forceStats.value,
    })
  } catch (e2) {
    // 统计列与格子数不一致：默认拒绝，并按需给出"仍然上传"的显式覆盖入口
    attNotice.value = buildAttendanceErrorNotice(e2, {
      context: noticeContext(f),
      forceStats: forceStats.value,
    })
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
      mode: 'uploaded',
      context: noticeContext(pendingFile.value),
      isVirtual: isVirtual.value,
      ym: ui.month,
      forceStats: forceStats.value,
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
    // 单项目与虚拟汇总选项统一入口：虚拟组由后端聚合（按月 categoryMap 分类，与核算同口径）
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
  } catch (e) { viewErr.value = e.message }
}

async function attLock() {
  const willLock = !attLocked.value
  if (willLock) {
    if (!confirm(`确认锁定 ${curProj.value} ${ui.month} 考勤为最终版本？\n锁定后不能重传或删除。`)) return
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
    attReload.value++
  } catch (e) { alert(e.message) }
}

// 导出：单项目 prompt 选人员类型；虚拟汇总选项类别固定 → 直接 fetch 下载
async function attExport() {
  // 虚拟汇总选项类别固定（后端强制映射），无需再选人员类型
  let typeValue = ''
  let typeText = '全部人员'
  if (isVirtual.value) {
    typeText = projLabel.value
  } else {
    // 总部人员不在考勤导出选项内（物业总部考勤走"项目=物业总部"整体导出，不按人员类型细分）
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
// 切换项目/汇总选项时清空旧预览，避免把甲项目数据误当乙项目（按钮状态由 status+curProj 派生，无需额外刷新）
watch(curProj, () => { viewLoaded.value = false; viewErr.value = ''; attNotice.value = null; attLocked.value = !!curStatus.value.locked; refreshWarnings() })
watch(() => auth.projects, (v) => { if (!isProj.value && !attProj.value && v.length) attProj.value = v[0] })

onMounted(() => {
  document.addEventListener('click', onDocClick)
  if (!isProj.value && !attProj.value && auth.projects.length) attProj.value = auth.projects[0]
  refreshStatus()
  refreshWarnings()
})

onBeforeUnmount(() => document.removeEventListener('click', onDocClick))
</script>
