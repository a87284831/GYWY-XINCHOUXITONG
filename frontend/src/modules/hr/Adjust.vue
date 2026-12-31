<template>
  <div>
    <div class="card">
      <h3>发起调薪 / 转正定薪</h3>
      <div class="msg info">
        <Icon name="lock" /> 系统内已关闭调薪与转正定薪：薪资以<b>钉钉花名册</b>为唯一权威源，请在钉钉发起调薪，同步后自动生效。下方可查看历史调薪流水。
      </div>
    </div>
    <div class="card">
      <h3>全量调薪历史流水</h3>
      <div class="row" style="margin-bottom:10px">
        <label class="fld">按项目 <select v-model="projF" @change="loadList">
          <option value="">全部</option><option v-for="p in auth.projects" :key="p">{{ p }}</option>
        </select></label>
      </div>
      <div v-if="listErr" class="msg err">{{ listErr }}</div>
      <div v-else-if="!list.length" class="msg info">暂无调薪记录。</div>
      <div v-else class="table-wrap">
        <table class="tb">
          <thead><tr><th>时间</th><th>操作人</th><th>姓名</th><th>项目</th><th>类型</th><th>生效日期</th><th>原固定/基本</th><th>新固定/基本</th><th>固定增减</th><th>备注</th></tr></thead>
          <tbody>
            <tr v-for="(a, i) in list" :key="i">
              <td>{{ a.ts }}</td><td>{{ a.by }}</td><td>{{ a.name }}</td><td>{{ a.project }}</td>
              <td><span :class="a.type === '转正' ? 'tag purple' : 'tag blue'">{{ a.type }}</span></td>
              <td>{{ a.effective_date }}</td>
              <td class="num">{{ moneyOrDash(a.old_fixed) }} / {{ moneyOrDash(a.old_base) }}</td>
              <td class="num">{{ moneyOrDash(a.new_fixed) }} / {{ moneyOrDash(a.new_base) }}</td>
              <td class="num" :style="{ color: a.delta_fixed >= 0 ? '#16a34a' : '#dc2626' }">{{ a.delta_fixed >= 0 ? '增 ' : '减 ' }}{{ moneyOrDash(Math.abs(a.delta_fixed)) }}</td>
              <td>{{ a.note }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { api } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { moneyOrDash } from '@/utils/format'
import Icon from '@/components/Icon.vue'

const auth = useAuthStore()
const projF = ref('')
const list = ref([])
const listErr = ref('')

async function loadList() {
  listErr.value = ''
  try {
    const data = await api('/api/salary_adjusts')
    let l = (data.adjusts || []).slice().reverse()
    if (projF.value) l = l.filter((a) => a.project === projF.value)
    list.value = l
  } catch (e) { listErr.value = e.message }
}

onMounted(loadList)
</script>
