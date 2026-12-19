import { describe, it, expect } from 'vitest'
import {
  summaryTotals, computeAdjustChanges, payTotalRow, payDeptOptions, filterPayRows, calcProjectFilterValue,
  isZeroPayRow, groupNotices, buildCalcNotice, archiveBlockerText, formatLogChanges, formatLogTime,
  logChangeItems, logNetCompare, filterAdjustLogs,
  adjustDisabledReason, lockedRecalcConfirmText,
  subsidyTotal, deductTotal, subsidyDeductionNet, subsidyDeductionBreakdown,
  isHqProject, staffProjectOptions, uploadedPendingProjects,
} from './payrollLogic'

describe('summaryTotals（复刻 renderSummary 合计口径）', () => {
  it('累加各项目数值并按预算计算执行率', () => {
    const items = [
      { headcount: 10, gross: 1000, net: 800, month_budget: 2000, annual_budget: 24000, ytd_gross: 4000 },
      { headcount: 5, gross: 500, net: 400, month_budget: 0, annual_budget: 6000, ytd_gross: 1000 },
    ]
    const t = summaryTotals(items)
    expect(t.headcount).toBe(15)
    expect(t.gross).toBe(1500)
    expect(t.net).toBe(1200)
    expect(t.month_budget).toBe(2000)
    expect(t.annual_budget).toBe(30000)
    expect(t.ytd_gross).toBe(5000)
    expect(t.month_rate).toBeCloseTo(0.75)
    expect(t.annual_rate).toBeCloseTo(5000 / 30000)
  })

  it('预算为 0 时执行率按 0 显示', () => {
    const t = summaryTotals([{ headcount: 1, gross: 100, net: 80, month_budget: 0, annual_budget: 0, ytd_gross: 100 }])
    expect(t.month_rate).toBe(0)
    expect(t.annual_rate).toBe(0)
  })

  it('空列表执行率为 0', () => {
    const t = summaryTotals([])
    expect(t.headcount).toBe(0)
    expect(t.month_rate).toBe(0)
  })
})

describe('computeAdjustChanges（复刻 saveAdjust 差异收集）', () => {
  const baseRow = {
    staff_id: 7, req_att: 22, act_att: 21, perf_att: 21, coef: 1,
    night: 100, meal: 200, title_sub: 0, reward: 0, welfare: 0,
    punish: 0, late_d: 0, miss_d: 0, other_d: 0, uniform_d: 0,
    pen: 300, med: 100, une: 20, house: 200, big: 10,
    spec_rent: 0, spec_loan: 0, spec_child: 1000, spec_elder: 0, spec_edu: 0, spec_baby: 0,
    actual_tax: 50, remark: '',
  }

  it('仅收集发生变化的数值字段（空输入跳过）', () => {
    const values = { req_att: '21', night: '150', meal: '', coef: '1' }
    const changes = computeAdjustChanges(baseRow, values, '')
    expect(changes).toEqual({ req_att: 21, night: 150 })
  })

  it('任一专项附加变化时六项全量回传（空按 0）', () => {
    const values = { spec_child: '1500', spec_rent: '', spec_loan: '', spec_elder: '', spec_edu: '', spec_baby: '' }
    const changes = computeAdjustChanges(baseRow, values, '')
    expect(changes).toEqual({
      spec_rent: 0, spec_loan: 0, spec_child: 1500, spec_elder: 0, spec_edu: 0, spec_baby: 0,
    })
  })

  it('专项附加无变化时不回传任何专项字段', () => {
    const values = { spec_child: '1000', night: '80' }
    const changes = computeAdjustChanges(baseRow, values, '')
    expect(changes).toEqual({ night: 80 })
  })

  it('remark 变化时纳入 changes', () => {
    const changes = computeAdjustChanges(baseRow, {}, '备注更新')
    expect(changes.remark).toBe('备注更新')
  })

  it('无任何变化返回空对象', () => {
    const values = { req_att: '22', night: '100' }
    const changes = computeAdjustChanges(baseRow, values, '')
    expect(changes).toEqual({})
  })

  it('reason 为空时由调用方处理——本函数只负责差异（reason 不入 changes）', () => {
    const changes = computeAdjustChanges(baseRow, { night: '80' }, '', '数据修正')
    expect(changes).toEqual({ night: 80 })
    expect(changes.reason).toBeUndefined()
  })

  it('非数字输入跳过', () => {
    const changes = computeAdjustChanges(baseRow, { night: 'abc' }, '')
    expect(changes).toEqual({})
  })
})

describe('payTotalRow（复刻 payTotalHtml 合计列）', () => {
  it('按字段求和并返回列位置映射', () => {
    const rows = [
      { base_pay: 1000, perf_pay: 200, sick_pay: 50, night: 10, meal: 20, title_sub: 1, reward: 5, welfare: 2, punish: 3, late_d: 4, miss_d: 5, other_d: 6, uniform_d: 7, gross: 1200, soc_total: 300, spec_total: 1000, actual_tax: 20, net: 880 },
      { base_pay: 500, perf_pay: 100, sick_pay: 0, night: 0, meal: 0, title_sub: 0, reward: 0, welfare: 0, punish: 0, late_d: 0, miss_d: 0, other_d: 0, uniform_d: 0, gross: 600, soc_total: 150, spec_total: 1000, actual_tax: 5, net: 445 },
    ]
    const t = payTotalRow(rows)
    expect(t.count).toBe(2)
    expect(t.sums.base_pay).toBe(1500)
    expect(t.sums.gross).toBe(1800)
    expect(t.sums.net).toBe(1325)
    expect(t.sums.spec_total).toBe(2000)
  })

  it('空行合计为 0', () => {
    const t = payTotalRow([])
    expect(t.count).toBe(0)
    expect(t.sums.gross).toBe(0)
  })
})

describe('补贴/扣款（精简视图单列口径）', () => {
  const row = {
    night: 200, meal: 300, title_sub: 0, reward: 500, backpay: 0, welfare: 100,
    punish: 50, late_d: 20, miss_d: 0, other_d: 0, uniform_d: 30,
  }

  it('补贴合计 = 六项加项之和', () => {
    expect(subsidyTotal(row)).toBe(1100)
  })

  it('扣款合计 = 五项扣项之和（正数）', () => {
    expect(deductTotal(row)).toBe(100)
  })

  it('净额 = 补贴合计 − 扣款合计', () => {
    expect(subsidyDeductionNet(row)).toBe(1000)
  })

  it('净额为负表示扣款多于补贴', () => {
    expect(subsidyDeductionNet({ punish: 500, meal: 100 })).toBe(-400)
  })

  it('全部为空/缺失时净额为 0（界面显示浅灰破折号）', () => {
    expect(subsidyDeductionNet({})).toBe(0)
    expect(subsidyDeductionNet(null)).toBe(0)
    expect(subsidyDeductionNet({ night: 0, meal: 0, reward: 0 })).toBe(0)
  })

  it('明细只列非零项，扣项以负数呈现且顺序固定', () => {
    const list = subsidyDeductionBreakdown(row)
    expect(list.map((x) => x.label)).toEqual(['夜班/话费', '餐补', '奖励', '已发福利', '扣罚', '迟早扣', '工装扣'])
    expect(list[4].amount).toBe(-50)
    expect(subsidyDeductionBreakdown({})).toEqual([])
  })

  it('净额保留两位小数，避免浮点误差', () => {
    expect(subsidyDeductionNet({ meal: 0.1, night: 0.2 })).toBe(0.3)
  })
})

describe('payDeptOptions（复刻部门下拉选项来源）', () => {
  it('按项目过滤并去重、剔除空部门', () => {
    const rows = [
      { project: 'A', department: '客服部' },
      { project: 'A', department: '客服部' },
      { project: 'A', department: '' },
      { project: 'B', department: '工程部' },
    ]
    expect(payDeptOptions(rows, 'A')).toEqual(['客服部'])
    expect(payDeptOptions(rows, '')).toEqual(['客服部', '工程部'])
  })
})

describe('filterPayRows（复刻项目+部门筛选）', () => {
  const rows = [
    { project: 'A', department: '客服部' },
    { project: 'A', department: '工程部' },
    { project: 'B', department: '客服部' },
  ]
  it('仅项目筛选', () => {
    expect(filterPayRows(rows, 'A', '')).toHaveLength(2)
  })
  it('项目+部门联合筛选', () => {
    expect(filterPayRows(rows, 'A', '客服部')).toHaveLength(1)
  })
  it('无筛选返回全部', () => {
    expect(filterPayRows(rows, '', '')).toHaveLength(3)
  })
})

describe('isZeroPayRow（0 工资/负工资行高亮判断）', () => {
  it('net 为 0 时高亮', () => {
    expect(isZeroPayRow({ net: 0 })).toBe(true)
  })
  it('net 为负数时高亮', () => {
    expect(isZeroPayRow({ net: -120.5 })).toBe(true)
  })
  it('net 为正数时不高亮', () => {
    expect(isZeroPayRow({ net: 0.01 })).toBe(false)
  })
  it('net 缺失时不高亮（避免误伤）', () => {
    expect(isZeroPayRow({})).toBe(false)
  })
  it('row 为 null 时不高亮（防御性）', () => {
    expect(isZeroPayRow(null)).toBe(false)
  })
})

describe('groupNotices（缺失/警告条目按 level 分组）', () => {
  it('danger 与 info 各归其组并保持原顺序', () => {
    const missing = [{ name: 'A', project: 'P', reason: 'r1', level: 'danger' }]
    const warnings = [{ name: 'B', project: 'P', reason: 'r2', level: 'info' }]
    const { danger, info } = groupNotices(missing, warnings)
    expect(danger).toHaveLength(1)
    expect(danger[0].name).toBe('A')
    expect(info).toHaveLength(1)
    expect(info[0].name).toBe('B')
  })

  it('无 level 键的旧条目一律归 info', () => {
    const { danger, info } = groupNotices([], [{ name: 'C', reason: 'r3' }])
    expect(danger).toEqual([])
    expect(info).toHaveLength(1)
    expect(info[0].name).toBe('C')
  })

  it('空入参返回两个空数组', () => {
    const { danger, info } = groupNotices([], [])
    expect(danger).toEqual([])
    expect(info).toEqual([])
  })

  it('danger 两条按输入顺序排列', () => {
    const missing = [
      { name: 'D1', project: 'P', reason: 'r1', level: 'danger' },
      { name: 'D2', project: 'P', reason: 'r2', level: 'danger' },
    ]
    const { danger } = groupNotices(missing, [])
    expect(danger.map((x) => x.name)).toEqual(['D1', 'D2'])
  })
})

describe('buildCalcNotice（核算结果卡片数据组装）', () => {
  it('无异常无提示时 kind=ok，danger/info 为空数组', () => {
    const n = buildCalcNotice({ title: '2026-09 员工核算完成', count: 35 })
    expect(n.kind).toBe('ok')
    expect(n.danger).toEqual([])
    expect(n.info).toEqual([])
    expect(n.count).toBe(35)
    expect(n.title).toBe('2026-09 员工核算完成')
  })

  it('danger 存在时 kind=warn；info/danger 分级透传', () => {
    const n = buildCalcNotice({
      title: 't',
      count: 42,
      missing: [{ name: '王帅山', project: '新沂春暖花开', reason: '绩效系数缺失', level: 'danger' }],
      warnings: [{ name: '孔祥坤', project: '定陶', reason: '实发工资 ≤ 0', level: 'info' }],
    })
    expect(n.kind).toBe('warn')
    expect(n.danger).toHaveLength(1)
    expect(n.danger[0].name).toBe('王帅山')
    expect(n.info).toHaveLength(1)
    expect(n.info[0].name).toBe('孔祥坤')
  })

  it('仅 info 提示（含无 level 旧条目）时 kind 仍为 ok', () => {
    const n = buildCalcNotice({ title: 't', count: 3, warnings: [{ name: 'C', reason: 'r3' }] })
    expect(n.kind).toBe('ok')
    expect(n.info).toHaveLength(1)
  })

  it('skipped 透传为数组；未传时为空数组', () => {
    expect(buildCalcNotice({ title: 't', count: 1, skipped: ['陈辉'] }).skipped).toEqual(['陈辉'])
    expect(buildCalcNotice({ title: 't', count: 1 }).skipped).toEqual([])
  })
})

describe('archiveBlockerText（归档确认文案）', () => {
  it('单条带项目：首行条数 + 姓名（项目）：reason + 末尾确认句', () => {
    const text = archiveBlockerText([{ name: '张三', project: '测试项目', reason: '缺系数' }])
    expect(text).toContain('以下 1 条薪资异常未处理：')
    expect(text).toContain('张三（测试项目）：缺系数')
    expect(text).toContain('确认仍要归档吗？忽略异常可能导致错误工资发放。')
  })

  it('project 为空时只写姓名：reason（不带括号）', () => {
    const text = archiveBlockerText([{ name: '李四', project: '', reason: '缺基数' }])
    expect(text).toContain('李四：缺基数')
    expect(text).not.toContain('（')
  })

  it('空数组：含「以下 0 条」+ 末尾确认句', () => {
    const text = archiveBlockerText([])
    expect(text).toContain('以下 0 条薪资异常未处理：')
    expect(text).toContain('确认仍要归档吗？忽略异常可能导致错误工资发放。')
  })
})

describe('formatLogChanges（微调日志字段变化文本）', () => {
  it('单字段：中文名 + 旧值→新值', () => {
    const text = formatLogChanges([{ field: 'reward', old: 0, new: 100 }])
    expect(text).toBe('月度奖励: 0 → 100')
  })

  it('多字段用中文分号连接，保持后端给定顺序', () => {
    const text = formatLogChanges([
      { field: 'actual_tax', old: 180, new: 198 },
      { field: 'miss_d', old: 0, new: 30 },
    ])
    expect(text).toBe('本月实缴个税: 180 → 198；缺卡扣款: 0 → 30')
  })

  it('旧值为 null/undefined 按 0 展示（首次微调）', () => {
    expect(formatLogChanges([{ field: 'meal', old: null, new: 200 }])).toBe('餐补: 0 → 200')
    expect(formatLogChanges([{ field: 'meal', new: 200 }])).toBe('餐补: 0 → 200')
  })

  it('数值去掉多余尾零但保留必要小数', () => {
    expect(formatLogChanges([{ field: 'coef', old: 1, new: 0.8 }])).toBe('绩效系数: 1 → 0.8')
  })

  it('备注字段展示文本新旧值', () => {
    expect(formatLogChanges([{ field: 'remark', old: '', new: '已沟通' }])).toBe('备注: (空) → 已沟通')
  })

  it('空变化返回空串', () => {
    expect(formatLogChanges([])).toBe('')
    expect(formatLogChanges(null)).toBe('')
  })
})

describe('formatLogTime（微调日志时间展示）', () => {
  it('去掉秒，保留到分钟', () => {
    expect(formatLogTime('2026-10-06 16:34:44')).toBe('2026-10-06 16:34')
  })
  it('空值安全返回空串', () => {
    expect(formatLogTime('')).toBe('')
    expect(formatLogTime(null)).toBe('')
  })
})

describe('logChangeItems（微调日志标签式变更项）', () => {
  it('数字字段：中文名 + 去尾零字符串', () => {
    expect(logChangeItems([{ field: 'reward', old: 0, new: 100 }]))
      .toEqual([{ label: '月度奖励', old: '0', new: '100' }])
  })
  it('备注字段按文本处理，空值显示 (空)', () => {
    expect(logChangeItems([{ field: 'remark', old: '', new: '已沟通' }]))
      .toEqual([{ label: '备注', old: '(空)', new: '已沟通' }])
  })
  it('空变化返回空数组', () => {
    expect(logChangeItems([])).toEqual([])
    expect(logChangeItems(null)).toEqual([])
  })
})

describe('filterAdjustLogs（微调日志按项目筛选）', () => {
  const logs = [
    { id: 3, project: '甲项目' },
    { id: 2, project: '乙项目' },
    { id: 1, project: '甲项目' },
  ]
  it('指定项目只保留该项目的日志并保持原顺序', () => {
    expect(filterAdjustLogs(logs, '甲项目').map((l) => l.id)).toEqual([3, 1])
  })
  it('项目为空（全部项目）保留全部', () => {
    expect(filterAdjustLogs(logs, '').map((l) => l.id)).toEqual([3, 2, 1])
  })
  it('先过滤再截取 limit 条', () => {
    expect(filterAdjustLogs(logs, '甲项目', 1).map((l) => l.id)).toEqual([3])
  })
  it('空入参安全返回空数组', () => {
    expect(filterAdjustLogs(null, '甲项目')).toEqual([])
  })
})

describe('logNetCompare（调整前/后实发对比）', () => {
  it('有调整前快照：给出差额与方向', () => {
    expect(logNetCompare({ net: 2886.18 }, { net: 2896.18 }))
      .toEqual({ before: 2886.18, after: 2896.18, delta: 10, dir: 'up' })
    expect(logNetCompare({ net: 3000 }, { net: 2900 }).dir).toBe('down')
    expect(logNetCompare({ net: 3000 }, { net: 3000 }).dir).toBe('flat')
  })
  it('旧日志无 row_before：before 为 null、无差额', () => {
    expect(logNetCompare(null, { net: 3000 })).toEqual({ before: null, after: 3000, delta: null, dir: '' })
  })
  it('快照缺失/非数值安全处理', () => {
    expect(logNetCompare({}, {})).toEqual({ before: null, after: null, delta: null, dir: '' })
    expect(logNetCompare({ net: 'abc' }, { net: '500' }).before).toBeNull()
  })
  it('差额按分四舍五入', () => {
    const r = logNetCompare({ net: 0.1 }, { net: 0.3 })
    expect(r.delta).toBe(0.2)
  })
})

describe('adjustDisabledReason（微调按钮禁用原因，问题5）', () => {
  it('管理员且未锁定：可微调，返回 null', () => {
    expect(adjustDisabledReason(false, true)).toBeNull()
  })
  it('已锁定：任何角色均返回锁定提示', () => {
    expect(adjustDisabledReason(true, true)).toContain('锁定')
    expect(adjustDisabledReason(true, false)).toContain('锁定')
    expect(adjustDisabledReason(true, false, true)).toContain('锁定')
  })
  it('项目账号未锁定：可微调本项目工资，返回 null', () => {
    expect(adjustDisabledReason(false, false, true)).toBeNull()
  })
  it('非管理员且非项目账号：返回权限提示', () => {
    expect(adjustDisabledReason(false, false, false)).toContain('权限')
  })
})

describe('lockedRecalcConfirmText（重算遇锁定行 409 的二次确认文案）', () => {
  const error = '所选范围内已有 2 人的工资核定锁定；重新核算将覆盖锁定数据。确认要强制重算吗？'
  it('含后端错误文案 + 名单（姓名（项目））+ 总数', () => {
    const text = lockedRecalcConfirmText({
      error,
      locked: [
        { staff_id: 1, name: '张三', project: '甲项目' },
        { staff_id: 2, name: '李四', project: '乙项目' },
      ],
    })
    expect(text).toContain(error)
    expect(text).toContain('张三（甲项目）')
    expect(text).toContain('李四（乙项目）')
    expect(text).toContain('共 2 人')
  })
  it('名单超过 8 人只列前 8 并提示其余数量', () => {
    const locked = Array.from({ length: 10 }, (_, i) => ({ staff_id: i + 1, name: `员${i + 1}`, project: 'P' }))
    const text = lockedRecalcConfirmText({ error, locked })
    expect(text).toContain('员1（P）')
    expect(text).toContain('员8（P）')
    expect(text).not.toContain('员9（P）')
    expect(text).toContain('等共 10 人')
  })
  it('无名单时仅返回错误文案', () => {
    expect(lockedRecalcConfirmText({ error, locked: [] })).toBe(error)
  })
})

describe('calcProjectFilterValue（上方核算项目 → 下方项目筛选联动）', () => {
  const valid = ['甲项目', '乙项目', '物业总部']
  it('只勾选一个项目时，下方筛选跟随该项目', () => {
    expect(calcProjectFilterValue(['甲项目'], valid)).toBe('甲项目')
  })
  it('勾选多个项目或清空时，回到全部项目', () => {
    expect(calcProjectFilterValue(['甲项目', '乙项目'], valid)).toBe('')
    expect(calcProjectFilterValue([], valid)).toBe('')
  })
  it('忽略不在可选列表中的项目', () => {
    expect(calcProjectFilterValue(['甲项目', '不存在项目'], valid)).toBe('甲项目')
    expect(calcProjectFilterValue(['不存在项目'], valid)).toBe('')
  })
})

describe('员工核算项目排除总部（物业公司总部/物业总部）', () => {
  it('识别总部载体项目两种写法', () => {
    expect(isHqProject('物业公司总部')).toBe(true)
    expect(isHqProject('物业总部')).toBe(true)
    expect(isHqProject(' 物业公司总部 ')).toBe(true)
    expect(isHqProject('菏泽万城花开')).toBe(false)
    expect(isHqProject('')).toBe(false)
  })
  it('员工核算可选项目过滤掉总部', () => {
    expect(staffProjectOptions(['物业公司总部', '临沂万城花开', '物业总部', '菏泽万城花开']))
      .toEqual(['临沂万城花开', '菏泽万城花开'])
  })
})

describe('uploadedPendingProjects（已上传未核算口径）', () => {
  it('只选中已上传考勤且未核算的项目，排除考勤未上传与已核算', () => {
    const list = [
      { project: 'A', has_data: true, calculated: false },
      { project: 'B', has_data: false, calculated: false },
      { project: 'C', has_data: true, calculated: true },
      { project: 'D', has_data: true, calculated: true, calc_archived: true },
      { project: 'E', has_data: true, calculated: false, uploaded: false },
    ]
    expect(uploadedPendingProjects(list).map((x) => x.project)).toEqual(['A', 'E'])
    expect(uploadedPendingProjects(null)).toEqual([])
  })
})
