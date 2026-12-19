<template>
  <div class="card att-card">
    <h3>
      考勤证明附件
      <span class="tag gray">{{ attachments.length }} 张</span>
      <span v-if="locked" class="tag" style="background:#fef2f2;color:#dc2626;border-color:#fecaca">已随考勤锁定</span>
      <span v-else-if="archived" class="tag">工资已归档</span>
    </h3>
    <div class="hint">
      按「项目 + 月份」统一上传考勤特殊情况证明图片（如外勤打卡、病假单等）；导出的工资表会追加「考勤证明附件」Sheet 并嵌入这些图片。
      仅支持 JPG / PNG / WEBP，单张不超过 10MB，每月最多 {{ maxPerMonth }} 张；考勤锁定后附件同步锁定，需先解锁考勤再修改。
    </div>
    <div v-if="loadErr" class="msg err">{{ loadErr }}</div>
    <div v-if="canEdit" class="row att-upload-row">
      <input v-model.trim="note" class="att-note" type="text" maxlength="200" placeholder="说明（可选），例如：张三 11-23 外勤打卡证明" />
      <input ref="fileEl" type="file" accept="image/jpeg,image/png,image/webp" multiple style="display:none" @change="onPickFiles" />
      <button class="btn primary" :disabled="uploading" @click="fileEl && fileEl.click()">{{ uploading ? '上传中…' : '上传附件图片' }}</button>
    </div>
    <div v-else class="msg info att-lock-tip">
      {{ locked ? '本项目本月考勤已锁定，附件同步锁定；如需修改请先解锁考勤。' : '工资已归档，附件只读。' }}
    </div>
    <div v-if="!loading && !attachments.length" class="hint">暂无附件图片</div>
    <div v-else class="att-grid">
      <div v-for="it in attachments" :key="it.id" class="att-item">
        <div class="att-thumb" @click="openPreview(it)">
          <img v-if="thumbUrls[it.id]" :src="thumbUrls[it.id]" :alt="it.note || it.original_name" />
          <span v-else class="att-noimg">加载中…</span>
        </div>
        <div class="att-meta">
          <div class="att-desc" :title="it.note">{{ it.note || '（未填说明）' }}</div>
          <div class="att-sub" :title="it.original_name">{{ it.original_name }} · {{ formatSize(it.size) }}</div>
          <div class="att-sub">{{ it.uploader_name }} {{ it.created_at }}</div>
          <div class="att-actions">
            <button class="btn sm" @click="openPreview(it)">预览</button>
            <button class="btn sm" @click="downloadItem(it)">下载</button>
            <button v-if="canEdit" class="btn danger sm" @click="removeItem(it)">删除</button>
          </div>
        </div>
      </div>
    </div>
    <div v-if="preview" class="att-modal" @click.self="closePreview">
      <div class="att-modal-box">
        <div class="att-modal-head">
          <span class="att-modal-title">{{ preview.item.note || preview.item.original_name }}</span>
          <button class="btn sm" @click="closePreview">关闭</button>
        </div>
        <div class="att-modal-body"><img :src="preview.url" :alt="preview.item.original_name" /></div>
        <div class="att-modal-foot">
          <span>{{ preview.item.original_name }} · {{ preview.item.uploader_name }} {{ preview.item.created_at }}</span>
          <button class="btn sm primary" @click="downloadItem(preview.item)">下载原图</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { api } from '@/api/client'
import { toast } from '@/utils/toast'
import { validateAttachmentFile, formatAttachmentSize } from './attendanceAttachmentLogic'

const props = defineProps({
  ym: { type: String, required: true },
  project: { type: String, required: true },
  reloadKey: { type: Number, default: 0 },
})

const attachments = ref([])
const locked = ref(false)
const archived = ref(false)
const canEdit = ref(false)
const maxPerMonth = ref(50)
const loading = ref(false)
const loadErr = ref('')
const note = ref('')
const uploading = ref(false)
const fileEl = ref(null)
const thumbUrls = ref({})
const preview = ref(null)
let loadSeq = 0

function revokeUrl(u) {
  if (!u) return
  try { URL.revokeObjectURL(u) } catch (e) { /* ignore */ }
}
function revokeThumbs(map) {
  Object.values(map || {}).forEach(revokeUrl)
}
function closePreview() {
  if (preview.value && preview.value.url) revokeUrl(preview.value.url)
  preview.value = null
}
function formatSize(n) {
  return formatAttachmentSize(n)
}

async function load() {
  if (!props.ym || !props.project) return
  const seq = ++loadSeq
  loading.value = true
  loadErr.value = ''
  try {
    const data = await api(`/api/attendance/attachments?ym=${encodeURIComponent(props.ym)}&project=${encodeURIComponent(props.project)}`)
    if (seq !== loadSeq) return
    attachments.value = data.attachments || []
    locked.value = !!data.locked
    archived.value = !!data.archived
    canEdit.value = !!data.can_edit
    maxPerMonth.value = data.max_per_month || 50
    closePreview()
    const old = thumbUrls.value
    thumbUrls.value = {}
    revokeThumbs(old)
    const fresh = {}
    await Promise.all(attachments.value.map(async (it) => {
      try {
        const blob = await api(`/api/attendance/attachments/${it.id}/file?thumb=1`)
        if (seq !== loadSeq) return
        fresh[it.id] = URL.createObjectURL(blob)
      } catch (e) {
        // 单张缩略图加载失败不阻断列表
      }
    }))
    if (seq === loadSeq) thumbUrls.value = fresh
    else revokeThumbs(fresh)
  } catch (e) {
    if (seq === loadSeq) {
      loadErr.value = e.message
      attachments.value = []
    }
  } finally {
    if (seq === loadSeq) loading.value = false
  }
}

async function onPickFiles(e) {
  const files = Array.from(e.target.files || [])
  e.target.value = ''
  if (!files.length || !canEdit.value) return
  uploading.value = true
  loadErr.value = ''
  let okCount = 0
  const errs = []
  for (const f of files) {
    const bad = validateAttachmentFile(f.name, f.size)
    if (bad) {
      errs.push(`${f.name}：${bad}`)
      continue
    }
    const form = new FormData()
    form.append('ym', props.ym)
    form.append('project', props.project)
    form.append('note', note.value || '')
    form.append('file', f)
    try {
      await api('/api/attendance/attachments', { form })
      okCount++
    } catch (e2) {
      errs.push(`${f.name}：${e2.message}`)
    }
  }
  uploading.value = false
  if (okCount) {
    note.value = ''
    toast(`已上传 ${okCount} 张考勤证明附件`)
    await load()
  }
  if (errs.length) {
    alert(errs.join('\n'))
    if (!okCount) loadErr.value = errs[0]
  }
}

async function openPreview(it) {
  try {
    const blob = await api(`/api/attendance/attachments/${it.id}/file`)
    closePreview()
    preview.value = { url: URL.createObjectURL(blob), item: it }
  } catch (e) {
    alert(e.message)
  }
}

async function downloadItem(it) {
  try {
    const blob = await api(`/api/attendance/attachments/${it.id}/file?download=1`)
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = it.original_name || '考勤证明附件'
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => revokeUrl(url), 4000)
  } catch (e) {
    alert(e.message)
  }
}

async function removeItem(it) {
  if (!confirm(`确定删除该考勤证明附件${it.note ? `「${it.note}」` : ''}？删除后不可恢复。`)) return
  try {
    await api(`/api/attendance/attachments/${it.id}/delete`, { method: 'POST', body: {} })
    if (preview.value && preview.value.item && preview.value.item.id === it.id) closePreview()
    toast('附件已删除')
    await load()
  } catch (e) {
    alert(e.message)
  }
}

function onKeydown(e) {
  if (e.key === 'Escape' && preview.value) closePreview()
}

watch(() => `${props.ym}|${props.project}|${props.reloadKey}`, () => {
  note.value = ''
  load()
})
onMounted(() => {
  load()
  window.addEventListener('keydown', onKeydown)
})
onBeforeUnmount(() => {
  loadSeq++
  revokeThumbs(thumbUrls.value)
  closePreview()
  window.removeEventListener('keydown', onKeydown)
})
</script>

<style scoped>
.att-upload-row { margin-top: 8px; }
.att-note { flex: 0 1 420px; min-width: 220px; padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 13.5px; }
.att-lock-tip { margin-top: 8px; }
.att-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 12px; margin-top: 10px; }
.att-item { border: 1px solid #e5e7eb; border-radius: 8px; overflow: hidden; background: #fff; display: flex; flex-direction: column; }
.att-thumb { height: 150px; background: #f8fafc; display: flex; align-items: center; justify-content: center; cursor: pointer; border-bottom: 1px solid #eef2f7; overflow: hidden; }
.att-thumb img { max-width: 100%; max-height: 150px; object-fit: contain; display: block; }
.att-noimg { color: #94a3b8; font-size: 12px; }
.att-meta { padding: 8px 10px 10px; display: flex; flex-direction: column; gap: 4px; }
.att-desc { font-size: 13.5px; font-weight: 600; color: #1f2937; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.att-sub { font-size: 12px; color: #64748b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.att-actions { display: flex; gap: 6px; margin-top: 4px; }
.att-modal { position: fixed; inset: 0; z-index: 2000; background: rgba(15, 23, 42, 0.58); display: flex; align-items: center; justify-content: center; padding: 24px; }
.att-modal-box { background: #fff; border-radius: 10px; max-width: 92vw; max-height: 92vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 18px 50px rgba(0, 0, 0, 0.28); }
.att-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 10px 14px; border-bottom: 1px solid #e5e7eb; }
.att-modal-title { font-weight: 600; color: #1f2937; font-size: 14px; }
.att-modal-body { padding: 12px; overflow: auto; text-align: center; background: #f8fafc; }
.att-modal-body img { max-width: 100%; max-height: 70vh; display: inline-block; }
.att-modal-foot { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 10px 14px; border-top: 1px solid #e5e7eb; font-size: 12.5px; color: #64748b; }
</style>
