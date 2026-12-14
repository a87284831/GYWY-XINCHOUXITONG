<template>
  <!-- 列表/管理视图 -->
  <div v-if="view === 'list'" class="org-page">
    <div class="org-topbar">
      <span class="org-topbar-title"><span v-html="ico('network', 18, '#165dff', 2)"></span> 组织架构 <span style="color:#86909c;font-weight:400;font-size:13px">/ 部门管理</span></span>
      <div style="margin-left:auto;display:flex;gap:10px">
        <button class="btn primary" @click="openChart"><span v-html="ico('network', 14, '#fff', 2)"></span> 组织架构图</button>
      </div>
    </div>
    <div style="display:flex;gap:14px;align-items:flex-start;margin-top:14px">
      <div class="org-side">
        <div class="org-search"><div class="org-search-box"><span v-html="ico('search', 14, '#86909c', 2)"></span><input placeholder="搜索部门" v-model="kw" @input="onSearch" /></div></div>
        <div class="org-tree-list">
          <div v-if="treeErr" class="msg err">{{ treeErr }}</div>
          <div v-else-if="!tree || !tree.length" class="msg info">尚未初始化组织架构。请先执行「立即从钉钉同步」生成。</div>
          <template v-else-if="!hits">
            <OrgTreeNode v-for="n in tree" :key="n.id" :node="n" :depth="0" :sel-id="selId" @select="selNode" />
          </template>
          <template v-else-if="hits.length">
            <div v-for="n in hits" :key="n.id" class="tree-row" :class="{ active: selId === n.id }" style="padding-left:10px" @click="selNode(n.id)">
              <span class="tree-ico" v-html="nodeIco(n.type, 15)"></span>
              <span class="tree-nm">{{ n.name }}</span>
              <span class="tree-cnt">{{ fmtEmpty(n.count_in) }}</span>
            </div>
          </template>
          <div v-else class="msg info" style="font-size:12px">未找到「{{ kw.trim() }}」相关部门</div>
        </div>
      </div>
      <div class="org-main">
        <div v-if="!selId" class="msg info">← 在左侧选择节点查看详情。组织架构由钉钉同步维护，页面仅提供查看。</div>
        <div v-else-if="detailErr" class="msg err">{{ detailErr }}</div>
        <template v-else-if="n">
          <div class="org-card">
            <div class="org-card-head">
              <span class="org-node-big-ico" :style="{ background: ORG_BG[n.type] || '#e8f3ff' }" v-html="nodeIco(n.type, 22)"></span>
              <div>
                <div style="display:flex;align-items:center;gap:10px">
                  <h2 style="font-size:18px;font-weight:600">{{ n.name }}</h2>
                  <span class="org-tag" :class="ORG_TYPE_TAG[n.type] || 'org-tag-dept'">{{ ORG_TYPE_NAME[n.type] || n.type }}</span>
                  <span v-if="n.enabled" class="org-tag" style="background:var(--success-bg);color:var(--success)">启用</span>
                  <span v-else class="org-tag" style="background:var(--danger-bg);color:var(--danger)">停用</span>
                </div>
                <div style="font-size:12px;color:var(--text-3);margin-top:4px">路径：{{ n.path || '—' }}</div>
              </div>
            </div>
            <div class="org-meta">
              <span>上级：<b>{{ parentName(n) || '—' }}</b></span>
              <span>在职人数：<b>{{ fmtEmpty(n.count_in) }}</b></span>
              <span>离职人数：<b>{{ fmtEmpty(n.count_out) }}</b></span>
              <span>子部门：<b>{{ subDepts.length }}</b></span>
              <span v-if="n.type === 'project'">状态：<b style="color:var(--success)">启用</b></span>
            </div>
          </div>
          <div class="org-kpis">
            <div class="org-kpi"><div class="org-kpi-lbl">在职人数</div><div class="org-kpi-num">{{ fmtEmpty(n.count_in) }}<small>人</small></div></div>
            <div class="org-kpi"><div class="org-kpi-lbl">离职（历史）</div><div class="org-kpi-num">{{ fmtEmpty(n.count_out) }}<small>人</small></div></div>
            <div class="org-kpi"><div class="org-kpi-lbl">子部门</div><div class="org-kpi-num">{{ subDepts.length }}<small>个</small></div></div>
            <div class="org-kpi"><div class="org-kpi-lbl">节点编码</div><div class="org-kpi-num" style="font-size:17px;line-height:34px">{{ n.code || '—' }}</div></div>
          </div>
          <div v-if="n.type === 'project'" class="org-card" style="margin-top:12px">
            <div class="org-panel-head">项目档案字段</div>
            <div class="org-meta" style="margin-top:8px">
              <span>负责人：<b>{{ n.contact || '—' }}</b></span>
              <span>电话：<b>{{ n.phone || '—' }}</b></span>
              <span>地址：<b>{{ n.address || '—' }}</b></span>
              <span>别名：<b>{{ (n.aliases || []).join('、') || '—' }}</b></span>
            </div>
          </div>
          <div v-if="subDepts.length" class="org-card" style="margin-top:12px">
            <div class="org-panel-head">下级部门 <span style="font-weight:400;color:var(--text-3);font-size:12px">（点击进入）</span></div>
            <div v-for="s in subDepts" :key="s.id" class="org-subdept" style="cursor:pointer" @click="selNode(s.id)">
              <span class="tree-ico" style="margin-right:8px" v-html="nodeIco(s.type, 15)"></span>
              <span style="font-weight:500;font-size:13.5px">{{ s.name }}</span>
              <span style="color:var(--text-3);font-size:12px;margin-left:8px">{{ fmtEmpty(s.count_in) }} 人</span>
            </div>
          </div>
          <div class="org-card" style="margin-top:12px">
            <div class="org-panel-head">部门成员 <span style="font-weight:400;color:var(--text-3);font-size:12px">（含本节点及子孙部门，来自人事档案）</span></div>
            <div style="padding:10px 14px">
              <div v-if="!members.length" style="color:var(--text-3);font-size:13px;padding:8px 0">暂无在职人员（成员需在【人员档案】中维护，此处仅展示）</div>
              <div v-else class="table-wrap">
                <table class="tb">
                  <thead><tr><th>姓名</th><th>职位</th><th>员工状态</th><th>项目</th></tr></thead>
                  <tbody>
                    <tr v-for="s in members" :key="s.id">
                      <td>{{ s.name }}</td><td>{{ s.position || '-' }}</td>
                      <td><span :class="s.deleted ? 'tag gray' : 'tag green'">{{ s.deleted ? '离职' : '在职' }}</span></td>
                      <td>{{ s.project || '-' }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </template>
      </div>
    </div>
    <div style="margin-top:10px">
      <button class="btn success" @click="syncNow"><Icon name="refresh" /> 立即从钉钉同步</button>
      <span class="hint" style="margin:0 0 0 10px">组织架构由钉钉自动同步（每晚 02:00 定时同步），人员与部门调整请在钉钉完成后同步，页面不提供手动修改。</span>
    </div>
  </div>

  <!-- 组织架构图视图 -->
  <div v-else class="org-chart-page">
    <div class="org-chart-toolbar">
      <span class="org-chart-title"><span v-html="ico('network', 16, '#165dff', 2)"></span> 组织架构图</span>
      <span style="font-size:12px;color:var(--text-3)">公司 / 项目 / 部门</span>
      <div style="display:flex;gap:16px;font-size:12px;color:var(--text-2)">
        <span><span v-html="ico('building', 13, '#165dff', 2)"></span> 公司</span>
        <span><span v-html="ico('pin', 13, '#7c3aed', 2)"></span> 项目</span>
        <span><span v-html="ico('folder', 13, '#00b42a', 2)"></span> 部门</span>
      </div>
      <div style="margin-left:auto;display:flex;gap:8px;align-items:center">
        <div style="display:flex;align-items:center;gap:6px">
          <button class="btn sm" @click="zoomChart(-1)"><span v-html="ico('zoomout', 13, '#1f2329', 2)"></span></button>
          <span style="font-size:12px;color:#86909c;width:44px;text-align:center">{{ Math.round(zoom * 100) }}%</span>
          <button class="btn sm" @click="zoomChart(1)"><span v-html="ico('zoomin', 13, '#1f2329', 2)"></span></button>
        </div>
        <button class="btn sm" @click="zoomChart(0)">适应窗口</button>
        <button class="btn sm" @click="window.print()"><span v-html="ico('printer', 13, '#1f2329', 2)"></span> 打印</button>
        <button class="btn sm" @click="closeChart"><span v-html="ico('arrow', 13, '#1f2329', 2)"></span> 返回部门管理</button>
      </div>
    </div>
    <div class="org-chart-stage">
      <div class="org-chart" :style="{ transform: `scale(${zoom})` }">
        <ul>
          <li v-for="n in tree" :key="n.id">
            <OrgChartNode :node="n" @select="chartSel" />
          </li>
        </ul>
      </div>
    </div>
  </div>

</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { api } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { toast } from '@/utils/toast'
import { dingtalkSyncNow } from '@/utils/dingtalk'
import { svgIco } from './icons'
import { ORG_ICON, ORG_COLOR, ORG_BG, ORG_TYPE_NAME, ORG_TYPE_TAG } from './orgMeta'
import { loadOrgTree, orgTree, orgFlat, orgNode, orgSel, setOrgSel } from './orgStore'
import OrgTreeNode from './OrgTreeNode.vue'
import OrgChartNode from './OrgChartNode.vue'
import { fmtEmpty } from '@/utils/format'
import Icon from '@/components/Icon.vue'

const auth = useAuthStore()
const view = ref('list')
const tree = ref(null)
const treeErr = ref('')
const kw = ref('')
const hits = ref(null)
const selId = ref(orgSel())
const detailErr = ref('')
const members = ref([])
const zoom = ref(1)

const ico = svgIco
const nodeIco = (type, size) => svgIco(ORG_ICON[type] || 'dot', size, ORG_COLOR[type] || '#86909c', 2)

const n = computed(() => (selId.value ? orgNode(selId.value) : null))
const subDepts = computed(() => ((n.value && n.value.children) || []).filter((c) => !c.hidden))

function parentName(node) {
  if (!node.parent_id) return null
  const p = orgNode(node.parent_id)
  return p ? p.name : null
}

function onSearch() {
  const k = kw.value.trim()
  if (!k) { hits.value = null; return }
  const flat = orgFlat(tree.value || [])
  hits.value = flat.filter((x) => x.name.includes(k) || (x.path || '').includes(k))
}

// 复刻 orgLoad：拉树并同步启用项目列表到全局
async function load(force) {
  treeErr.value = ''
  try {
    const d = await api('/api/org/tree')
    tree.value = d.tree
    if (Array.isArray(d.projects)) {
      auth.projects = d.projects.filter((p) => p.status === '启用').map((p) => p.name)
    }
  } catch (e) { treeErr.value = e.message }
}

function selNode(id) {
  selId.value = id
  setOrgSel(id)
  hits.value = null
  kw.value = ''
  loadMembers(id)
}

async function loadMembers(id) {
  members.value = []
  try {
    const d = await api(`/api/org/staff?org_id=${id}`)
    members.value = d.staff || []
  } catch (e) { /* 忽略 */ }
}

function syncNow() {
  dingtalkSyncNow(() => load(true))
}

// ---------- 组织架构图 ----------
function openChart() {
  if (!tree.value || !tree.value.length) { toast('请先初始化组织架构', false); return }
  zoom.value = 1
  view.value = 'chart'
}

function closeChart() {
  view.value = 'list'
  if (selId.value) selNode(selId.value)
}

function chartSel(id) {
  setOrgSel(id)
  selId.value = id
  closeChart()
}

function zoomChart(d) {
  if (d === 0) zoom.value = 1
  else zoom.value = Math.min(1.8, Math.max(0.5, zoom.value + d * 0.1))
}

onMounted(() => load(true))
</script>
