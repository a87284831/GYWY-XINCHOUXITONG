import { describe, it, expect } from 'vitest'
import {
  VIRTUAL_ATT_GROUPS,
  isVirtualAttGroup,
  virtualGroupLabel,
  attProjectLabel,
  attBlockedAction,
  pickProjectStatus,
  normalizeAttendanceStatus,
  pickAttendanceStatus,
  allProjectsLocked,
} from './attendanceGroups'

describe('考勤虚拟选项', () => {
  it('哨兵值与后端约定一致，不能随意改动', () => {
    expect(VIRTUAL_ATT_GROUPS).toEqual([
      { value: '__managers__', label: '管理人员' },
      { value: '__case__', label: '案场人员' },
    ])
  })

  it('识别虚拟选项', () => {
    expect(isVirtualAttGroup('__managers__')).toBe(true)
    expect(isVirtualAttGroup('__case__')).toBe(true)
    expect(isVirtualAttGroup('甲项目')).toBe(false)
    expect(isVirtualAttGroup('')).toBe(false)
    expect(isVirtualAttGroup(undefined)).toBe(false)
  })

  it('虚拟值翻译为中文组名，真实项目名原样返回', () => {
    expect(virtualGroupLabel('__managers__')).toBe('管理人员')
    expect(virtualGroupLabel('__case__')).toBe('案场人员')
    expect(virtualGroupLabel('甲项目')).toBe('')
    expect(attProjectLabel('__case__')).toBe('案场人员')
    expect(attProjectLabel('甲项目')).toBe('甲项目')
  })
})

describe('attBlockedAction 查看/锁定/导出/删除按钮启用口径（虚拟项与各项目统一）', () => {
  it('虚拟项：有数据放行查看/导出/删除，锁定始终禁用', () => {
    expect(attBlockedAction({ isVirtual: true, hasData: true, action: 'view' })).toBe('')
    expect(attBlockedAction({ isVirtual: true, hasData: true, action: 'export' })).toBe('')
    expect(attBlockedAction({ isVirtual: true, hasData: true, action: 'delete' })).toBe('')
    expect(attBlockedAction({ isVirtual: true, hasData: true, action: 'lock' })).toContain('具体项目')
  })
  it('虚拟项：无数据月份查看/导出/删除同步置灰（2026-10-18 口径）', () => {
    expect(attBlockedAction({ isVirtual: true, hasData: false, action: 'view' })).toContain('暂无')
    expect(attBlockedAction({ isVirtual: true, hasData: false, action: 'export' })).toContain('暂无')
    expect(attBlockedAction({ isVirtual: true, hasData: false, action: 'delete' })).toContain('暂无')
  })

  it('具体项目未上传考勤：禁用并提示先上传', () => {
    expect(attBlockedAction({ isVirtual: false, hasData: false })).toContain('尚未上传')
  })

  it('具体项目已上传考勤：放行（返回空串）', () => {
    expect(attBlockedAction({ isVirtual: false, hasData: true })).toBe('')
  })
})

describe('pickProjectStatus 从 status 接口结果取单项目状态', () => {
  const list = [
    { project: '甲项目', has_data: true, locked: false },
    { project: '乙项目', has_data: false, locked: false },
  ]
  it('命中项目返回其状态', () => {
    expect(pickProjectStatus(list, '甲项目')?.has_data).toBe(true)
    expect(pickProjectStatus(list, '乙项目')?.has_data).toBe(false)
  })
  it('未命中（如项目已停用/接口异常）按无数据处理', () => {
    expect(pickProjectStatus(list, '不存在')).toEqual({ has_data: false, locked: false })
    expect(pickProjectStatus(null, '甲项目')).toEqual({ has_data: false, locked: false })
  })
})

describe('虚拟汇总组考勤状态（管理人员/案场人员可查看）', () => {
  const data = {
    projects: [{ project: '甲项目', has_data: true, locked: true }],
    virtual: { __managers__: true, __case__: false },
  }

  it('normalizeAttendanceStatus 同时保留 projects 与 virtual，不能丢掉 virtual', () => {
    expect(normalizeAttendanceStatus(data)).toEqual({
      projects: data.projects,
      virtual: { __managers__: true, __case__: false },
    })
    expect(normalizeAttendanceStatus(null)).toEqual({ projects: [], virtual: {} })
  })

  it('管理人员有数据时放行查看/导出，无数据时置灰', () => {
    const status = normalizeAttendanceStatus(data)
    expect(pickAttendanceStatus(status, '__managers__')).toEqual({ has_data: true, locked: false })
    expect(attBlockedAction({ isVirtual: true, hasData: true, action: 'view' })).toBe('')
    expect(pickAttendanceStatus(status, '__case__')).toEqual({ has_data: false, locked: false })
    expect(attBlockedAction({ isVirtual: true, hasData: false, action: 'view' })).toContain('暂无')
  })

  it('具体项目仍从 projects 取状态，未加载时保守放行', () => {
    const status = normalizeAttendanceStatus(data)
    expect(pickAttendanceStatus(status, '甲项目')).toMatchObject({ has_data: true, locked: true })
    expect(pickAttendanceStatus(null, '__managers__')).toEqual({ has_data: true, locked: false })
    expect(pickAttendanceStatus(null, '甲项目', true)).toEqual({ has_data: true, locked: true })
  })
})

describe('超管一键锁定/解锁全部项目按钮状态', () => {
  it('所有已上传项目都已锁定时返回 true（按钮切为解锁）', () => {
    expect(allProjectsLocked([
      { project: '甲', has_data: true, locked: true },
      { project: '乙', has_data: true, locked: true },
      { project: '丙', has_data: false, locked: false },
    ])).toBe(true)
  })
  it('有任一已上传项目未锁定则返回 false（按钮为锁定）', () => {
    expect(allProjectsLocked([
      { project: '甲', has_data: true, locked: true },
      { project: '乙', has_data: true, locked: false },
    ])).toBe(false)
  })
  it('没有任何已上传项目或状态未加载时返回 false', () => {
    expect(allProjectsLocked([{ project: '甲', has_data: false, locked: false }])).toBe(false)
    expect(allProjectsLocked([])).toBe(false)
    expect(allProjectsLocked(null)).toBe(false)
  })
})
