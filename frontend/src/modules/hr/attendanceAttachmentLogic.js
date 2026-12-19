/** 考勤证明附件：前端上传校验与文件大小格式化（与后端 10MB / JPG PNG WEBP 口径一致） */
export const ATTACHMENT_MAX_SIZE = 10 * 1024 * 1024

export function validateAttachmentFile(name, size) {
  const n = String(name || '')
  if (!/\.(jpe?g|png|webp)$/i.test(n)) return '仅支持 JPG / PNG / WEBP 图片'
  if (Number(size) > ATTACHMENT_MAX_SIZE) return '单张图片不能超过 10MB'
  return ''
}

export function formatAttachmentSize(n) {
  const v = Number(n) || 0
  if (v >= 1024 * 1024) return (v / 1024 / 1024).toFixed(1) + 'MB'
  if (v >= 1024) return Math.round(v / 1024) + 'KB'
  return v + 'B'
}
