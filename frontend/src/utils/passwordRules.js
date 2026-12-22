/** 修改密码表单校验：返回错误提示，空串表示通过 */
export function validatePasswordChange(oldPw, newPw, confirmPw) {
  const oldV = String(oldPw ?? '')
  const newV = String(newPw ?? '')
  const confirmV = String(confirmPw ?? '')
  if (!oldV) return '请输入原密码'
  if (newV.length < 8) return '新密码至少8位'
  if (newV !== confirmV) return '两次输入的新密码不一致'
  if (newV === oldV) return '新密码不能与原密码相同'
  return ''
}
