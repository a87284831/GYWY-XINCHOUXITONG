import { describe, it, expect } from 'vitest'
import { validateAttachmentFile, formatAttachmentSize, ATTACHMENT_MAX_SIZE } from './attendanceAttachmentLogic'

describe('attendanceAttachmentLogic', () => {
  it('只允许 JPG / PNG / WEBP 图片', () => {
    expect(validateAttachmentFile('proof.jpg', 1024)).toBe('')
    expect(validateAttachmentFile('proof.JPEG', 1024)).toBe('')
    expect(validateAttachmentFile('proof.png', 1024)).toBe('')
    expect(validateAttachmentFile('proof.webp', 1024)).toBe('')
    expect(validateAttachmentFile('proof.pdf', 1024)).toContain('JPG / PNG / WEBP')
    expect(validateAttachmentFile('proof.gif', 1024)).toContain('JPG / PNG / WEBP')
    expect(validateAttachmentFile('', 1024)).toContain('JPG / PNG / WEBP')
  })

  it('单张超过 10MB 拒绝', () => {
    expect(validateAttachmentFile('big.jpg', ATTACHMENT_MAX_SIZE)).toBe('')
    expect(validateAttachmentFile('big.jpg', ATTACHMENT_MAX_SIZE + 1)).toBe('单张图片不能超过 10MB')
  })

  it('文件大小格式化', () => {
    expect(formatAttachmentSize(512)).toBe('512B')
    expect(formatAttachmentSize(2048)).toBe('2KB')
    expect(formatAttachmentSize(1024 * 1024 * 2.5)).toBe('2.5MB')
    expect(formatAttachmentSize(0)).toBe('0B')
  })
})
