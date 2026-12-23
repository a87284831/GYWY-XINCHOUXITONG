// 考勤下拉框的跨项目虚拟选项：哨兵值必须与后端 PayrollCalculator::ATT_VIRTUAL_GROUPS 完全一致。
// 下载 = 全公司该类人员一张表（按项目分组）；上传 = 按人合并回各自项目考勤块。
export const VIRTUAL_ATT_GROUPS = [
  { value: '__managers__', label: '管理人员' },
  { value: '__case__', label: '案场人员' },
]

export function isVirtualAttGroup(value) {
  return VIRTUAL_ATT_GROUPS.some((g) => g.value === value)
}

export function virtualGroupLabel(value) {
  return VIRTUAL_ATT_GROUPS.find((g) => g.value === value)?.label || ''
}

/** 下拉显示名：虚拟选项用中文组名，真实项目用项目名 */
export function attProjectLabel(value) {
  return virtualGroupLabel(value) || value
}

/**
 * 查看/锁定/导出/删除四个按钮的统一启用口径：
 * - 虚拟汇总选项：可查看/导出聚合数据（后端 status 接口按月返回 virtual has_data），
 *   删除可全公司剔除该类人员行（2026-10-18 口径，锁定/归档由后端整体拒绝）；
 *   锁定无单一考勤块始终禁用；当月无该类人员考勤数据时查看/导出/删除同步置灰
 * - 具体项目当月无考勤块（未上传）：禁用，上传成功后才放行
 * - 已上传：返回空串表示放行
 * 返回非空串为禁用原因（同时用作按钮 title）。
 */
export function attBlockedAction({ isVirtual, hasData, action }) {
  if (isVirtual) {
    // 锁定在虚拟选项下无意义（无单一考勤块）
    if (action === 'lock') {
      return '汇总选项无单一考勤块，请选择具体项目后操作'
    }
    if (!hasData) return '本月暂无该类人员考勤数据，请先上传考勤表'
    return ''
  }
  if (!hasData) return '该项目本月尚未上传考勤数据，请先上传考勤表'
  return ''
}

/**
 * 当月所有已上传考勤的项目是否都已锁定：
 * 用于超管「一键锁定/解锁全部项目」按钮文案切换；无任何已上传项目时为 false（按锁定处理）。
 */
export function allProjectsLocked(projects) {
  const list = Array.isArray(projects) ? projects.filter((p) => p && p.has_data) : []
  return list.length > 0 && list.every((p) => !!p.locked)
}

/** 从 /api/attendance/status 的 projects 数组中取单项目状态；未命中按无数据处理 */
export function pickProjectStatus(list, project) {
  const found = Array.isArray(list) ? list.find((p) => p.project === project) : null
  return found || { has_data: false, locked: false }
}

/** 归一化 /api/attendance/status 响应：必须同时保留 projects 与 virtual（虚拟汇总组是否有数据） */
export function normalizeAttendanceStatus(data) {
  return {
    projects: Array.isArray(data?.projects) ? data.projects : [],
    virtual: (data && typeof data.virtual === 'object' && data.virtual) || {},
  }
}

/**
 * 按当前项目/虚拟汇总组取考勤状态；status 为 null（未加载/接口失败）时保守放行。
 * 虚拟汇总组读 virtual 映射（不再从 projects 数组中查找），修复管理人员/案场人员无法查看的问题。
 */
export function pickAttendanceStatus(status, project, lockedFallback = false) {
  if (isVirtualAttGroup(project)) {
    if (status === null) return { has_data: true, locked: false }
    return { has_data: !!(status.virtual || {})[project], locked: false }
  }
  if (status === null) return { has_data: true, locked: !!lockedFallback }
  return pickProjectStatus(status.projects, project)
}
