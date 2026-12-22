/** 按当前个税扣除模式筛选：'' 全部 / '0' 普通 / '1' 6万扣除 / 'unknown' 未设置 */
export function filterStaffByTaxMode(staff, modeFilter) {
  const list = staff || []
  if (modeFilter === '' || modeFilter === null || modeFilter === undefined) return list
  if (modeFilter === 'unknown') {
    return list.filter((s) => s.tax_mode === null || s.tax_mode === undefined)
  }
  const mode = Number(modeFilter)
  return list.filter((s) => s.tax_mode !== null && s.tax_mode !== undefined && Number(s.tax_mode) === mode)
}
