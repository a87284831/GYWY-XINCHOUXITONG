<template>
  <div class="card">
    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
      <label class="fld">核算月份 <input type="month" v-model="ui.month" @change="reloadActive" /></label>
      <span style="flex:1"></span>
      <div class="pay-tabs">
        <button class="pay-tab" :class="{ active: payTab === 'emp' }" @click="switchTab('emp')">员工核算</button>
        <button v-if="isAdmin" class="pay-tab" :class="{ active: payTab === 'mgr' }" @click="switchTab('mgr')">管理人员核算</button>
        <button v-if="isAdmin" class="pay-tab" :class="{ active: payTab === 'case' }" @click="switchTab('case')">案场人员核算</button>
        <button v-if="isAdmin" class="pay-tab" :class="{ active: payTab === 'hq' }" @click="switchTab('hq')">总部人员核算</button>
      </div>
    </div>

    <!-- 员工核算 -->
    <div style="margin-top:10px" v-show="payTab === 'emp'">
      <div class="card">
        <h3>{{ isAdmin ? '员工核算操作' : '核算操作' }}</h3>
        <template v-if="isAdmin">
          <div class="row">
            <button class="btn" @click="calcProjects = auth.projects.slice()">全选</button>
            <button class="btn" @click="calcProjects = []">清空</button>
            <button class="btn primary" @click="doCalc">开始核算（覆盖旧数据）</button>
            <button class="btn" @click="downloadHistoryTemplate">下载历史模板</button>
            <button class="btn" @click="histFile.click()">导入历史工资</button>
            <input type="file" ref="histFile" accept=".xlsx,.xls" style="display:none" @change="importHistory" />
            <span v-html="archiveHtml"></span>
            <span style="flex:1"></span>
            <button class="btn danger" @click="openDeleteDialog('staff')">删除当月员工薪资数据</button>
            <button class="btn" @click="openDeleteLogs">删除日志</button>
            <button class="btn" @click="openSnapshots('staff')">版本历史</button>
          </div>
          <div class="checkbox-list" style="margin-top:10px">
            <label v-for="p in projChecks" :key="p">
              <input type="checkbox" :checked="calcProjects.includes(p)" @change="toggleCalcProj(p, $event.target.checked)" /> {{ p }}
            </label>
          </div>
          <div v-if="calcMsg" v-html="calcMsg"></div>
          <ResultNotice v-if="calcNotice" :notice="calcNotice" />
        </template>
        <div v-else class="msg info">项目账号仅可查看/导出本项目已由总部核定完成的薪资数据，薪资核定与归档权限仅总部管理员拥有。</div>
      </div>
      <div class="card">
        <h3>员工核算结果明细</h3>
        <div v-if="empErr" class="msg err">{{ empErr }}</div>
        <template v-else-if="empRows.length">
          <div v-html="attStatusHtml"></div>
          <div class="row" style="margin-bottom:8px">
            <span class="tag blue">核算时间 {{ empMeta.calc_at || '-' }}</span>
            <span class="tag gray">{{ empRows.length }} 人</span>
            <label class="fld">项目筛选
              <select v-model="payProjFilter" @change="onPayProjChange">
                <option value="">全部项目</option><option v-for="p in auth.projects" :key="p">{{ p }}</option>
              </select></label>
            <label class="fld">部门筛选
              <select v-model="payDeptFilter" @change="paySel = ''">
                <option value="">全部部门</option><option v-for="d in payDepts" :key="d">{{ d }}</option>
              </select></label>
            <button class="btn sm" @click="exportProject">导出当前项目表</button>
          </div>
          <div class="table-wrap">
            <table class="tb" ref="payTable">
              <thead><tr><th v-for="h in PAY_HEADS" :key="h">{{ h }}</th><th>备注</th></tr></thead>
              <tbody>
                <tr
                  v-for="r in empFiltered"
                  :key="r.staff_id"
                  :class="{ 'pay-sel': paySel === r.staff_id, 'row-zero-pay': isZeroPayRow(r), 'row-adjusted': isAdjusted(r) }"
                  @click="paySel = r.staff_id"
                >
                  <td>{{ r.project }}</td><td>{{ r.department || '' }}</td><td>{{ r.position }}</td>
                  <td>{{ r.name }}<span v-if="isAdjusted(r)" class="tag orange" style="margin-left:4px" title="本月有人工微调">调</span></td>
                  <td><span :class="`tag ${STATUS_TAG[r.status] || 'gray'}`">{{ r.status }}</span></td>
                  <td>{{ r.hire_date || '' }}</td>
                  <td class="num">{{ money(r.fixed) }}</td><td class="num">{{ money(r.base) }}</td>
                  <td class="num">{{ r.req_att }}</td><td class="num">{{ r.act_att }}</td>
                  <td class="num">{{ r.perf_att }}</td><td class="num">{{ r.coef }}</td>
                  <td class="num">{{ money(r.base_pay) }}</td><td class="num">{{ money(r.perf_pay) }}</td>
                  <td class="num">{{ r.sick_days }}</td><td class="num">{{ money(r.sick_pay) }}</td>
                  <td class="num">{{ money(r.night) }}</td><td class="num">{{ money(r.meal) }}</td>
                  <td class="num">{{ money(r.title_sub) }}</td><td class="num">{{ money(r.reward) }}</td><td class="num">{{ money(r.backpay) }}</td>
                  <td class="num">{{ money(r.welfare) }}</td><td class="num">{{ money(r.punish) }}</td>
                  <td class="num">{{ money(r.late_d) }}</td><td class="num">{{ money(r.miss_d) }}</td>
                  <td class="num">{{ money(r.other_d) }}</td><td class="num">{{ money(r.uniform_d) }}</td>
                  <td class="num" style="font-weight:bold">{{ money(r.gross) }}</td>
                  <td class="num">{{ money(r.soc_total) }}</td><td class="num">{{ money(r.spec_total) }}</td>
                  <td class="num">{{ money(r.actual_tax) }}</td>
                  <td class="num">{{ money(r.tax_diff) }}</td>
                  <td class="num" :class="isZeroPayRow(r) ? 'zero-pay' : 'pay-pos'" :title="isZeroPayRow(r) ? `实发${r.net}元（出勤${r.act_att ?? 0}天）` : ''">{{ money(r.net) }}</td>
                  <td><button class="btn sm" :disabled="!!empAdjustReason" :title="empAdjustReason || '人工微调该行薪资'" @click.stop="openAdjust(r)">微调</button></td>
                  <td class="remark-cell">{{ r.remark || '' }}</td>
                </tr>
              </tbody>
              <tfoot v-if="empFiltered.length">
                <tr style="background:var(--success-bg);font-weight:bold">
                  <td colspan="12" style="text-align:right">合计（{{ empFiltered.length }}人）：</td>
                  <td class="num">{{ money(tot.sums.base_pay) }}</td>
                  <td class="num">{{ money(tot.sums.perf_pay) }}</td><td></td>
                  <td class="num">{{ money(tot.sums.sick_pay) }}</td>
                  <td class="num">{{ money(tot.sums.night) }}</td><td class="num">{{ money(tot.sums.meal) }}</td>
                  <td class="num">{{ money(tot.sums.title_sub) }}</td><td class="num">{{ money(tot.sums.reward) }}</td><td class="num">{{ money(tot.sums.backpay) }}</td>
                  <td class="num">{{ money(tot.sums.welfare) }}</td><td class="num">{{ money(tot.sums.punish) }}</td>
                  <td class="num">{{ money(tot.sums.late_d) }}</td><td class="num">{{ money(tot.sums.miss_d) }}</td>
                  <td class="num">{{ money(tot.sums.other_d) }}</td><td class="num">{{ money(tot.sums.uniform_d) }}</td>
                  <td class="num" style="font-weight:bold">{{ money(tot.sums.gross) }}</td>
                  <td class="num">{{ money(tot.sums.soc_total) }}</td>
                  <td class="num">{{ money(tot.sums.spec_total) }}</td>
                  <td class="num">{{ money(tot.sums.actual_tax) }}</td>
                  <td class="num">{{ money(tot.sums.tax_diff) }}</td>
                  <td class="num" style="color:var(--success);font-weight:bold">{{ money(tot.sums.net) }}</td>
                  <td></td><td></td>
                </tr>
              </tfoot>
            </table>
          </div>
          <div class="hint">点击"微调"可对单人补贴/扣款/社保/个税等字段人工修正（留存操作日志）。归档后禁止修改、重传考勤、重算，仅超管可解锁。微调日志见下方。</div>
          <template v-if="empLogs.length">
            <h3 style="margin-top:14px">微调日志（本月 {{ empLogs.length }} 条，最新在前）<button v-if="isAdmin" class="btn sm" style="margin-left:8px" @click="exportAdjustLogs">导出日志</button></h3>
            <div class="table-wrap" style="max-height:240px">
              <table class="tb">
                <thead><tr><th>时间</th><th>操作人</th><th>姓名</th><th>调整内容</th><th>调整后实发</th><th>原因</th></tr></thead>
                <tbody>
                  <tr v-for="l in empLogs" :key="l.id">
                    <td style="white-space:nowrap">{{ formatLogTime(l.created_at) }}</td>
                    <td>{{ l.operator }}</td><td>{{ l.staff_name }}</td>
                    <td>{{ formatLogChanges(l.changes) }}</td>
                    <td class="num">{{ l.row_after && l.row_after.net != null ? money(l.row_after.net) : '' }}</td>
                    <td>{{ l.reason }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>
        </template>
        <template v-else>
          <div v-html="attStatusHtml"></div>
          <EmptyState icon="calc" title="暂无核算数据" :description="isAdmin ? '该月暂无核算数据。选择项目后点击「开始核算」。' : '该月暂无本项目核算数据。'" />
        </template>
      </div>
    </div>

    <!-- 管理/案场/总部（仅总部管理员） -->
    <div v-for="tp in ['mgr', 'case', 'hq']" :key="tp" v-show="payTab === tp" style="margin-top:10px">
      <div class="card">
        <h3>{{ TP_META[tp].title }}</h3>
        <div class="row">
          <button class="btn primary" @click="doCalcType(tp)">{{ TP_META[tp].calcBtn }}（覆盖旧数据）</button>
          <button class="btn" @click="exportType(tp)">{{ TP_META[tp].exportBtn }}</button>
          <button
            v-if="(tp === 'mgr' || tp === 'hq') && isQuarterEndMonth(ui.month)"
            class="btn warn"
            @click="openCoefDialog(tp)"
          >{{ coefEntryLabel(ui.month) }}</button>
          <span
            v-if="coefStatusText(tp)"
            class="tag"
            :class="coefStatus[tp] && coefStatus[tp].saved >= coefStatus[tp].total ? 'green' : 'orange'"
            style="margin-left:4px"
            :title="`${coefStatus[tp].period || ''} 季度系数已录 ${coefStatus[tp].saved}/${coefStatus[tp].total}`"
          >{{ coefStatusText(tp) }}</span>
          <span v-html="typeArchiveHtml[tp]"></span>
          <span style="flex:1"></span>
          <button class="btn danger" @click="openDeleteDialog(tp)">删除当月{{ TP_META[tp].noun }}薪资数据</button>
          <button class="btn" @click="openSnapshots(tp)">版本历史</button>
        </div>
        <div class="hint">{{ TP_META[tp].hint }}</div>
        <div v-if="typeErr[tp]" class="msg err">{{ typeErr[tp] }}</div>
        <ResultNotice v-if="typeNotice[tp]" :notice="typeNotice[tp]" />
        <div style="margin-top:10px">
          <template v-if="typeRows[tp].length">
            <div v-html="attStatusHtml"></div>
            <div class="row" style="margin-bottom:8px">
              <span class="tag blue">{{ typeRows[tp].length }} 名{{ TP_META[tp].noun }}</span>
              <label v-if="tp !== 'hq'" class="fld">项目筛选
                <select v-model="typeProjFilter[tp]" @change="typeSel[tp] = ''">
                  <option value="">全部项目</option><option v-for="p in auth.projects" :key="p">{{ p }}</option>
                </select></label>
            </div>
            <div class="table-wrap" style="overflow-x:auto">
              <table class="tb" :ref="(el) => (typeTableEls[tp] = el)">
                <thead><tr>
                  <th v-for="h in payHeadsData" :key="h">{{ h }}</th>
                  <th>操作</th>
                  <th>备注</th>
                </tr></thead>
                <tbody>
                  <tr
                    v-for="r in typeFiltered[tp]"
                    :key="r.staff_id"
                    :class="{ 'pay-sel': typeSel[tp] === r.staff_id, 'row-zero-pay': isZeroPayRow(r), 'row-adjusted': isAdjusted(r) }"
                    @click="typeSel[tp] = r.staff_id"
                  >
                      <td>{{ r.project }}</td>
                      <td>{{ r.department || '' }}</td><td>{{ r.position }}</td>
                      <td>{{ r.name }}<span v-if="isAdjusted(r)" class="tag orange" style="margin-left:4px" title="本月有人工微调">调</span></td>
                      <td><span :class="`tag ${STATUS_TAG[r.status] || 'gray'}`">{{ r.status }}</span></td>
                      <td>{{ r.hire_date || '' }}</td>
                      <td class="num">{{ money(r.fixed) }}</td><td class="num">{{ money(r.base) }}</td>
                      <td class="num">{{ r.req_att }}</td><td class="num">{{ r.act_att }}</td>
                      <td class="num">{{ r.perf_att }}</td><td class="num">{{ r.coef }}</td>
                      <td class="num">{{ money(r.base_pay) }}</td><td class="num">{{ money(r.perf_pay) }}</td>
                      <td class="num">{{ r.sick_days }}</td><td class="num">{{ money(r.sick_pay) }}</td>
                      <td class="num">{{ money(r.night) }}</td><td class="num">{{ money(r.meal) }}</td>
                      <td class="num">{{ money(r.title_sub) }}</td><td class="num">{{ money(r.reward) }}</td><td class="num">{{ money(r.backpay) }}</td>
                      <td class="num">{{ money(r.welfare) }}</td><td class="num">{{ money(r.punish) }}</td>
                      <td class="num">{{ money(r.late_d) }}</td><td class="num">{{ money(r.miss_d) }}</td>
                      <td class="num">{{ money(r.other_d) }}</td><td class="num">{{ money(r.uniform_d) }}</td>
                      <td class="num" style="font-weight:bold">{{ money(r.gross) }}</td>
                      <td class="num">{{ money(r.soc_total) }}</td><td class="num">{{ money(r.spec_total) }}</td>
                      <td class="num">{{ money(r.actual_tax) }}</td>
                      <td class="num">{{ money(r.tax_diff) }}</td>
                      <td class="num" :class="isZeroPayRow(r) ? 'zero-pay' : 'pay-pos'" :title="isZeroPayRow(r) ? `实发${r.net}元（出勤${r.act_att ?? 0}天）` : ''">{{ money(r.net) }}</td>
                      <td><button class="btn sm" :disabled="!!typeAdjustReason(tp)" :title="typeAdjustReason(tp) || '人工微调该行薪资'" @click.stop="openAdjust(r)">微调</button></td>
                      <td class="remark-cell">{{ r.remark || '' }}</td>
                    </tr>
                </tbody>
                <tfoot v-if="typeFiltered[tp].length">
                  <tr style="background:var(--success-bg);font-weight:bold">
                    <td colspan="12" style="text-align:right">合计（{{ typeFiltered[tp].length }}人）：</td>
                    <td class="num">{{ money(typeTot[tp].sums.base_pay) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.perf_pay) }}</td><td></td>
                    <td class="num">{{ money(typeTot[tp].sums.sick_pay) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.night) }}</td><td class="num">{{ money(typeTot[tp].sums.meal) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.title_sub) }}</td><td class="num">{{ money(typeTot[tp].sums.reward) }}</td><td class="num">{{ money(typeTot[tp].sums.backpay) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.welfare) }}</td><td class="num">{{ money(typeTot[tp].sums.punish) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.late_d) }}</td><td class="num">{{ money(typeTot[tp].sums.miss_d) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.other_d) }}</td><td class="num">{{ money(typeTot[tp].sums.uniform_d) }}</td>
                    <td class="num" style="font-weight:bold">{{ money(typeTot[tp].sums.gross) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.soc_total) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.spec_total) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.actual_tax) }}</td>
                    <td class="num">{{ money(typeTot[tp].sums.tax_diff) }}</td>
                    <td class="num" style="color:var(--success);font-weight:bold">{{ money(typeTot[tp].sums.net) }}</td>
                    <td></td><td></td>
                  </tr>
                </tfoot>
              </table>
            </div>
            <div class="hint">{{ TP_META[tp].tableHint }}</div>
            <template v-if="typeLogs[tp].length">
              <h3 style="margin-top:14px">微调日志（本月 {{ typeLogs[tp].length }} 条，最新在前）<button v-if="isAdmin" class="btn sm" style="margin-left:8px" @click="exportAdjustLogs">导出日志</button></h3>
              <div class="table-wrap" style="max-height:240px">
                <table class="tb">
                  <thead><tr><th>时间</th><th>操作人</th><th>项目</th><th>姓名</th><th>调整内容</th><th>调整后实发</th><th>原因</th></tr></thead>
                  <tbody>
                    <tr v-for="l in typeLogs[tp]" :key="l.id">
                      <td style="white-space:nowrap">{{ formatLogTime(l.created_at) }}</td>
                      <td>{{ l.operator }}</td><td>{{ l.project }}</td><td>{{ l.staff_name }}</td>
                      <td>{{ formatLogChanges(l.changes) }}</td>
                      <td class="num">{{ l.row_after && l.row_after.net != null ? money(l.row_after.net) : '' }}</td>
                      <td>{{ l.reason }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </template>
          </template>
          <div v-else-if="!typeErr[tp]">
            <div v-html="attStatusHtml"></div>
            <div class="msg info">{{ TP_META[tp].empty }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- 微调弹窗（复刻 openAdjust） -->
    <div v-if="adjRow" class="modal-mask" @mousedown.self="closeAdjust">
      <div class="modal" v-disable-wheel style="width:780px;position:relative">
        <div @click="closeAdjust" title="关闭" style="position:absolute;top:10px;right:14px;width:30px;height:30px;line-height:30px;text-align:center;border-radius:50%;background:var(--bg-subtle);color:var(--text-3);font-size:16px;font-weight:600;cursor:pointer;z-index:20;box-shadow:0 0 0 4px var(--bg-card)"><Icon name="close" /></div>
        <h3>薪资微调 — {{ adjRow.name }}（{{ adjRow.project }}）</h3>
        <div class="msg info">修改后系统自动重算应发合计、个税累计预扣与实发工资；所有修改留存日志。</div>
        <div class="form-grid">
          <label>应出勤(天)<input type="number" step="1" min="1" v-model="adjValues.req_att"
            :style="reqAttError ? 'border-color:var(--danger)' : ''" />
            <div v-if="reqAttError" class="hint" style="color:var(--danger)">{{ reqAttError }}</div>
          </label>
          <label>实际出勤(天)<input type="number" step="0.01" v-model="adjValues.act_att" /></label>
          <label>绩效计薪出勤(天)<input type="number" step="0.01" v-model="adjValues.perf_att" /></label>
          <label>绩效系数<input type="number" step="0.01" v-model="adjValues.coef" /></label>
          <template v-for="g in ADJ_TAIL_GROUPS" :key="g[0]">
            <label v-for="f in g" :key="f">{{ FIELD_CN[f] }}<input type="number" step="0.01" v-model="adjValues[f]" /></label>
          </template>
        </div>
        <div class="form-grid" style="margin-top:10px">
          <label class="full">备注<input type="text" v-model="adjRemark" /></label>
          <label class="full">修改原因（记入日志）<input type="text" v-model="adjReason" placeholder="必填" /></label>
        </div>
        <div style="margin-top:12px">
          <h4 style="margin:0 0 6px;font-size:13px;color:var(--text-2)">历史微调记录（{{ adjHistory.length }} 条，最新在前）</h4>
          <div class="table-wrap" style="max-height:160px">
            <table class="tb">
              <thead><tr><th>月份</th><th>时间</th><th>调整内容</th><th>调整后实发</th><th>原因</th><th>操作人</th></tr></thead>
              <tbody>
                <tr v-if="adjHistoryLoading"><td colspan="6" style="color:var(--text-3)">加载中…</td></tr>
                <tr v-else-if="!adjHistory.length"><td colspan="6" style="color:var(--text-3)">该人员暂无历史微调记录</td></tr>
                <tr v-for="l in adjHistory" v-else :key="l.id">
                  <td>{{ l.ym }}</td>
                  <td style="white-space:nowrap">{{ formatLogTime(l.created_at) }}</td>
                  <td>{{ formatLogChanges(l.changes) }}</td>
                  <td class="num">{{ l.row_after && l.row_after.net != null ? money(l.row_after.net) : '' }}</td>
                  <td>{{ l.reason }}</td><td>{{ l.operator }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <div class="row end" style="margin-top:14px">
          <button class="btn" @click="closeAdjust">取消</button>
          <button class="btn primary" :disabled="!!reqAttError" @click="saveAdjust">保存微调</button>
        </div>
      </div>
    </div>

    <!-- 季度/半年度绩效系数录入弹窗 -->
    <div v-if="coefDialog.show" class="modal-mask" @mousedown.self="closeCoefDialog">
      <div class="modal" style="width:860px;position:relative">
        <div @click="closeCoefDialog" title="关闭" style="position:absolute;top:10px;right:14px;width:30px;height:30px;line-height:30px;text-align:center;border-radius:50%;background:var(--bg-subtle);color:var(--text-3);font-size:16px;font-weight:600;cursor:pointer;z-index:20;box-shadow:0 0 0 4px var(--bg-card)"><Icon name="close" /></div>
        <h3>绩效系数录入 — {{ ui.month }}</h3>
        <div class="msg info">
          本季度周期：<b>{{ coefDialog.period }}</b>
          <template v-if="coefDialog.half_period">；半年度周期：<b>{{ coefDialog.half_period }}</b></template>
          。请为以下管理/总部人员录入系数（未录入者该周期绩效按 0 计）。
        </div>
        <div v-if="coefDialog.loading" class="msg info">加载中…</div>
        <div v-else-if="coefDialog.err" class="msg err">{{ coefDialog.err }}</div>
        <template v-else>
          <div v-if="coefDialog.items.length" class="table-wrap" style="max-height:420px">
            <table class="tb">
              <thead>
                <tr>
                  <th>姓名</th><th>项目</th><th>职位</th><th>薪酬档位</th><th>类型</th>
                  <th>季度系数</th><th v-if="coefDialog.half_period">半年度系数</th><th>状态</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="it in coefDialog.items" :key="it.staff_legacy_id">
                  <td>{{ it.name }}</td><td>{{ it.project }}</td><td>{{ it.position || '' }}</td>
                  <td>
                    <span v-if="it.pay_grade">{{ it.pay_grade }}</span>
                    <span v-else class="tag orange"><Icon name="warning" /> 未同步</span>
                  </td>
                  <td>{{ it.person_type === 'manager' ? '管理' : '总部' }}</td>
                  <td><input type="number" step="0.01" v-model="it.coef" style="width:90px" /></td>
                  <td v-if="coefDialog.half_period"><input type="number" step="0.01" v-model="it.half_coef" style="width:90px" /></td>
                  <td>
                    <span :class="`tag ${it.coef !== null && it.coef !== '' ? 'green' : 'orange'}`">
                      {{ it.coef !== null && it.coef !== '' ? '已录入' : '未录入' }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="msg info">本季度暂无需录入系数的管理/总部人员。</div>
        </template>
        <div class="row end" style="margin-top:14px">
          <button class="btn" @click="closeCoefDialog">取消</button>
          <button class="btn primary" :disabled="coefDialog.saving || !coefDialog.items.length" @click="saveCoef">
            {{ coefDialog.saving ? '保存中…' : '保存系数' }}
          </button>
        </div>
      </div>
    </div>

    <!-- 删除当月薪资数据确认弹窗（按当前维度） -->
    <div v-if="deleteDialog.show" class="modal-mask" @mousedown.self="deleteDialog.show = false">
      <div class="modal" style="width:520px;position:relative">
        <div @click="deleteDialog.show = false" title="关闭" style="position:absolute;top:10px;right:14px;width:30px;height:30px;line-height:30px;text-align:center;border-radius:50%;background:var(--bg-subtle);color:var(--text-3);font-size:16px;font-weight:600;cursor:pointer;z-index:20;box-shadow:0 0 0 4px var(--bg-card)"><Icon name="close" /></div>
        <h3 style="color:var(--danger)">删除 {{ ui.month }} {{ deleteDialog.typeLabel }}薪资数据</h3>
        <div class="msg err"><Icon name="warning" /> 该操作不可恢复！仅删除该月{{ deleteDialog.typeLabel }}薪资核算结果及这些人员的微调日志，其他维度（员工/管理/案场/总部）数据不受影响。</div>
        <div v-if="deleteDialog.loading" class="msg info">查询删除范围…</div>
        <div v-else-if="deleteDialog.err" class="msg err">{{ deleteDialog.err }}</div>
        <template v-else-if="deleteDialog.scope">
          <table class="tb">
            <tbody>
              <tr><td style="width:110px;color:#64748b">删除维度</td><td>{{ deleteDialog.scope.scope_label || deleteDialog.typeLabel }}</td></tr>
              <tr><td style="color:#64748b">删除行数</td><td class="num">{{ deleteDialog.scope.total_rows }}</td></tr>
              <tr><td style="color:#64748b">微调日志</td><td class="num">{{ deleteDialog.scope.adjust_logs }} 条</td></tr>
              <tr><td style="color:#64748b">涉及项目</td><td>{{ (deleteDialog.scope.projects || []).join('、') }}</td></tr>
              <tr><td style="color:#64748b">应发合计</td><td class="num">{{ money(deleteDialog.scope.total_gross) }}</td></tr>
              <tr><td style="color:#64748b">实发合计</td><td class="num">{{ money(deleteDialog.scope.total_net) }}</td></tr>
            </tbody>
          </table>
        </template>
        <div class="row end" style="margin-top:14px">
          <button class="btn" @click="deleteDialog.show = false">取消</button>
          <button class="btn danger" :disabled="deleteDialog.loading || !deleteDialog.scope || deleteDialog.deleting" @click="confirmDelete">
            {{ deleteDialog.deleting ? '删除中…' : '确认删除（不可恢复）' }}
          </button>
        </div>
      </div>
    </div>

    <!-- 删除日志弹窗 -->
    <div v-if="deleteLogsDialog.show" class="modal-mask" @mousedown.self="deleteLogsDialog.show = false">
      <div class="modal" style="width:880px;position:relative">
        <div @click="deleteLogsDialog.show = false" title="关闭" style="position:absolute;top:10px;right:14px;width:30px;height:30px;line-height:30px;text-align:center;border-radius:50%;background:var(--bg-subtle);color:var(--text-3);font-size:16px;font-weight:600;cursor:pointer;z-index:20;box-shadow:0 0 0 4px var(--bg-card)"><Icon name="close" /></div>
        <h3>薪资删除日志<button class="btn sm" style="margin-left:8px" @click="exportDeleteLogs">导出日志</button></h3>
        <div v-if="deleteLogsDialog.loading" class="msg info">加载中…</div>
        <div v-else-if="!deleteLogsDialog.logs.length" class="msg info">暂无删除日志。</div>
        <div v-else class="table-wrap" style="max-height:420px">
          <table class="tb">
            <thead><tr><th>时间</th><th>操作人</th><th>月份</th><th>维度</th><th>总行数</th><th>员工/管理/案场/总部</th><th>微调日志</th><th>应发合计</th><th>实发合计</th><th>涉及项目</th></tr></thead>
            <tbody>
              <tr v-for="l in deleteLogsDialog.logs" :key="l.id">
                <td style="white-space:nowrap">{{ formatLogTime(l.created_at) }}</td>
                <td>{{ l.operator }}</td>
                <td>{{ l.ym }}</td>
                <td>{{ l.scope.scope_label || '全部维度' }}</td>
                <td class="num">{{ l.scope.total_rows }}</td>
                <td class="num">{{ l.scope.staff_rows }}/{{ l.scope.manager_rows }}/{{ l.scope.case_rows }}/{{ l.scope.hq_rows }}</td>
                <td class="num">{{ l.scope.adjust_logs }}</td>
                <td class="num">{{ money(l.scope.total_gross) }}</td>
                <td class="num">{{ money(l.scope.total_net) }}</td>
                <td>{{ (l.scope.projects || []).join('、') }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- 导入预览 - 列匹配确认对话框 -->
    <div v-if="previewVisible" class="modal-mask" @click.self="previewVisible = false">
      <div class="modal" style="max-width:760px;max-height:82vh;overflow:auto">
        <h3>确认列匹配（{{ previewSheets.length }} 个Sheet）</h3>
        <p style="margin:8px 0;color:#666">检查每列对应的系统字段，匹配错误的可手动修改；<span style="color:#d93025">标红为必需字段</span>（姓名、应发工资合计、本月个税）。</p>
        <div v-for="(s, si) in previewSheets" :key="si" style="margin-bottom:16px;border:1px solid #eee;padding:10px;border-radius:6px">
          <div style="font-weight:600;margin-bottom:8px">
            Sheet：{{ s.sheet_name }} <span style="color:#1a73e8">→ {{ s.ym || '无法识别月份' }}</span>
            <span style="color:#999;font-weight:400">（{{ s.data_rows }} 行数据）</span>
          </div>
          <table class="tb" style="width:100%;font-size:13px">
            <thead><tr><th style="width:40%">Excel列名</th><th style="width:50%">对应系统字段</th><th style="width:10%"></th></tr></thead>
            <tbody>
              <tr v-for="(col, ci) in s.columns" :key="ci">
                <td>{{ col.excel_name }}</td>
                <td>
                  <select v-model="col.matched_field" style="width:100%;padding:4px;border:1px solid #ddd;border-radius:4px">
                    <option value="">— 不导入 —</option>
                    <option v-for="(label, key) in previewFieldLabels" :key="key" :value="key">
                      {{ label }}<span v-if="previewRequired.includes(key)" style="color:#d93025"> *</span>
                    </option>
                  </select>
                </td>
                <td>
                  <span v-if="previewRequired.includes(col.matched_field)" style="color:#d93025;font-size:16px">●</span>
                  <span v-else-if="col.matched_field" style="color:#188038;font-size:16px">●</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div style="text-align:right;margin-top:12px;display:flex;gap:8px;justify-content:flex-end">
          <button class="btn" @click="previewVisible = false">取消</button>
          <button class="btn primary" @click="confirmImport">确认导入</button>
        </div>
      </div>
    </div>

    <!-- 核算版本历史对话框 -->
    <div v-if="snapVisible" class="modal-mask" @click.self="snapVisible = false">
      <div class="modal" style="max-width:680px">
        <h3>{{ ui.month }} {{ TP_META[snapType]?.noun || '员工' }}核算版本历史</h3>
        <p style="margin:8px 0;color:#666">每次核算自动生成版本快照，可回退到任意历史版本。</p>
        <div v-if="snapList.length === 0" class="msg info">暂无历史版本</div>
        <table v-else class="tb" style="width:100%;font-size:13px">
          <thead><tr><th>版本</th><th>人数</th><th>应发合计</th><th>实发合计</th><th>操作人</th><th>时间</th><th></th></tr></thead>
          <tbody>
            <tr v-for="s in snapList" :key="s.id">
              <td>v{{ s.version }}</td>
              <td>{{ s.headcount }}</td>
              <td>{{ money(s.gross_total) }}</td>
              <td>{{ money(s.net_total) }}</td>
              <td>{{ s.operator || '-' }}</td>
              <td>{{ formatLogTime(s.created_at) }}</td>
              <td><button class="btn sm danger" @click="revertSnapshot(s)">回退</button></td>
            </tr>
          </tbody>
        </table>
        <div style="text-align:right;margin-top:12px">
          <button class="btn" @click="snapVisible = false">关闭</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount, nextTick, watch } from 'vue'
import { api, download } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { money } from '@/utils/format'
import { toast } from '@/utils/toast'
import { initStickyCols } from '@/utils/dom'
import { vDisableWheel } from '@/directives/disableWheel'
import { ADJUST_GROUPS, FIELD_CN, computeAdjustChanges, payTotalRow, payDeptOptions, filterPayRows, isQuarterEndMonth, coefEntryLabel, isZeroPayRow, buildCalcNotice, archiveBlockerText, formatLogChanges, formatLogTime, adjustDisabledReason, lockedRecalcConfirmText } from './payrollLogic'
import ResultNotice from './ResultNotice.vue'
import Icon from '@/components/Icon.vue'
import EmptyState from '@/components/EmptyState.vue'

const auth = useAuthStore()
const ui = useUiStore()

const isAdmin = computed(() => auth.user && auth.user.role === 'admin')
const STATUS_TAG = { 正式: 'green', 新聘: 'blue', 转正: 'purple', 试用: 'orange', 离职: 'gray' }
const PAY_HEADS = ['项目', '部门', '职位', '姓名', '员工状态', '入职日期', '固定月薪', '基本工资', '应出勤', '出勤', '绩效计薪', '系数',
  '基本工资(折算)', '绩效工资', '病假天数', '病假工资', '夜班/话费', '餐补', '其他补贴', '奖励', '补发工资', '福利',
  '扣罚', '迟早扣', '缺卡扣', '其他扣', '工装扣', '应发合计', '社保合计', '附加扣除', '本月个税', '个税补差', '实发工资', '操作']
// 管理/案场/总部表：固定数据列（不含末列「操作」，操作列在模板中固定渲染于季度明细列之后，避免列错位）
const payHeadsData = PAY_HEADS.slice(0, -1)
// 微调弹窗字段组（出勤四项之后），顺序复刻 openAdjust
const ADJ_TAIL_GROUPS = ADJUST_GROUPS.slice(1)
const TP_META = {
  mgr: {
    title: '管理人员核算（仅总部 · 所有项目管理人员汇总）', calcBtn: '管理人员核算', exportBtn: '导出管理人员工资表（全部项目）', noun: '管理人员',
    hint: '管理人员（人员档案中勾选"是否管理人员"）不参与项目工资表核算，由这里按月份汇总所有项目管理人员单独核算生成管理人员工资表；仅总部可查看/导出/锁定，项目账号不可见。',
    tableHint: '管理人员工资表仅总部可见；项目账号无法查看/导出。归档锁定后禁止修改、重算，仅超管可解锁。微调操作与项目工资表一致。',
    empty: '该月暂无管理人员核算数据。点击"管理人员核算"生成。',
    export: () => download(`/api/export/managers?ym=${ui.month}`, `管理人员工资表_${ui.month}.xlsx`),
    calcApi: '/api/payroll/calc-managers', listApi: '/api/payroll?ym=&type=manager',
  },
  case: {
    title: '案场人员核算（仅总部 · 所有项目案场人员汇总）', calcBtn: '案场人员核算', exportBtn: '导出案场人员工资表（全部项目）', noun: '案场人员',
    hint: '案场人员（人员档案中勾选"是否案场人员"）不参与项目工资表核算，由这里按月份汇总所有项目案场人员单独核算生成案场人员工资表；各项目可查看/导出本项目案场人员。',
    tableHint: '案场人员工资表各项目可查看/导出本项目数据；归档锁定后禁止修改、重算，仅超管可解锁。微调操作与项目工资表一致。',
    empty: '该月暂无案场人员核算数据。点击"案场人员核算"生成。',
    export: () => download(`/api/export/case-staff?ym=${ui.month}`, `案场人员工资表_${ui.month}.xlsx`),
    calcApi: '/api/payroll/calc-case', listApi: '/api/payroll?ym=&type=case',
  },
  hq: {
    title: '总部人员核算（仅总部 · 物业总部所有人员汇总）', calcBtn: '总部人员核算', exportBtn: '导出总部人员工资表', noun: '总部人员',
    hint: '物业总部所有人员（不区分是否管理人员/案场人员标记）不参与项目工资表与管理/案场人员核算，由这里单独核算生成总部人员工资表；总部考勤表随项目考勤单独上传（项目=物业总部）。仅总部可查看/导出/锁定。',
    tableHint: '总部人员工资表仅总部可见；项目账号无法查看/导出。归档锁定后禁止修改、重算，仅超管可解锁。微调操作与项目工资表一致。',
    empty: '该月暂无总部人员核算数据。请先上传物业总部考勤表，再点击"总部人员核算"生成。',
    export: () => download(`/api/export/hq-staff?ym=${ui.month}`, `总部人员工资表_${ui.month}.xlsx`),
    calcApi: '/api/payroll/calc-hq', listApi: '/api/payroll?ym=&type=hq',
  },
}

const payTab = ref('emp')
const calcProjects = ref(auth.projects.slice())
const calcMsg = ref('')
const calcNotice = ref(null)
const histFile = ref(null)
// 导入预览相关
const previewVisible = ref(false)
const previewSheets = ref([])
const previewFieldLabels = ref({})
const previewRequired = ref([])
const pendingImportFile = ref(null)
// 版本历史相关
const snapVisible = ref(false)
const snapType = ref('staff')
const snapList = ref([])
const empRows = ref([])
const empMeta = ref({})
const empErr = ref('')
const empArchived = ref(false)
const payProjFilter = ref('')
const payDeptFilter = ref('')
const paySel = ref('')
const typeRows = reactive({ mgr: [], case: [], hq: [] })
const typeLogs = reactive({ mgr: [], case: [], hq: [] })
const typeArchived = reactive({ mgr: false, case: false, hq: false })
const typeAdjusted = reactive({ mgr: [], case: [], hq: [] })
const typeErr = reactive({ mgr: '', case: '', hq: '' })
const typeNotice = reactive({ mgr: null, case: null, hq: null })
const typeProjFilter = reactive({ mgr: '', case: '', hq: '' })
const typeSel = reactive({ mgr: '', case: '', hq: '' })
const typeTableEls = {}
const payTable = ref(null)
const attStatus = ref({ projects: [] })

// 微调弹窗
const adjRow = ref(null)
const adjValues = reactive({})
const adjRemark = ref('')
const adjReason = ref('')
const adjHistory = ref([])
const adjHistoryLoading = ref(false)
const reqAttError = computed(() => {
  const v = Number(adjValues.req_att)
  if (!Number.isFinite(v) || v <= 0) return '应出勤必须大于0'
  if (!Number.isInteger(v)) return '应出勤必须为整数'
  return ''
})

// 季度/半年度系数录入弹窗
const coefDialog = reactive({ show: false, loading: false, saving: false, err: '', ym: '', period: '', half_period: null, items: [] })
// 管理/总部 tab 季度系数录入状态（季度末月才加载），用于页面级「已录/未录」提示
const coefStatus = reactive({ mgr: null, hq: null })

// 按维度删除当月薪资数据：确认弹窗 + 删除日志弹窗（tp 为前端 tab 键，apiType 为后端维度参数）
const DELETE_TYPE_LABEL = { staff: '员工', mgr: '管理人员', case: '案场人员', hq: '总部人员' }
const DELETE_API_TYPE = { staff: 'staff', mgr: 'manager', case: 'case', hq: 'hq' }
const deleteDialog = reactive({ show: false, loading: false, deleting: false, scope: null, err: '', type: 'staff', typeLabel: '员工' })
const deleteLogsDialog = reactive({ show: false, loading: false, logs: [] })

const projChecks = computed(() => auth.projects.filter((p) => p !== '物业总部'))

const empFiltered = computed(() => filterPayRows(empRows.value, payProjFilter.value, payDeptFilter.value))
const payDepts = computed(() => payDeptOptions(empRows.value, payProjFilter.value))
const tot = computed(() => payTotalRow(empFiltered.value))
const typeFiltered = computed(() => ({
  mgr: typeRows.mgr.filter((r) => !typeProjFilter.mgr || r.project === typeProjFilter.mgr),
  case: typeRows.case.filter((r) => !typeProjFilter.case || r.project === typeProjFilter.case),
  hq: typeRows.hq,
}))
const typeTot = computed(() => ({
  mgr: payTotalRow(typeFiltered.value.mgr),
  case: payTotalRow(typeFiltered.value.case),
  hq: payTotalRow(typeFiltered.value.hq),
}))

// 微调日志：列表接口已按 id 倒序（最新在前），最多展示 50 条
const empLogs = computed(() => (empMeta.value.logs || []).slice(0, 50))
// 微调高亮：本月有微调日志的人员集合（后端 adjusted_staff_ids），行标黄+“调”标签
function isAdjusted(r) {
  const ids = payTab.value === 'emp' ? (empMeta.value.adjusted_staff_ids || []) : (typeAdjusted[payTab.value] || [])
  return ids.includes(r.staff_id)
}

// 微调禁用原因（问题5）：锁定或项目账号 → 按钮置灰并给出明确提示
const empAdjustReason = computed(() => adjustDisabledReason(empArchived.value, isAdmin.value))
function typeAdjustReason(tp) {
  return adjustDisabledReason(typeArchived[tp], isAdmin.value)
}

/**
 * 重算接口统一处理归档保护 409：首次返回锁定名单 → 二次确认 → 带 force 重试。
 * callApi(force) 返回 Promise；用户取消时返回 { __cancelled: true }。
 */
async function calcWithLockGuard(callApi) {
  try {
    return await callApi(false)
  } catch (e) {
    if (e && e.status === 409 && e.payload && e.payload.need_confirm) {
      if (!confirm(lockedRecalcConfirmText(e.payload))) return { __cancelled: true }
      return await callApi(true)
    }
    throw e
  }
}

const attStatusHtml = computed(() => {
  let s = `<div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:8px;padding:5px 10px;background:#f8fafc;border-radius:6px;border:1px solid #e2e8f0"><span style="font-weight:600;font-size:12px;color:#475569">考勤上传：</span>`
  for (const p of attStatus.value.projects || []) {
    const color = p.uploaded ? '#16a34a' : '#94a3b8'
    const bg = p.uploaded ? '#f0fdf4' : '#f1f5f9'
    const tip = p.uploaded ? `${p.count}人 ${p.uploaded_at} by ${p.uploaded_by}` : '未上传'
    s += `<span title="${tip}" style="color:${color};background:${bg};border:1px solid ${color}33;padding:1px 8px;border-radius:4px;font-size:11px;font-weight:500">${p.project}：${p.uploaded ? '已上传' : '未上传'}</span>`
  }
  return s + `</div>`
})

// 归档按钮（复刻 archiveBtns / *ArchiveBtns 渲染规则）
const archiveHtml = computed(() =>
  empArchived.value
    ? `<span class="tag red">已归档</span> <button class="btn warn sm" data-act="unlock">解锁归档</button>`
    : empRows.value.length
      ? `<button class="btn success sm" data-act="lock">确认归档锁定</button>`
      : ''
)
const typeArchiveHtml = computed(() => {
  const out = {}
  for (const tp of ['mgr', 'case', 'hq']) {
    out[tp] = typeArchived[tp]
      ? `<span class="tag red">已归档锁定</span> <button class="btn warn sm" data-act="unlock">解锁归档</button>`
      : typeRows[tp].length
        ? `<button class="btn success sm" data-act="lock">确认归档锁定</button>`
        : ''
  }
  return out
})

async function loadAttStatus() {
  try {
    attStatus.value = await api(`/api/attendance/status?ym=${ui.month}`)
  } catch (e) { attStatus.value = { projects: [] } }
}

async function loadPayroll() {
  empErr.value = ''
  try {
    const [data, st] = await Promise.all([api(`/api/payroll?ym=${ui.month}`), api(`/api/attendance/status?ym=${ui.month}`)])
    attStatus.value = st
    empRows.value = data.rows || []
    empArchived.value = !!data.archived
    empMeta.value = data
  } catch (e) { empErr.value = e.message }
}

// 微调日志 Excel 导出（仅总部管理员）：当月全部微调记录留档对账
function exportAdjustLogs() {
  download(`/api/payroll/adjust-logs/export?ym=${ui.month}`, `微调日志_${ui.month}.xlsx`)
}

// 按维度删除：首次请求 409 拿范围统计，force 执行删除；维度内已归档被后端 400 拦截提示先解锁
async function openDeleteDialog(tp = 'staff') {
  deleteDialog.type = DELETE_API_TYPE[tp] || 'staff'
  deleteDialog.typeLabel = DELETE_TYPE_LABEL[tp] || '员工'
  deleteDialog.show = true
  deleteDialog.loading = true
  deleteDialog.err = ''
  deleteDialog.scope = null
  try {
    await api('/api/payroll/delete-month', { body: { ym: ui.month, type: deleteDialog.type } })
  } catch (e) {
    if (e.status === 409 && e.payload && e.payload.need_confirm) {
      deleteDialog.scope = e.payload.scope
    } else {
      deleteDialog.err = e.message
    }
  } finally { deleteDialog.loading = false }
}

async function confirmDelete() {
  deleteDialog.deleting = true
  deleteDialog.err = ''
  try {
    const r = await api('/api/payroll/delete-month', { body: { ym: ui.month, type: deleteDialog.type, force: true } })
    toast(`已删除 ${ui.month} ${deleteDialog.typeLabel}薪资数据（${r.deleted.total_rows} 行，微调日志 ${r.deleted.adjust_logs} 条）`)
    deleteDialog.show = false
    reloadActive()
  } catch (e) { deleteDialog.err = e.message } finally { deleteDialog.deleting = false }
}

async function openDeleteLogs() {
  deleteLogsDialog.show = true
  deleteLogsDialog.loading = true
  try {
    const r = await api('/api/payroll/delete-logs')
    deleteLogsDialog.logs = r.logs || []
  } catch (e) { toast(e.message, false) } finally { deleteLogsDialog.loading = false }
}

function exportDeleteLogs() {
  download('/api/payroll/delete-logs/export', '薪资删除日志.xlsx')
}

async function loadType(tp) {
  typeErr[tp] = ''
  try {
    const url = TP_META[tp].listApi.replace('ym=', `ym=${ui.month}`)
    const [data, st] = await Promise.all([api(url), api(`/api/attendance/status?ym=${ui.month}`)])
    attStatus.value = st
    typeRows[tp] = data.rows || []
    typeLogs[tp] = (data.logs || []).slice(0, 50)
    typeAdjusted[tp] = data.adjusted_staff_ids || []
    typeArchived[tp] = !!data.archived
    typeProjFilter[tp] = ''
    typeSel[tp] = ''
    nextTick(() => initStickyCols(typeTableEls[tp], 4))
    loadCoefStatus(tp)
  } catch (e) { typeErr[tp] = e.message }
}

function switchTab(t) {
  payTab.value = t
  if (t === 'emp') loadPayroll()
  else loadType(t)
}

function reloadActive() {
  if (payTab.value === 'emp') loadPayroll()
  else loadType(payTab.value)
}

watch(() => ui.month, reloadActive)
// 前四列吸附（复刻 initStickyCols）：数据/筛选/tab 变化后重新测量
watch([empFiltered, payTab], () => nextTick(() => initStickyCols(payTable.value, 4)))

function toggleCalcProj(p, on) {
  if (on && !calcProjects.value.includes(p)) calcProjects.value = [...calcProjects.value, p]
  if (!on) calcProjects.value = calcProjects.value.filter((x) => x !== p)
}

function escHtml(s) {
  return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/\n/g, '<br>')
}

async function doCalc() {
  if (!calcProjects.value.length) return toast('请至少选择一个项目', false)
  if (!confirm(`确认核算 ${ui.month}：${calcProjects.value.length} 个项目？同月重复核算将自动覆盖旧数据。`)) return
  try {
    const r = await calcWithLockGuard((force) => api('/api/payroll/calc', {
      body: { ym: ui.month, projects: calcProjects.value, force },
    }))
    if (r.__cancelled) return
    calcNotice.value = buildCalcNotice({
      title: `${ui.month} 员工核算完成`,
      count: r.count, skipped: r.skipped, missing: r.missing, warnings: r.warnings,
    })
    calcMsg.value = ''
    loadPayroll()
  } catch (e) {
    calcNotice.value = null
    calcMsg.value = `<div class="msg err">${escHtml(e.message)}</div>`
  }
}

function downloadHistoryTemplate() {
  const y = ui.month.slice(0, 4)
  download(`/api/payroll/history-template?year=${y}`, `${y}年历史工资导入模板.xlsx`)
}

async function importHistory(e) {
  const f = e.target.files[0]
  if (!f) return
  const form = new FormData()
  form.append('file', f)
  try {
    const r = await api('/api/payroll/import-preview', { form })
    if (!r.ok) { calcMsg.value = `<div class="msg err">${r.error}</div>`; return }
    previewSheets.value = r.sheets || []
    previewFieldLabels.value = r.field_labels || {}
    previewRequired.value = r.required_fields || []
    pendingImportFile.value = f
    previewVisible.value = true
  } catch (err) { calcMsg.value = `<div class="msg err">${err.message}</div>` }
  finally { e.target.value = '' }
}

async function confirmImport() {
  // 校验必需字段
  const required = previewRequired.value
  const missing = []
  for (const s of previewSheets.value) {
    const matched = new Set((s.columns || []).map(c => c.matched_field).filter(Boolean))
    for (const fld of required) {
      if (!matched.has(fld)) {
        missing.push(`${s.ym || s.sheet_name} 缺少「${previewFieldLabels.value[fld] || fld}」`)
      }
    }
  }
  if (missing.length) {
    alert('以下必需字段未匹配：\n' + missing.join('\n'))
    return
  }
  // 构建用户确认的列映射：{ sheetName: { excelName: fieldKey } }
  const colMapping = {}
  for (const s of previewSheets.value) {
    const map = {}
    for (const col of (s.columns || [])) {
      if (col.matched_field) map[col.excel_name] = col.matched_field
    }
    colMapping[s.sheet_name] = map
  }
  const form = new FormData()
  form.append('file', pendingImportFile.value)
  form.append('col_mapping', JSON.stringify(colMapping))
  previewVisible.value = false
  try {
    const r = await api('/api/payroll/import-history', { form })
    let msg = `导入完成：处理 ${r.sheets} 个月份，新增 ${r.inserted} 行，更新 ${r.updated} 行`
    if (r.skipped_before_hire) msg += `，跳过入职前 ${r.skipped_before_hire} 行`
    if (r.errors && r.errors.length) {
      msg += '\n⚠ ' + r.errors.slice(0, 15).join('\n')
      if (r.errors.length > 15) msg += `\n...等共 ${r.errors.length} 条`
    }
    let msgHtml = msg.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/\n/g, '<br>')
    if (r.error_file) {
      msgHtml += `<br><button class="btn" id="dlImpErrBtn" style="margin-top:8px">下载错误报告（${r.errors.length} 条明细）</button>`
    }
    calcMsg.value = `<div class="msg ${r.errors && r.errors.length ? 'info' : 'ok'}">${msgHtml}</div>`
    if (r.error_file) {
      nextTick(() => {
        document.getElementById('dlImpErrBtn')?.addEventListener('click', () =>
          download(`/api/payroll/import-history/error-report/${r.error_file}`, '历史工资导入错误报告.xlsx'))
      })
    }
    loadPayroll()
  } catch (err) { calcMsg.value = `<div class="msg err">${err.message}</div>` }
  finally { pendingImportFile.value = null }
}

// ===== 版本历史 =====
async function openSnapshots(tp) {
  snapType.value = tp
  try {
    const r = await api(`/api/payroll/snapshots?ym=${ui.month}&person_type=${tp}`)
    snapList.value = r.list || []
    snapVisible.value = true
  } catch (e) { alert('加载版本历史失败：' + e.message) }
}

async function revertSnapshot(s) {
  if (!confirm(`确认回退到 ${ui.month} 第 v${s.version} 版？\n当前数据将被该版本覆盖，此操作不可撤销。`)) return
  try {
    const r = await api('/api/payroll/revert-snapshot', { body: { snapshot_id: s.id } })
    alert(`回退成功：删除 ${r.deleted} 行，恢复 ${r.restored} 行`)
    snapVisible.value = false
    // 刷新当前tab数据
    if (snapType.value === 'staff') loadPayroll()
    else loadType(snapType.value)
  } catch (e) { alert('回退失败：' + e.message) }
}

async function doCalcType(tp) {
  const label = TP_META[tp].calcBtn
  const scope = tp === 'mgr' ? '（所有项目管理人员）' : tp === 'case' ? '（所有项目案场人员）' : '（物业总部所有人员）'
  if (!confirm(`确认核算 ${ui.month} ${label}${scope}？同月重复核算将覆盖旧数据。`)) return
  try {
    const r = await calcWithLockGuard((force) => api(TP_META[tp].calcApi, { body: { ym: ui.month, force } }))
    if (r.__cancelled) return
    typeNotice[tp] = buildCalcNotice({
      title: `${ui.month} ${TP_META[tp].noun}核算完成`,
      count: r.count, skipped: r.skipped, missing: r.missing, warnings: r.warnings,
    })
    typeErr[tp] = ''
    loadType(tp)
    loadPayroll()
  } catch (e) {
    typeNotice[tp] = null
    typeErr[tp] = e.message
  }
}

async function postArchive(body) {
  try {
    await api('/api/payroll/archive', { body })
    toast(body.locked ? '已归档锁定' : '已解锁')
  } catch (e) {
    if (e.status === 409 && e.payload && e.payload.need_confirm) {
      if (confirm(archiveBlockerText(e.payload.blockers || []))) {
        try {
          await api('/api/payroll/archive', { body: { ...body, force: true } })
          toast('已归档锁定（已确认忽略异常）')
        } catch (e2) { alert(e2.message); return }
      } else { return }
    } else { alert(e.message); return }
  }
  reloadActive()
}

async function setArchive(locked) {
  postArchive({ ym: ui.month, locked })
}

async function setArchiveType(tp, locked) {
  const scope = tp === 'mgr' ? '管理人员' : tp === 'case' ? '案场人员' : '总部人员'
  if (!confirm(locked ? `确认归档锁定${scope}工资表？锁定后禁止修改/重算，仅超管可解锁。` : '确认解锁归档？')) return
  postArchive({ ym: ui.month, locked, type: tp === 'mgr' ? 'manager' : tp })
}

// 归档按钮通过事件委托响应（v-html 内无法绑定 Vue 事件）
function onCardClick(e) {
  const act = e.target.closest && e.target.closest('[data-act]')
  if (!act) return
  const locked = act.dataset.act === 'lock'
  if (payTab.value === 'emp') setArchive(locked)
  else setArchiveType(payTab.value, locked)
}

function onPayProjChange() {
  if (!payDepts.value.includes(payDeptFilter.value)) payDeptFilter.value = ''
  paySel.value = ''
}

function exportProject() {
  // 项目筛选=全部项目时导出全部项目明细（后端 project 留空即全部），不能再回退到 auth.projects[0]——
  // 首个项目通常是物业公司总部，其总部人员行被项目表排除，会误报"无核算数据"
  const p = payProjFilter.value || ''
  const label = p || '全部项目'
  download(`/api/export/project?ym=${ui.month}&project=${encodeURIComponent(p)}`, `${label}_${ui.month}工资表.xlsx`)
}
function exportType(tp) {
  TP_META[tp].export()
}

function openAdjust(r) {
  // 双保险（问题5）：按钮已置灰，此处防止旧数据/异常入口在锁定或无权限时打开弹窗
  const archived = payTab.value === 'emp' ? empArchived.value : typeArchived[payTab.value]
  const reason = adjustDisabledReason(!!archived, isAdmin.value)
  if (reason) return toast(reason, false)
  adjRow.value = r
  for (const g of ADJUST_GROUPS) for (const f of g) adjValues[f] = r[f] === null || r[f] === undefined ? '' : String(r[f])
  adjRemark.value = r.remark || ''
  adjReason.value = ''
  adjHistory.value = []
  loadAdjustHistory(r.staff_id)
}

// 弹窗内单人历史微调记录（跨月份，后端最多返回 100 条、时间倒序）
async function loadAdjustHistory(staffId) {
  adjHistoryLoading.value = true
  try {
    const data = await api(`/api/payroll/adjust-logs?staff_id=${encodeURIComponent(staffId)}`)
    adjHistory.value = data.logs || []
  } catch (e) {
    adjHistory.value = []
  } finally {
    adjHistoryLoading.value = false
  }
}

function closeAdjust() {
  adjRow.value = null
  adjHistory.value = []
}

async function saveAdjust() {
  const reason = adjReason.value.trim()
  if (reqAttError.value) return toast(reqAttError.value, false)
  if (!reason) return toast('请填写修改原因', false)
  const changes = computeAdjustChanges(adjRow.value, adjValues, adjRemark.value)
  if (!Object.keys(changes).length) { closeAdjust(); return toast('没有修改') }
  try {
    await api('/api/payroll/adjust', { body: { ym: ui.month, staff_id: adjRow.value.staff_id, fields: changes, reason } })
    closeAdjust()
    toast('微调已保存，个税已联动重算')
    loadPayroll()
    if (payTab.value !== 'emp') loadType(payTab.value)
  } catch (e) { alert(e.message) }
}

async function loadCoefStatus(tp) {
  coefStatus[tp] = null
  if ((tp !== 'mgr' && tp !== 'hq') || !isQuarterEndMonth(ui.month)) return
  try {
    const cat = tp === 'hq' ? 'hq' : 'manager'
    const r = await api(`/api/payroll/period-coef/pending?ym=${ui.month}&category=${cat}`)
    if (!r.ok) return
    const items = r.items || []
    coefStatus[tp] = {
      period: r.period,
      total: items.length,
      saved: items.filter((x) => x.coef !== null && x.coef !== undefined && x.coef !== '').length,
    }
  } catch (e) { coefStatus[tp] = null }
}

// 页面级提示：本季度系数已录/未录（未录或漏录时季度绩效会按 0 计并报 missing_coef）
function coefStatusText(tp) {
  const s = coefStatus[tp]
  if (!s || !s.total) return ''
  return s.saved >= s.total ? `季度系数已录 ${s.saved}/${s.total}` : `季度系数未录全 ${s.saved}/${s.total}`
}

async function openCoefDialog(tab) {
  coefDialog.show = true
  coefDialog.loading = true
  coefDialog.err = ''
  coefDialog.ym = ui.month
  coefDialog.items = []
  try {
    // 按 tab 过滤人员类型：管理 tab 只列管理人员、总部 tab 只列总部人员（2026-10-20）
    const cat = tab === 'hq' ? 'hq' : 'manager'
    const r = await api(`/api/payroll/period-coef/pending?ym=${ui.month}&category=${cat}`)
    if (!r.ok) { coefDialog.err = r.error || r.message || '当前月份不是季度末月，无需录入季度系数'; coefDialog.loading = false; return }
    coefDialog.period = r.period
    coefDialog.half_period = r.half_period || null
    coefDialog.items = (r.items || []).map((it) => ({
      ...it,
      coef: it.coef === null || it.coef === undefined ? '' : String(it.coef),
      half_coef: it.half_coef === null || it.half_coef === undefined ? '' : String(it.half_coef),
    }))
  } catch (e) { coefDialog.err = e.message } finally { coefDialog.loading = false }
}

function closeCoefDialog() {
  coefDialog.show = false
}

async function saveCoef() {
  const items = []
  for (const it of coefDialog.items) {
    if (it.coef !== '' && it.coef !== null) {
      const v = parseFloat(it.coef)
      if (!isNaN(v)) items.push({ staff_legacy_id: it.staff_legacy_id, coef: v })
    }
  }
  const halfItems = []
  if (coefDialog.half_period) {
    for (const it of coefDialog.items) {
      if (it.half_coef !== '' && it.half_coef !== null) {
        const v = parseFloat(it.half_coef)
        if (!isNaN(v)) halfItems.push({ staff_legacy_id: it.staff_legacy_id, coef: v })
      }
    }
  }
  if (!items.length && !halfItems.length) return toast('请至少填写一个系数', false)
  coefDialog.saving = true
  try {
    if (items.length) {
      await api('/api/payroll/period-coef/save', { body: { period_type: 'quarterly', period_key: coefDialog.period, items } })
    }
    if (halfItems.length && coefDialog.half_period) {
      await api('/api/payroll/period-coef/save', { body: { period_type: 'half_year', period_key: coefDialog.half_period, items: halfItems } })
    }
    toast('系数已保存')
    closeCoefDialog()
    if (payTab.value === 'mgr' || payTab.value === 'hq') loadCoefStatus(payTab.value)
  } catch (e) { alert(e.message) } finally { coefDialog.saving = false }
}

onMounted(() => {
  document.addEventListener('click', onCardClick)
  calcProjects.value = auth.projects.slice()
  loadPayroll()
})
onBeforeUnmount(() => document.removeEventListener('click', onCardClick))
</script>

<style scoped>
tr.pay-sel td {
  background: #fff6d6 !important;
  color: #1f2937;
}
tr.row-zero-pay td {
  background: #fff7ed;
}
/* 微调高亮：本月有人工微调的行，琥珀底色+加粗姓名列，与选中/零实发行区分 */
tr.row-adjusted td {
  background: #fef3c7;
}
tr.row-adjusted td:nth-child(4) {
  font-weight: bold;
}
td.zero-pay {
  font-weight: bold;
  color: #c2410c !important;
}
td.pay-pos {
  font-weight: bold;
  color: #16a34a;
}
.remark-cell {
  max-width: 180px;
  white-space: normal;
  word-break: break-all;
  color: #64748b;
  font-size: 12px;
}
</style>
