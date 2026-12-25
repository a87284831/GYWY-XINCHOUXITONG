// hr 页组纯逻辑（复刻旧版 app.js 对应函数，供组件与单测共用）

// 复刻 renderSummary 的合计口径（app.js:698-704）
export function summaryTotals(items) {
  const t = {
    headcount: 0, base_headcount: 0, manager_headcount: 0, case_headcount: 0,
    base_gross: 0, manager_gross: 0, case_gross: 0,
    base_net: 0, manager_net: 0, case_net: 0,
    gross: 0, net: 0, month_budget: 0, annual_budget: 0,
    ytd_base_gross: 0, ytd_manager_gross: 0, ytd_case_gross: 0, ytd_gross: 0,
  }
  for (const it of items) {
    t.headcount += it.headcount || 0
    t.base_headcount += it.base_headcount || 0
    t.manager_headcount += it.manager_headcount || 0
    t.case_headcount += it.case_headcount || 0
    t.base_gross += it.base_gross || 0
    t.manager_gross += it.manager_gross || 0
    t.case_gross += it.case_gross || 0
    t.base_net += it.base_net || 0
    t.manager_net += it.manager_net || 0
    t.case_net += it.case_net || 0
    t.gross += it.gross || 0
    t.net += it.net || 0
    t.month_budget += it.month_budget || 0
    t.annual_budget += it.annual_budget || 0
    t.ytd_base_gross += it.ytd_base_gross || 0
    t.ytd_manager_gross += it.ytd_manager_gross || 0
    t.ytd_case_gross += it.ytd_case_gross || 0
    t.ytd_gross += it.ytd_gross || 0
  }
  for (const k of ['base_gross', 'manager_gross', 'case_gross', 'base_net', 'manager_net', 'case_net',
    'gross', 'net', 'month_budget', 'annual_budget', 'ytd_base_gross', 'ytd_manager_gross', 'ytd_case_gross', 'ytd_gross']) {
    t[k] = Math.round(t[k] * 100) / 100
  }
  t.month_rate = t.month_budget > 0 ? t.gross / t.month_budget : 0
  t.annual_rate = t.annual_budget > 0 ? t.ytd_gross / t.annual_budget : 0
  return t
}

// 微调字段定义（复刻 ADJUST_FIELDS / FIELD_CN，app.js:1184-1189、1263-1268）
export const ADJUST_GROUPS = [
  ['req_att', 'act_att', 'perf_att', 'coef'],
  ['night', 'meal', 'title_sub', 'reward', 'backpay', 'welfare'],
  ['punish', 'late_d', 'miss_d', 'other_d', 'uniform_d'],
  ['pen', 'med', 'une', 'house', 'big'],
  ['spec_rent', 'spec_loan', 'spec_child', 'spec_elder', 'spec_edu', 'spec_baby'],
  ['actual_tax', 'tax_diff'],
]
export const FIELD_CN = {
  night: '夜班/话费补贴', meal: '餐补', title_sub: '其他补贴', reward: '月度奖励', backpay: '补发工资', welfare: '已发福利(计税不发现金)',
  punish: '月度扣罚', late_d: '迟到早退扣款', miss_d: '缺卡扣款', other_d: '其他扣款', uniform_d: '工装扣款',
  pen: '养老保险', med: '医疗保险', une: '失业保险', house: '公积金', big: '大病', coef: '绩效系数',
  req_att: '应出勤', act_att: '实际出勤', perf_att: '绩效计薪出勤', actual_tax: '本月实缴个税', tax_diff: '个税补差(±计实发)',
  spec_rent: '租房租金', spec_loan: '住房贷款利息', spec_child: '子女教育', spec_elder: '赡养老人',
  spec_edu: '继续教育', spec_baby: '婴幼儿照护', remark: '备注',
}
const SPEC_FIELDS = ['spec_rent', 'spec_loan', 'spec_child', 'spec_elder', 'spec_edu', 'spec_baby']

// 复刻 saveAdjust 的差异收集（app.js:1301-1328）：
// - 普通字段：空输入跳过、非数字跳过、与现值差异 >0.001 才计入
// - 专项附加六项：始终全量收集（空按 0），任一项有变化则六项整体回传
// - remark：与现值不同才计入；reason 不入 changes
export function computeAdjustChanges(row, values, remark) {
  const changes = {}
  let specChanged = false
  const specAll = {}
  for (const group of ADJUST_GROUPS) {
    for (const f of group) {
      const raw = values[f]
      if (raw === undefined) continue
      if (SPEC_FIELDS.includes(f)) {
        const sv = raw === '' ? 0 : (parseFloat(raw) || 0)
        specAll[f] = sv
        if (Math.abs(sv - Number(row[f] || 0)) > 0.001) specChanged = true
        continue
      }
      if (raw === '') continue
      const v = parseFloat(raw)
      if (isNaN(v)) continue
      if (Math.abs(v - Number(row[f] || 0)) > 0.001) changes[f] = v
    }
  }
  if (specChanged) Object.assign(changes, specAll)
  if (remark !== undefined && remark !== null && remark !== '' && remark !== (row.remark || '')) changes.remark = remark
  return changes
}

// 合计字段与表格列顺序对应（复刻 payTotalHtml，app.js:1218-1231）
const TOTAL_FIELDS = ['base_pay', 'perf_pay', 'sick_pay', 'night', 'meal', 'title_sub', 'reward', 'backpay', 'welfare',
  'punish', 'late_d', 'miss_d', 'other_d', 'uniform_d', 'gross', 'soc_total', 'spec_total', 'actual_tax', 'tax_diff', 'net']

export function payTotalRow(rows) {
  const sums = {}
  for (const f of TOTAL_FIELDS) sums[f] = rows.reduce((s, r) => s + (Number(r[f]) || 0), 0)
  return { count: rows.length, sums }
}

// 精简视图「补贴/扣款」列：加项与扣项的字段清单（顺序即明细展示顺序）
export const SUBSIDY_FIELDS = [
  ['night', '夜班/话费'], ['meal', '餐补'], ['title_sub', '其他补贴'],
  ['reward', '奖励'], ['backpay', '补发工资'], ['welfare', '已发福利'],
]
export const DEDUCT_FIELDS = [
  ['punish', '扣罚'], ['late_d', '迟早扣'], ['miss_d', '缺卡扣'],
  ['other_d', '其他扣'], ['uniform_d', '工装扣'],
]

/** 某行补贴奖励合计（不含扣项） */
export function subsidyTotal(row) {
  return SUBSIDY_FIELDS.reduce((s, [f]) => s + (Number(row?.[f]) || 0), 0)
}

/** 某行扣款合计（正数表示扣了多少钱） */
export function deductTotal(row) {
  return DEDUCT_FIELDS.reduce((s, [f]) => s + (Number(row?.[f]) || 0), 0)
}

/** 精简视图「补贴/扣款」列值：补贴奖励 − 扣款，为 0 时表示该项无发生 */
export function subsidyDeductionNet(row) {
  return Math.round((subsidyTotal(row) - deductTotal(row)) * 100) / 100
}

/** 非零的补贴/扣款明细（命中行展开前的悬停提示），扣项以负数呈现 */
export function subsidyDeductionBreakdown(row) {
  const out = []
  for (const [f, label] of SUBSIDY_FIELDS) {
    const v = Number(row?.[f]) || 0
    if (v !== 0) out.push({ field: f, label, amount: v })
  }
  for (const [f, label] of DEDUCT_FIELDS) {
    const v = Number(row?.[f]) || 0
    if (v !== 0) out.push({ field: f, label, amount: -v })
  }
  return out
}

// 复刻 payDeptOptions（app.js:1233-1237）
export function payDeptOptions(rows, project) {
  const list = rows.filter((r) => !project || r.project === project)
    .map((r) => r.department || '').filter((d) => d !== '')
  return Array.from(new Set(list))
}

// 复刻 filterPayroll 的行筛选（app.js:1247-1250）
export function filterPayRows(rows, project, dept) {
  return rows.filter((r) => (!project || r.project === project) && (!dept || (r.department || '') === dept))
}

/**
 * 上方「核算项目」勾选 → 下方「项目筛选」默认联动：
 * 只勾选 1 个有效项目时筛选跟随该项目；勾选多个或未勾选时回到「全部项目」('')。
 */
export function calcProjectFilterValue(calcProjects, validProjects) {
  const sel = (calcProjects || []).filter((p) => (validProjects || []).includes(p))
  return sel.length === 1 ? sel[0] : ''
}

/** 总部载体项目名（兼容历史两种写法）：员工核算/项目工资表不参与。
 *  注意：双名兼容是有意设计，勿单方面删除；后端 App\Services\PayrollCalculator::HQ_PROJECT
 *  目前只认「物业公司总部」，若将来真的出现名为「物业总部」的项目，需同步后端判定。 */
export const HQ_PROJECT_NAMES = ['物业公司总部', '物业总部']

export function isHqProject(name) {
  return HQ_PROJECT_NAMES.includes(String(name || '').trim())
}

/** 员工核算可选项目：排除总部载体项目 */
export function staffProjectOptions(projects) {
  return (projects || []).filter((p) => !isHqProject(p))
}

/** 已上传考勤（有考勤数据）且尚未核算的项目 */
export function uploadedPendingProjects(list) {
  return (list || []).filter((p) => p && p.has_data && !p.calculated)
}

// ---------------- 季度绩效 ----------------

const QUARTER_END_MONTHS = [4, 7, 10, 1]
const HALF_YEAR_END_MONTHS = [7, 1]

/** 判断 ym 是否季度末月 */
export function isQuarterEndMonth(ym) {
  const m = Number((ym || '').slice(5, 7))
  return QUARTER_END_MONTHS.includes(m)
}

/** 判断 ym 是否半年度末月（7月/1月） */
export function isHalfYearEndMonth(ym) {
  const m = Number((ym || '').slice(5, 7))
  return HALF_YEAR_END_MONTHS.includes(m)
}

/** 根据核算月返回季度/半年度标识（1月归上年 Q4/H2） */
export function periodKeys(ym) {
  const y = Number((ym || '').slice(0, 4))
  const m = Number((ym || '').slice(5, 7))
  const map = {
    4: { q: `${y}-Q1`, h: null },
    7: { q: `${y}-Q2`, h: `${y}-H1` },
    10: { q: `${y}-Q3`, h: null },
    1: { q: `${y - 1}-Q4`, h: `${y - 1}-H2` },
  }
  return map[m] || { q: null, h: null }
}

/** 生成录入按钮文案 */
export function coefEntryLabel(ym) {
  const { q, h } = periodKeys(ym)
  if (!q) return ''
  return h ? `录入 ${q} 季度 + ${h} 半年度系数` : `录入 ${q} 季度系数`
}

// ---------------- 数据缺口防护（Task 4 纯函数） ----------------

/** 判断是否为 0 工资/负工资行（用于表格高亮）。
 * net 缺失 → Number(undefined)=NaN<=0 为 false（避免误伤）；row 为 null/undefined → false（防御性）。 */
export function isZeroPayRow(row) {
  if (row == null) return false
  return Number(row.net) <= 0
}

/**
 * 将 missing 与 warnings 两组合并扁平，按 level 分组。
 * 无 level 键一律归 info（前向兼容旧条目）。danger/info 各自保持原始相对顺序。
 * @returns {{ danger: Array, info: Array }}
 */
export function groupNotices(missing, warnings) {
  const all = [...(missing || []), ...(warnings || [])]
  const danger = []
  const info = []
  for (const e of all) {
    if (e && e.level === 'danger') danger.push(e)
    else info.push(e)
  }
  return { danger, info }
}

/**
 * 组装核算结果提示卡片（ResultNotice.vue）数据：
 * 头部标题 + 核算人数 + 分级明细（danger/info）+ 跳过名单。
 * kind：danger 非空为 'warn'（需处理后重新核算），否则 'ok'。
 */
export function buildCalcNotice({ title, count = 0, skipped = [], missing = [], warnings = [], removed = [] }) {
  const { danger, info } = groupNotices(missing, warnings)
  // 工资行被移除的人（调项目/离职/无考勤）置顶提醒：不提示的话，调项目后重算原项目会静默丢行、易漏发
  const removedList = Array.isArray(removed) ? removed : []
  if (removedList.length) {
    const names = removedList.map((r) => `${r.name}（${r.project}）`).join('、')
    info.unshift({
      level: 'info', name: '工资行移除提醒', project: '',
      reason: `本次重算移除了 ${removedList.length} 人的原工资行：${names}。若这些人已调出，请记得核算其调入项目，避免漏发。`,
    })
  }
  return {
    title,
    count: count || 0,
    kind: danger.length ? 'warn' : 'ok',
    danger,
    info,
    skipped: Array.isArray(skipped) ? skipped : [],
  }
}

/**
 * 生成归档前异常确认文案。
 * 首行：「以下 N 条薪资异常未处理：」；每条一行：「姓名（项目）：reason」（project 为空则只写「姓名：reason」）；
 * 末行固定：「确认仍要归档吗？忽略异常可能导致错误工资发放。」
 */
export function archiveBlockerText(blockers) {
  const list = Array.isArray(blockers) ? blockers : []
  const lines = [`以下 ${list.length} 条薪资异常未处理：`]
  for (const b of list) {
    const name = b && b.name != null ? b.name : ''
    const project = b && b.project != null ? b.project : ''
    const reason = b && b.reason != null ? b.reason : ''
    const head = project ? `${name}（${project}）` : name
    lines.push(`${head}：${reason}`)
  }
  lines.push('确认仍要归档吗？忽略异常可能导致错误工资发放。')
  return lines.join('\n')
}

/** 微调日志数值展示：null/undefined 按 0；去掉多余尾零（100.00 → 100，0.80 → 0.8） */
function logNum(v) {
  if (v === null || v === undefined || v === '') return '0'
  const n = Number(v)
  return Number.isFinite(n) ? String(n) : String(v)
}

/**
 * 微调日志 changes 数组（[{field, old, new}]）拆成结构化变更项，供标签式渲染：
 * 返回 [{label, old, new}]；备注按文本处理（空串显示 (空)）。
 */
export function logChangeItems(changes) {
  if (!Array.isArray(changes) || !changes.length) return []
  return changes.map((c) => {
    const label = FIELD_CN[c.field] || c.field
    if (c.field === 'remark') {
      const old = c.old === null || c.old === undefined || c.old === '' ? '(空)' : String(c.old)
      return { label, old, new: c.new ? String(c.new) : '(空)' }
    }
    return { label, old: logNum(c.old), new: logNum(c.new) }
  })
}

/**
 * 微调日志 changes 数组（[{field, old, new}]）渲染为单行文本：
 * 数字字段「中文名: 旧 → 新」；备注字段展示文本；多字段中文分号连接。
 */
export function formatLogChanges(changes) {
  return logChangeItems(changes).map((c) => `${c.label}: ${c.old} → ${c.new}`).join('；')
}

/**
 * 调整前/后实发对比：delta = 调整后 - 调整前（两位小数），dir 供涨跌着色。
 * 旧日志没有 row_before 时 before 为 null（仅展示调整后实发）。
 */
export function logNetCompare(rowBefore, rowAfter) {
  const parse = (v) => {
    if (v === null || v === undefined || v === '') return null
    const n = Number(v)
    return Number.isFinite(n) ? n : null
  }
  const before = parse(rowBefore && rowBefore.net)
  const after = parse(rowAfter && rowAfter.net)
  let delta = null
  let dir = ''
  if (before !== null && after !== null) {
    delta = Math.round((after - before) * 100) / 100
    dir = delta > 0 ? 'up' : delta < 0 ? 'down' : 'flat'
  }
  return { before, after, delta, dir }
}

/** 日志时间：'2026-10-06 16:34:44' → '2026-10-06 16:34' */
export function formatLogTime(ts) {
  return ts ? String(ts).slice(0, 16) : ''
}

/**
 * 微调日志按上方「项目筛选」过滤：project 为空 = 全部项目；
 * 过滤后再截取最新 limit 条（后端已按时间倒序）。
 */
export function filterAdjustLogs(logs, project, limit = 50) {
  const list = Array.isArray(logs) ? logs : []
  const filtered = project ? list.filter((l) => (l && l.project) === project) : list
  return Number.isFinite(limit) && limit > 0 ? filtered.slice(0, limit) : filtered
}

/**
 * 微调按钮禁用原因（问题5）：返回 null 表示可微调，否则返回给用户的明确提示。
 * 已锁定优先于角色判断（锁定状态对任何角色都禁止微调）。
 */
export function adjustDisabledReason(archived, isAdmin, isProjectScope = false) {
  if (archived) return '工资已核定锁定：如需微调请先由管理员解锁归档'
  if (!isAdmin && !isProjectScope) return '无薪资微调权限，需总部管理员或项目账号操作'
  return null
}

/**
 * 重新核算命中归档保护（HTTP 409 need_confirm）时的二次确认文案：
 * 后端错误说明 + 锁定名单预览（最多 8 人）+ 总数。
 */
export function lockedRecalcConfirmText(payload) {
  const error = (payload && payload.error) || '所选范围内存在已核定锁定的工资数据，确认强制重算？'
  const locked = Array.isArray(payload && payload.locked) ? payload.locked : []
  if (!locked.length) return error
  const PREVIEW = 8
  const head = locked.slice(0, PREVIEW).map((p) => `${p.name || ('#' + p.staff_id)}（${p.project || '-'}）`).join('、')
  const tail = locked.length > PREVIEW ? `等共 ${locked.length} 人` : `（共 ${locked.length} 人）`
  return `${error}\n锁定名单：${head}${tail}\n\n点击"确定"强制重算（锁定行的手工微调将被公式结果覆盖）。`
}
