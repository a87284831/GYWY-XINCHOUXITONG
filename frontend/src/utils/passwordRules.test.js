import { describe, it, expect } from 'vitest'
import { validatePasswordChange } from './passwordRules'

describe('validatePasswordChange（修改密码校验）', () => {
  it('正常通过', () => {
    expect(validatePasswordChange('Old12345', 'New12345', 'New12345')).toBe('')
  })
  it('原密码为空', () => {
    expect(validatePasswordChange('', 'New12345', 'New12345')).toBe('请输入原密码')
  })
  it('新密码不足8位', () => {
    expect(validatePasswordChange('Old12345', 'New123', 'New123')).toBe('新密码至少8位')
  })
  it('两次新密码不一致', () => {
    expect(validatePasswordChange('Old12345', 'New12345', 'New12346')).toBe('两次输入的新密码不一致')
  })
  it('新旧密码相同', () => {
    expect(validatePasswordChange('Old12345', 'Old12345', 'Old12345')).toBe('新密码不能与原密码相同')
  })
})
