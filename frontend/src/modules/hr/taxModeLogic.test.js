import { describe, it, expect } from 'vitest'
import { filterStaffByTaxMode } from './taxModeLogic'

const staff = [
  { id: 1, name: '普通甲', tax_mode: 0 },
  { id: 2, name: '六万乙', tax_mode: 1 },
  { id: 3, name: '未设置丙', tax_mode: null },
  { id: 4, name: '未设置丁' },
]

describe('filterStaffByTaxMode（个税扣除模式设置筛选）', () => {
  it('全部不过滤', () => {
    expect(filterStaffByTaxMode(staff, '')).toHaveLength(4)
    expect(filterStaffByTaxMode(null, '')).toEqual([])
  })
  it('普通模式只返回 tax_mode=0', () => {
    expect(filterStaffByTaxMode(staff, '0').map((s) => s.id)).toEqual([1])
  })
  it('6万扣除只返回 tax_mode=1', () => {
    expect(filterStaffByTaxMode(staff, '1').map((s) => s.id)).toEqual([2])
  })
  it('未设置返回 null/undefined', () => {
    expect(filterStaffByTaxMode(staff, 'unknown').map((s) => s.id)).toEqual([3, 4])
  })
})
