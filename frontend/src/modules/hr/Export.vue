<template>
  <div class="card">
    <div class="card-head">
      <label class="pe-field month-field"><span>核算月份</span><input type="month" v-model="ui.month" /></label>
      <h3>工资表导出 <span class="sub">每项参数只作用于本卡片</span></h3>
      <span class="tag blue">数据范围：{{ caps.scopeLabel }}</span>
    </div>
    <div class="hint" style="margin:0 0 12px">
      {{ isProjectScope
        ? '项目已锁定为本项目，不提供跨项目入口；全公司类报表仅总部账号可导出。'
        : '总部账号可导出全部项目，或在下方「分项目工资表」中任选一个项目。' }}
    </div>
    <div v-if="isProjectScope" class="pe-alert" :class="salaryArchived ? 'ok' : 'warn'" style="margin:0 0 12px">
      {{ salaryArchived
        ? '本月薪资已归档，可正常导出。'
        : '本月薪资总部尚未归档，工资表导出会失败；请等总部核定归档后再导出。' }}
    </div>
    <div class="exp-mode">
      <span class="exp-mode-label">导出模式</span>
      <label v-for="m in exportModeOptions" :key="m.value" class="exp-mode-opt">
        <input type="radio" :value="m.value" v-model="expMode" />
        <span>{{ m.label }}</span>
      </label>
      <span class="hint" style="margin:0">默认值由配置 payroll.export_mode 决定。</span>
    </div>
    <div class="exp-grid">
      <div class="exp-item">
        <div class="exp-item-top">
          <b>工资全量数据包</b>
          <span class="tag blue">{{ isProjectScope ? '3 类 Sheet' : '5 类 Sheet' }}</span>
        </div>
        <div class="exp-desc">
          {{ isProjectScope
            ? '汇总 + 本项目明细（含本项目案场人员）。'
            : '汇总报表 + 各项目明细 + 管理人员 / 案场人员 / 总部人员。' }}
        </div>
        <div class="exp-foot">
          <span class="hint" :title="`工资全量数据包_${ui.month}.xlsx`">工资全量数据包_{{ ui.month }}.xlsx</span>
          <button class="btn primary sm" @click="go('summary')">导出</button>
        </div>
      </div>

      <div class="exp-item">
        <div class="exp-item-top">
          <b>汇总导出</b>
          <span class="tag blue">汇总版</span>
        </div>
        <div class="exp-desc">
          {{ isProjectScope
            ? '汇总 + 本项目明细 + 案场人员汇总（不含管理人员/总部人员明细）。'
            : '汇总 + 管理人员/案场人员/总部人员汇总 + 各项目明细；管理人员、案场人员、总部人员只保留汇总表，不含逐人明细。' }}
        </div>
        <div class="exp-foot">
          <span class="hint" :title="`工资汇总导出_${ui.month}.xlsx`">工资汇总导出_{{ ui.month }}.xlsx</span>
          <button class="btn primary sm" @click="go('summaryDigest')">导出</button>
        </div>
      </div>

      <div class="exp-item">
        <div class="exp-item-top">
          <b>{{ isProjectScope ? '本项目工资表打包' : '全部项目批量导出' }}</b>
          <span class="tag gray">ZIP</span>
        </div>
        <div class="exp-desc">
          {{ isProjectScope
            ? '本项目基层员工工资表，打包为 zip。'
            : '全部启用项目各一张基层工资表（不含管理/案场），自动打包为 zip。' }}
        </div>
        <div class="exp-foot">
          <span class="hint" :title="zipFilename">{{ zipFilename }}</span>
          <button class="btn primary sm" @click="go('projectsAll')">导出</button>
        </div>
      </div>

      <div class="exp-item">
        <div class="exp-item-top">
          <b>分项目工资表</b>
          <span class="tag gray">按项目</span>
        </div>
        <div class="exp-params">
          <label class="pe-field"><span>项目</span>
            <select v-model="expProj" :disabled="isProjectScope">
              <option v-for="p in caps.salaryProjects" :key="p" :value="p">{{ p }}</option>
            </select>
          </label>
          <label class="pe-field"><span>人员类型</span>
            <select v-model="expType">
              <option v-for="t in caps.projectTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
            </select>
          </label>
        </div>
        <div class="exp-desc" style="flex:none">项目与人员类型只作用于本项导出。</div>
        <div class="exp-foot">
          <span class="hint" :title="typedFilename">{{ typedFilename }}</span>
          <button class="btn primary sm" @click="go('projectTyped')">导出</button>
        </div>
      </div>

      <template v-if="caps.canExportCompanyWide">
        <div class="exp-item">
          <div class="exp-item-top">
            <b>管理人员工资表（全公司）</b>
            <span class="tag purple">仅总部</span>
          </div>
          <div class="exp-desc">全部项目管理人员：Sheet1 全员明细，Sheet2 按项目汇总人数/应发/五险一金/个税/实发。</div>
          <div class="exp-foot">
            <span class="hint" :title="`管理人员工资表及汇总_${ui.month}.xlsx`">管理人员工资表及汇总_{{ ui.month }}.xlsx</span>
            <button class="btn primary sm" @click="go('mgrAll')">导出</button>
          </div>
        </div>

        <div class="exp-item">
          <div class="exp-item-top">
            <b>案场人员工资表（全公司）</b>
            <span class="tag purple">仅总部</span>
          </div>
          <div class="exp-desc">全部项目案场人员：Sheet1 全员明细，Sheet2 按项目汇总人数/应发/五险一金/个税/实发；项目账号请用「分项目工资表 → 案场人员本科目」导出本项目。</div>
          <div class="exp-foot">
            <span class="hint" :title="`案场人员工资表及汇总_${ui.month}.xlsx`">案场人员工资表及汇总_{{ ui.month }}.xlsx</span>
            <button class="btn primary sm" @click="go('caseAll')">导出</button>
          </div>
        </div>

        <div class="exp-item">
          <div class="exp-item-top">
            <b>总部人员工资表</b>
            <span class="tag purple">仅总部</span>
          </div>
          <div class="exp-desc">物业公司总部全部人员：Sheet1 全员明细，Sheet2 按项目汇总人数/应发/五险一金/个税/实发，仅总部可导出。</div>
          <div class="exp-foot">
            <span class="hint" :title="`总部人员工资表及汇总_${ui.month}.xlsx`">总部人员工资表及汇总_{{ ui.month }}.xlsx</span>
            <button class="btn primary sm" @click="go('hqAll')">导出</button>
          </div>
        </div>
      </template>
    </div>
    <div v-if="!caps.canExportCompanyWide" class="pe-alert info" style="margin-top:12px">
      管理人员、全公司案场人员、总部人员工资表仅总部账号可导出；本项目人员请用上方「分项目工资表」。
    </div>
    <div class="hint">
      工资表类导出均为 Excel，文件名自动携带核算月份与项目；表结构与核算结果明细一致。
      带公式版新增「扣款合计」列、明细页校验区与说明页，合计与汇总可自动重算；纯数值版保持原 39 列与版式。
      绩效工资专项表已迁移至「薪资模块 → 绩效导出」。
    </div>
  </div>

  <div class="card">
    <h3>考勤导出 <span class="sub">项目 × 人员类型 × 打包方式</span></h3>
    <div class="hint" style="margin:0 0 8px">核算月份：<b>{{ ui.month }}</b>（与上方「工资表导出」共用同一个月份）。</div>
    <div class="pe-grid">
      <label class="pe-field"><span>项目</span>
        <select v-model="attProject" :disabled="isProjectScope" @change="runPrecheck">
          <option v-if="!isProjectScope" value="all">全部项目</option>
          <option v-for="p in caps.attendanceProjects" :key="p" :value="p">{{ p }}</option>
        </select>
      </label>
      <label class="pe-field"><span>人员类型</span>
        <select v-model="attPersonType" @change="runPrecheck">
          <option v-for="t in ATTENDANCE_EXPORT_TYPES" :key="t.value" :value="t.value">{{ t.label }}</option>
        </select>
      </label>
      <label class="pe-field"><span>打包方式</span>
        <select v-model="attMode" @change="runPrecheck">
          <option value="merged">合并一张表（全部项目含项目列）</option>
          <option value="bundle">全量数据包（每项目一张 Sheet）</option>
        </select>
      </label>
    </div>
    <div class="row" style="margin-top:12px;gap:10px">
      <button class="btn primary" @click="attExport">导出考勤</button>
      <button class="btn" @click="runPrecheck">重新预检</button>
      <span v-if="attLoading" class="hint" style="margin:0">预检中…</span>
    </div>
    <div class="pe-alerts" style="margin-top:10px">
      <div class="pe-alert" :class="attState.level">{{ attState.message }}</div>
      <div class="pe-alert info">只导出已锁定月份；未锁定项目不静默跳过，导出前会列出并确认。全量数据包固定按全部项目打包（项目账号仅本项目）。</div>
    </div>
  </div>

  <div class="card">
    <h3>将生成的文件 <span class="sub">按当前条件与权限列出</span></h3>
    <div class="pe-sheets">
      <div v-for="f in generatedFiles" :key="f.key" class="pe-sheet">
        <div class="pe-sheet-top">
          <b class="exp-file">{{ f.name }}</b>
          <span class="tag" :class="f.tagClass">{{ f.tag }}</span>
        </div>
        <div class="pe-chips"><span v-for="s in f.sheets" :key="s" class="pe-chip">{{ s }}</span></div>
      </div>
    </div>
    <div class="hint">文件名为导出时的默认名称；Sheet 组成随当月数据与权限变化（无数据的类别不会生成 Sheet）。</div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { download, api } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { toast } from '@/utils/toast'
import {
  exportCapabilities, projectExportTarget, attendanceExportTarget, ATTENDANCE_EXPORT_TYPES,
} from './exportLogic'

const auth = useAuthStore()
const ui = useUiStore()
const isAdmin = computed(() => !!(auth.user && auth.user.role === 'admin'))
const isProjectScope = computed(() => !!(auth.user && auth.user.scope === 'project'))

// 权限/范围收口：项目清单、可选人员类型、全公司项是否可用，全部来自这一个对象
const caps = computed(() => exportCapabilities({
  isAdmin: isAdmin.value,
  isProjectScope: isProjectScope.value,
  userProject: auth.user?.project || '',
  projects: auth.projects || [],
}))

const expProj = ref('')
const expType = ref('staff')
const expMode = ref('formula')
const exportModeOptions = ref([
  { value: 'formula', label: '带公式（合计自动重算，可核对）' },
  { value: 'plain', label: '纯数值（固定数值，兼容旧版）' },
])
const attProject = ref('all')
const attPersonType = ref('all')
const attMode = ref('merged')
const attLoading = ref(false)
const attState = ref({ level: 'info', message: '正在预检本月已锁定项目…' })
const salaryArchived = ref(true)

const zipFilename = computed(() => isProjectScope.value
  ? `${caps.value.project}_工资表_${ui.month}.zip`
  : `全部项目工资表_${ui.month}.zip`)

const typedFilename = computed(() => {
  try {
    return projectExportTarget(expType.value, ui.month, expProj.value, isAdmin.value, isProjectScope.value, caps.value.forcedProject).filename
  } catch (e) {
    return ''
  }
})

const generatedFiles = computed(() => {
  const ym = ui.month
  const files = [
    {
      key: 'summary', name: `工资全量数据包_${ym}.xlsx`,
      tag: isProjectScope.value ? '3 类 Sheet' : '5 类 Sheet', tagClass: 'blue',
      sheets: isProjectScope.value ? ['汇总', '本项目明细', '案场人员'] : ['汇总', '各项目明细', '管理人员', '案场人员', '总部人员'],
    },
    {
      key: 'summaryDigest', name: `工资汇总导出_${ym}.xlsx`,
      tag: '汇总版', tagClass: 'blue',
      sheets: isProjectScope.value
        ? ['汇总', '本项目明细', '案场人员汇总']
        : ['汇总', '管理人员汇总', '案场人员汇总', '总部人员汇总', '各项目明细'],
    },
    {
      key: 'zip', name: zipFilename.value, tag: 'ZIP', tagClass: 'gray',
      sheets: [],
    },
    {
      key: 'typed', name: typedFilename.value, tag: '按项目', tagClass: 'gray',
      sheets: [expType.value === 'manager' ? '管理人员工资表' : expType.value === 'case' ? '案场人员工资表' : '工资表'],
    },
  ]
  if (caps.value.canExportCompanyWide) {
    files.push(
      {
        key: 'mgr', name: `管理人员工资表及汇总_${ym}.xlsx`, tag: '2 个 Sheet', tagClass: 'blue',
        sheets: ['管理人员工资表', '管理人员汇总'],
      },
      { key: 'case', name: `案场人员工资表及汇总_${ym}.xlsx`, tag: '2 个 Sheet', tagClass: 'blue', sheets: ['案场人员工资表', '案场人员汇总'] },
      { key: 'hq', name: `总部人员工资表及汇总_${ym}.xlsx`, tag: '2 个 Sheet', tagClass: 'blue', sheets: ['总部人员工资表', '总部人员汇总'] },
    )
  }
  try {
    const att = attendanceExportTarget({
      ym, project: attProject.value, personType: attPersonType.value, mode: attMode.value, isProjectScope: isProjectScope.value,
    })
    files.push({
      key: 'att', name: att.filename, tag: attMode.value === 'bundle' ? '每项目一张 Sheet' : '1 个 Sheet', tagClass: 'blue',
      sheets: [attMode.value === 'bundle' ? '各项目考勤（每项目一 Sheet）' : (attProject.value === 'all' ? '全部项目合并（含项目列）' : '单项目考勤')],
    })
  } catch (e) {
    // 项目账号未绑定项目时没有可导出的考勤文件，不展示假文件名
  }
  return files
})

onMounted(() => {
  expProj.value = caps.value.project
  attProject.value = caps.value.defaultAttendanceProject
  runPrecheck()
  checkSalaryArchive()
  // 导出模式默认值以后端配置为准（config/payroll.php 一行可改）
  api('/api/export/mode').then((r) => {
    if (r && r.default) expMode.value = r.default
    if (r && Array.isArray(r.options) && r.options.length) exportModeOptions.value = r.options
  }).catch(() => {})
})

// 全页只有工资表导出卡里的一个月份控件；改月份后考勤预检同步刷新
watch(() => ui.month, () => { runPrecheck(); checkSalaryArchive() })

// 项目账号导出前先看归档状态，未归档直接给出可见提示，不等到点了才报错
async function checkSalaryArchive() {
  if (!isProjectScope.value) { salaryArchived.value = true; return }
  try {
    const r = await api(`/api/payroll/archive-status?ym=${ui.month}`)
    salaryArchived.value = !!r.archived
  } catch (e) {
    salaryArchived.value = false
  }
}

function go(mode) {
  const ym = ui.month
  const exportMode = expMode.value
  if (isProjectScope.value && !salaryArchived.value) {
    toast('本月薪资总部尚未归档，暂不能导出工资表', false)
    return
  }
  if (mode === 'summary') {
    download(`/api/export/summary?ym=${ym}&mode=${exportMode}`, `工资全量数据包_${ym}.xlsx`)
  } else if (mode === 'summaryDigest') {
    download(`/api/export/summary-digest?ym=${ym}&mode=${exportMode}`, `工资汇总导出_${ym}.xlsx`)
  } else if (mode === 'projectsAll') {
    download(`/api/export/projects_all?ym=${ym}&mode=${exportMode}`, zipFilename.value)
  } else if (mode === 'projectTyped') {
    try {
      const target = projectExportTarget(
        expType.value, ym, expProj.value, isAdmin.value, isProjectScope.value, caps.value.forcedProject, exportMode,
      )
      download(target.url, target.filename)
    } catch (e) {
      toast(e.message || '导出失败', false)
    }
  } else if (mode === 'hqAll') {
    download(`/api/export/hq-staff?ym=${ym}&mode=${exportMode}`, `总部人员工资表及汇总_${ym}.xlsx`)
  } else if (mode === 'caseAll') {
    download(`/api/export/case-staff?ym=${ym}&mode=${exportMode}`, `案场人员工资表及汇总_${ym}.xlsx`)
  } else if (mode === 'mgrAll') {
    download(`/api/export/managers-bundle?ym=${ym}&mode=${exportMode}`, `管理人员工资表及汇总_${ym}.xlsx`)
  }
}

function attTarget() {
  return attendanceExportTarget({
    ym: ui.month,
    project: attProject.value,
    personType: attPersonType.value,
    mode: attMode.value,
    isProjectScope: isProjectScope.value,
  })
}

// 只读预检：拿到已锁定/未锁定项目，直接展示在页面上（不再等到点导出才弹窗）
async function runPrecheck() {
  attLoading.value = true
  try {
    const info = await api(attTarget().previewUrl)
    const exported = info.exported || []
    const skipped = info.skipped_unlocked || []
    if (!exported.length) {
      attState.value = {
        level: 'danger',
        message: skipped.length ? `本月考勤未锁定，无法导出：${skipped.join('、')}` : '没有符合条件的已锁定考勤数据',
      }
    } else if (skipped.length) {
      attState.value = {
        level: 'warn',
        message: `可导出 ${exported.length} 个项目；以下未锁定将跳过：${skipped.join('、')}`,
      }
    } else {
      attState.value = { level: 'ok', message: `${exported.length} 个项目考勤已锁定，可导出` }
    }
    return { exported, skipped }
  } catch (e) {
    attState.value = { level: 'danger', message: e.message || '预检失败，请稍后重试' }
    return null
  } finally {
    attLoading.value = false
  }
}

// 导出前再确认一次（预检结果可能已被其他账号改动），未锁定项目显式提示，不静默跳过
async function attExport() {
  let target
  try {
    target = attTarget()
  } catch (e) {
    toast(e.message || '导出参数错误', false)
    return
  }
  const result = await runPrecheck()
  if (!result) return
  if (!result.exported.length) {
    toast(attState.value.message, false)
    return
  }
  if (result.skipped.length) {
    const msg = `以下项目本月考勤未锁定，将不导出：\n${result.skipped.join('、')}\n\n是否继续导出其余项目？`
    if (!confirm(msg)) return
  }
  download(target.url, target.filename)
}
</script>

<style scoped>
.exp-mode { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin: 0 0 12px; padding: 9px 12px; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-card); }
.exp-mode-label { font-size: 12px; font-weight: 600; color: var(--text-2); }
.exp-mode-opt { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; cursor: pointer; }
.pe-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }
.card-head { display: flex; align-items: center; gap: 12px; flex-wrap: nowrap; margin-bottom: 8px; }
.card-head h3 { margin: 0; white-space: nowrap; }
.month-field { flex: 0 0 auto; min-width: 150px; max-width: 190px; }
@media (max-width: 768px) { .card-head { flex-wrap: wrap; } .card-head h3 { white-space: normal; } }
.pe-field { display: flex; flex-direction: column; gap: 5px; font-size: 12px; color: var(--text-2); }
.pe-field select, .pe-field input { width: 100%; }
.pe-alerts { display: flex; flex-direction: column; gap: 8px; }
.pe-alert { padding: 9px 12px; border-radius: 7px; font-size: 12.5px; line-height: 1.6; border: 1px solid transparent; }
.pe-alert.info { background: var(--info-bg); border-color: #c2d8ff; color: var(--brand-700); }
.pe-alert.ok { background: var(--success-bg); border-color: #c4efcd; color: #0e8a22; }
.pe-alert.warn { background: var(--warning-bg); border-color: #f6dfae; color: #8a5a00; }
.pe-alert.danger { background: var(--danger-bg); border-color: #fbc9c9; color: #c42020; }
.pe-sheets { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 12px; }
.pe-sheet { border: 1px solid var(--border); border-radius: 8px; padding: 12px; background: var(--bg-card); }
.pe-sheet-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.pe-chips { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 8px; }
.pe-chip { font-size: 11px; background: var(--bg-subtle); border: 1px solid var(--divider); border-radius: 5px; padding: 1px 6px; color: var(--text-2); }
.exp-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 12px; }
.exp-item { display: flex; flex-direction: column; gap: 8px; border: 1px solid var(--border); border-radius: 8px; padding: 14px; background: var(--bg-card); }
.exp-item-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; font-size: 13.5px; }
.exp-params { display: flex; gap: 8px; }
.exp-params .pe-field { flex: 1; }
.exp-desc { font-size: 12px; color: var(--text-3); line-height: 1.65; flex: 1; }
.exp-foot { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: auto; }
.exp-foot .hint { margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.exp-file { font-size: 12.5px; word-break: break-all; }
</style>
