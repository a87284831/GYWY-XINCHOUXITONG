<?php

namespace App\Http\Controllers\Api;

use App\Services\CalcRules;
use App\Services\PayrollCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PayrollWriteController extends ApiController
{
    /**
     * POST /api/payroll/calc
     * 参数：ym=YYYY-MM, projects=[string,...]
     */
    public function calculate(Request $request, PayrollCalculator $calc): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        $rawProjects = array_values(array_filter((array)$request->input('projects', []), 'is_string'));
        $projects = array_values(array_filter($rawProjects, fn ($p) => trim($p) !== '' && trim($p) !== PayrollCalculator::HQ_PROJECT));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym) || !$rawProjects) {
            return response()->json(['ok' => false, 'error' => '核算月份或项目无效'], 400);
        }
        if (!$projects) {
            return response()->json(['ok' => false, 'error' => '物业公司总部为总部人员载体项目，不参与员工核算，请到「总部人员核算」操作'], 400);
        }
        if ($this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '仅总部可核定薪资，项目账号无核定权限'], 403);
        }
        // 考勤必须锁定才能核算
        $notLocked = [];
        foreach ($projects as $p) {
            $row = DB::table('payroll_attendance')->where('record_key', $ym . '|' . $p)->first();
            if (!$row || !(bool) $row->locked) $notLocked[] = $p;
        }
        if ($notLocked) {
            return response()->json(['ok' => false, 'error' => '以下项目考勤尚未锁定为最终版本，不能核算：' . implode('、', $notLocked) . '。请通知项目人力上传并锁定考勤后再核算。'], 400);
        }
        // 锁定保护（问题5）：范围内已有核定锁定行时，首次 409，需 force 二次确认
        $blocked = $this->archivedCalcBlocker($request, $ym, false, false, false, $projects);
        if ($blocked) return $blocked;
        try {
            $result = $calc->calculate($ym, $projects);
            if (!empty($result['skipped'])) {
                \Illuminate\Support\Facades\Log::info('payroll.calc.skipped', ['ym' => $ym, 'projects' => $projects, 'reason' => $result['skipped']]);
            }
            $this->saveSnapshot($ym, 'staff', $account->name ?? $account->username);
            $this->logOp($request, '薪资核算', "{$ym} 员工工资核算，项目：" . implode('、', $projects) . "，共 {$result['count']} 人");
            return response()->json(['ok' => true, 'count' => $result['count'], 'skipped' => $result['skipped'] ?? [], 'missing' => $result['missing'] ?? [], 'warnings' => $result['warnings'] ?? [], 'removed' => $result['removed'] ?? []]);
        } catch (\Throwable $e) {
            return $this->calcError($e, '核算失败');
        }
    }

    /**
     * POST /api/payroll/calc-managers
     * 管理人员核算：参数 ym=YYYY-MM，一次汇总核算所有项目管理人员，生成管理人员工资表。
     * 仅总部可调用（项目账号无核定权限）。
     */
    public function calcManagers(Request $request, PayrollCalculator $calc): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '核算月份无效'], 400);
        }
        if ($this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '管理人员工资表仅总部可核算，项目账号无权限'], 403);
        }
        $blocked = $this->archivedCalcBlocker($request, $ym, true, false, false);
        if ($blocked) return $blocked;
        try {
            $result = $calc->calculateManagers($ym);
            $this->saveSnapshot($ym, 'mgr', $account->name ?? $account->username);
            $this->logOp($request, '薪资核算', "{$ym} 管理人员工资核算，共 {$result['count']} 人");
            return response()->json(['ok' => true, 'count' => $result['count'], 'skipped' => $result['skipped'], 'missing' => $result['missing'] ?? [], 'warnings' => $result['warnings'] ?? [], 'removed' => $result['removed'] ?? []]);
        } catch (\Throwable $e) {
            return $this->calcError($e, '管理人员核算失败');
        }
    }

    /**
     * POST /api/payroll/calc-case
     * 案场人员核算：参数 ym=YYYY-MM，一次汇总核算所有项目案场人员，生成案场人员工资表。
     * 仅总部可调用（项目账号无核定权限）。
     */
    public function calcCaseStaff(Request $request, PayrollCalculator $calc): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '核算月份无效'], 400);
        }
        if ($this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '案场人员工资表仅总部可核算，项目账号无权限'], 403);
        }
        $blocked = $this->archivedCalcBlocker($request, $ym, false, true, false);
        if ($blocked) return $blocked;
        try {
            $result = $calc->calculateCaseStaff($ym);
            $this->saveSnapshot($ym, 'case', $account->name ?? $account->username);
            $this->logOp($request, '薪资核算', "{$ym} 案场人员工资核算，共 {$result['count']} 人");
            return response()->json(['ok' => true, 'count' => $result['count'], 'skipped' => $result['skipped'], 'missing' => $result['missing'] ?? [], 'warnings' => $result['warnings'] ?? [], 'removed' => $result['removed'] ?? []]);
        } catch (\Throwable $e) {
            return $this->calcError($e, '案场人员核算失败');
        }
    }

    /**
     * POST /api/payroll/calc-hq
     * 总部人员核算：参数 ym=YYYY-MM，物业总部所有人员单独核算，生成总部人员工资表。
     * 仅总部可调用（项目账号无核定权限）。
     */
    public function calcHq(Request $request, PayrollCalculator $calc): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '核算月份无效'], 400);
        }
        if ($this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '总部人员工资表仅总部可核算，项目账号无权限'], 403);
        }
        $blocked = $this->archivedCalcBlocker($request, $ym, false, false, true);
        if ($blocked) return $blocked;
        try {
            $result = $calc->calculateHq($ym);
            $this->saveSnapshot($ym, 'hq', $account->name ?? $account->username);
            $this->logOp($request, '薪资核算', "{$ym} 总部人员工资核算，共 {$result['count']} 人");
            return response()->json(['ok' => true, 'count' => $result['count'], 'skipped' => $result['skipped'], 'missing' => $result['missing'] ?? [], 'warnings' => $result['warnings'] ?? [], 'removed' => $result['removed'] ?? []]);
        } catch (\Throwable $e) {
            return $this->calcError($e, '总部人员核算失败');
        }
    }
    /**
     * 核算/微调/导入异常落地（2026-12-25）：
     *  - 数据库异常：对外只给错误码，SQL 语句与绑定值不外泄，详情进日志
     *  - 业务异常（RuntimeException：归档锁定/并发重算/公式错误等）：原文展示，供财务定位
     *  - 其他系统异常：只给错误码，详情进日志
     */
    private function calcError(\Throwable $e, string $label, int $status = 500): JsonResponse
    {
        // 注意 QueryException 继承自 PDOException → RuntimeException，必须先判断
        if ($e instanceof \Illuminate\Database\QueryException) {
            report($e);
            $code = (string) $e->getCode() ?: 'SQL';
            return response()->json(['ok' => false, 'error' => "{$label}：数据库操作异常（错误码 {$code}），详情已记录日志"], $status);
        }
        if ($e instanceof \RuntimeException) {
            return response()->json(['ok' => false, 'error' => "{$label}：" . $e->getMessage()], 400);
        }
        report($e);
        return response()->json(['ok' => false, 'error' => "{$label}：系统异常，请联系管理员查看日志"], $status);
    }

    public function archive(Request $request, PayrollCalculator $calc): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '仅管理员可归档'], 403);
        $ym = $request->string('ym')->toString();
        $locked = (bool)$request->input('locked');
        // 分层归档：项目工资表/管理人员工资表/案场人员工资表 各自独立锁定/解锁
        // type=manager → 仅锁管理人员行；type=case → 仅锁案场人员行；默认 → 仅锁项目员工行
        $query = DB::table('payroll_results')->where('year_month', $ym);
        if ($request->input('type') === 'manager') {
            $query->where('is_manager_row', true)->where('is_hq_row', false);
        } elseif ($request->input('type') === 'case') {
            $query->where('is_case_row', true);
        } elseif ($request->input('type') === 'hq') {
            $query->where('is_hq_row', true);
        } else {
            $query->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
        }
        // 锁定归档前的 danger 异常防线：缺基数未核算者 / 绩效配置错误行 → 首次 409 名单，force 确认放行
        if ($locked === true) {
            $scope = match ($request->input('type')) {
                'manager' => 'manager', 'case' => 'case', 'hq' => 'hq', default => 'staff',
            };
            $blockers = $calc->archiveBlockers($ym, $scope);
            if ($blockers && !(bool)$request->input('force')) {
                return response()->json(['ok' => false, 'need_confirm' => true, 'blockers' => $blockers], 409);
            }
            if ($blockers) {
                \Illuminate\Support\Facades\Log::warning('payroll.archive.forced', [
                    'ym' => $ym, 'scope' => $scope, 'blockers' => count($blockers),
                ]);
            }
        }
        $query->update(['archived' => $locked, 'updated_at' => now()]);
        $typeLabels = ['manager' => '管理人员', 'case' => '案场人员', 'hq' => '总部人员'];
        $typeLabel = $typeLabels[$request->input('type')] ?? '员工';
        $this->logOp($request, $locked ? '薪资归档' : '取消归档', "{$ym} {$typeLabel}工资表" . ($locked ? '归档锁定' : '取消归档锁定'));
        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/payroll/delete-month
     * 按维度删除当月薪资核算数据（type=staff/manager/case/hq，默认 staff）。
     * 仅删除当前维度行及被删人员的当月微调日志，其他维度数据不受影响。
     * 仅总部管理员；维度内存在已归档行拒绝（需先解锁）；首次 409 返回范围统计，force=true 执行。
     */
    public function deleteMonth(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅总部管理员可删除薪资数据'], 403);
        }
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '核算月份格式应为 YYYY-MM'], 400);
        }
        $type = (string) $request->input('type', 'staff');
        $typeLabels = ['staff' => '员工', 'manager' => '管理人员', 'case' => '案场人员', 'hq' => '总部人员'];
        if (!isset($typeLabels[$type])) {
            return response()->json(['ok' => false, 'error' => '删除维度无效'], 400);
        }
        // 员工维度可按上方勾选的核算项目限定删除范围；不传 projects 时保持原口径（整月全部项目）
        $projects = [];
        if ($type === 'staff' && is_array($request->input('projects'))) {
            $projects = array_values(array_unique(array_filter(
                array_map(fn ($p) => trim((string) $p), $request->input('projects')),
                fn ($p) => $p !== '' && $p !== PayrollCalculator::HQ_PROJECT
            )));
        }
        $query = DB::table('payroll_results')->where('year_month', $ym);
        $this->applyRowTypeScope($query, $type);
        if ($projects) $query->whereIn('project_name', $projects);
        $rows = $query->get();
        if ($rows->isEmpty()) {
            $scopeHint = $projects ? '所选项目（' . implode('、', $projects) . '）' : '';
            return response()->json(['ok' => false, 'error' => "{$scopeHint}该月暂无{$typeLabels[$type]}薪资核算数据"], 404);
        }
        $archivedCount = $rows->where('archived', true)->count();
        if ($archivedCount > 0) {
            return response()->json(['ok' => false, 'error' => "该月{$typeLabels[$type]}存在已归档锁定行（{$archivedCount}行），请先解锁归档后再删除"], 400);
        }
        // 微调日志范围隔离：仅统计/删除被删行涉及人员的当月日志
        $staffIds = $rows->pluck('staff_legacy_id')->unique()->values()->all();
        $adjustLogCount = DB::table('payroll_adjust_logs')->where('ym', $ym)
            ->whereIn('staff_legacy_id', $staffIds)->count();
        $scope = [
            'scope_type' => $type,
            'scope_label' => $typeLabels[$type],
            'total_rows' => $rows->count(),
            'staff_rows' => $rows->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false)->count(),
            'manager_rows' => $rows->where('is_manager_row', true)->where('is_hq_row', false)->count(),
            'case_rows' => $rows->where('is_case_row', true)->count(),
            'hq_rows' => $rows->where('is_hq_row', true)->count(),
            'adjust_logs' => $adjustLogCount,
            'projects' => $rows->pluck('project_name')->unique()->values()->all(),
            'total_gross' => round($rows->sum(fn ($r) => (float) (($this->jsonValue($r->row_data)['gross'] ?? 0))), 2),
            'total_net' => round($rows->sum(fn ($r) => (float) (($this->jsonValue($r->row_data)['net'] ?? 0))), 2),
        ];
        if (!(bool) $request->input('force')) {
            return response()->json(['ok' => false, 'need_confirm' => true, 'scope' => $scope], 409);
        }
        DB::transaction(function () use ($ym, $type, $projects, $staffIds, $scope, $account) {
            $del = DB::table('payroll_results')->where('year_month', $ym);
            $this->applyRowTypeScope($del, $type);
            if ($projects) $del->whereIn('project_name', $projects);
            $del->delete();
            if ($staffIds) {
                DB::table('payroll_adjust_logs')->where('ym', $ym)
                    ->whereIn('staff_legacy_id', $staffIds)->delete();
            }
            DB::table('payroll_delete_logs')->insert([
                'ym' => $ym,
                'scope_info' => json_encode($scope, JSON_UNESCAPED_UNICODE),
                'operator' => (string) ($account->name ?? $account->username ?? 'admin'),
                'operator_role' => (string) ($account->role ?? ''),
                'created_at' => now(),
            ]);
        });
        \Illuminate\Support\Facades\Log::warning('payroll.delete_month', [
            'ym' => $ym, 'type' => $type, 'operator' => $account->username, 'scope' => $scope,
        ]);
        $projNote = $projects ? '，项目：' . implode('、', $projects) : '';
        $this->logOp($request, '薪资删除', "{$ym} 删除{$typeLabels[$type]}薪资数据 {$scope['total_rows']} 行{$projNote}（应发合计 {$scope['total_gross']}，实发合计 {$scope['total_net']}）");
        return response()->json(['ok' => true, 'deleted' => $scope]);
    }

    /**
     * 工资表行维度过滤（与 archive 分层口径一致）。
     */
    private function applyRowTypeScope(\Illuminate\Database\Query\Builder $query, string $type): void
    {
        if ($type === 'manager') {
            $query->where('is_manager_row', true)->where('is_hq_row', false);
        } elseif ($type === 'case') {
            $query->where('is_case_row', true);
        } elseif ($type === 'hq') {
            $query->where('is_hq_row', true);
        } else {
            $query->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
        }
    }

    /**
     * 重新核算前的归档保护（问题5）。
     * 目标核算范围内若存在已锁定（archived）行：首次请求返回 409 + 锁定名单，
     * 调用方须带 force=true 二次确认才放行。
     * 背景：withCalcLock 重算时删除旧行后按公式结果重新插入，仅恢复 archived 标记——
     * 不拦截则锁定行的 row_data（含手工微调）会被静默覆盖。
     *
     * @param string   $ym
     * @param bool     $isManager 范围=管理人员行
     * @param bool     $isCase    范围=案场人员行
     * @param bool     $isHq      范围=总部人员行
     * @param string[] $projects  staff 范围限定项目；其余三类忽略
     */
    private function archivedCalcBlocker(Request $request, string $ym, bool $isManager, bool $isCase, bool $isHq, array $projects = []): ?JsonResponse
    {
        if ((bool) $request->input('force')) {
            return null;
        }
        $query = DB::table('payroll_results')->where('year_month', $ym);
        if ($isManager) {
            $query->where('is_manager_row', true)->where('is_hq_row', false);
        } elseif ($isCase) {
            $query->where('is_case_row', true)->where('is_hq_row', false);
        } elseif ($isHq) {
            $query->where('is_hq_row', true);
        } else {
            $query->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
            if ($projects) $query->whereIn('project_name', $projects);
        }
        $records = $query->where('archived', true)->get();
        if ($records->isEmpty()) return null;
        $locked = $records->map(fn ($r) => [
            'staff_id' => (int) $r->staff_legacy_id,
            'name' => (string) (($this->jsonValue($r->row_data)['name'] ?? '')),
            'project' => (string) $r->project_name,
        ])->values();
        return response()->json([
            'ok' => false,
            'need_confirm' => true,
            'locked' => $locked,
            'error' => '所选范围内已有 ' . $locked->count() . ' 人的工资核定锁定；重新核算将用公式结果覆盖锁定数据，手工微调会丢失。确认要强制重算吗？',
        ], 409);
    }

    /**
     * 手动微调某一行 → 用当前"工资计算规则"的公式重算派生列（gross/soc/tax/net）。
     * 若用户在 $changes 里显式给了 actual_tax 就以其为准，不再套公式。
     */
    public function adjust(Request $request, PayrollCalculator $calc, CalcRules $rules): JsonResponse
    {
        $account = $this->requirePerm($request, 'payroll');
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        $staffId = (int)$request->input('staff_id');
        $changes = $request->input('fields');
        if (!is_array($changes)) $changes = [$request->input('field') => $request->input('value')];

        $editable = ['night', 'meal', 'title_sub', 'reward', 'backpay', 'welfare', 'punish', 'late_d', 'miss_d', 'other_d',
            'uniform_d', 'pen', 'med', 'une', 'house', 'big', 'coef', 'req_att', 'act_att', 'perf_att',
            'actual_tax', 'tax_diff', 'spec_rent', 'spec_loan', 'spec_child', 'spec_elder', 'spec_edu', 'spec_baby', 'remark'];
        foreach ($changes as $field => $value) {
            if (!in_array($field, $editable, true)) return response()->json(['ok' => false, 'error' => "字段不允许微调：{$field}"], 400);
            if ($field !== 'remark' && !is_numeric($value)) return response()->json(['ok' => false, 'error' => "字段数值无效：{$field}"], 400);
            if ($field !== 'remark' && abs((float) $value) > 9999999) {
                return response()->json(['ok' => false, 'error' => "字段金额超出允许范围（±9999999）：{$field}"], 400);
            }
        }
        if (array_key_exists('req_att', $changes)) {
            $reqVal = (float) $changes['req_att'];
            if ($reqVal <= 0 || floor($reqVal) !== $reqVal) {
                return response()->json(['ok' => false, 'error' => '应出勤必须为大于0的整数'], 400);
            }
        }
        $recordQuery = DB::table('payroll_results')->where('year_month', $ym)->where('staff_legacy_id', $staffId);
        if ($this->isProjectScope($account)) {
            // 项目账号：已核算且未归档时，可微调本项目的员工工资行（不含管理/案场/总部行）
            $recordQuery->where('project_name', (string) $account->project_name)
                ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
        }
        $record = $recordQuery->first();
        if (!$record) {
            if ($this->isProjectScope($account)) {
                return response()->json(['ok' => false, 'error' => '无权微调：仅可微调本项目的员工工资行'], 403);
            }
            return response()->json(['ok' => false, 'error' => '无该月核算数据'], 404);
        }
        if ($record->archived) return response()->json(['ok' => false, 'error' => '已归档，不能微调'], 400);
        $row = $this->jsonValue($record->row_data) ?: [];
        // 实际出勤不得大于应出勤（含本次同时微调应出勤的情况）：超额会按 act/req 比例放大基本工资
        $effReq = array_key_exists('req_att', $changes) ? (float) $changes['req_att'] : (float) ($row['req_att'] ?? 0);
        $effAct = array_key_exists('act_att', $changes) ? (float) $changes['act_att'] : (float) ($row['act_att'] ?? 0);
        if ($effAct < 0) return response()->json(['ok' => false, 'error' => '实际出勤不能为负数'], 400);
        if ($effReq > 0 && $effAct > $effReq) {
            return response()->json(['ok' => false, 'error' => "实际出勤 {$effAct} 天不能大于应出勤 {$effReq} 天"], 400);
        }
        // 微调前关键合计快照：与 row_after 同结构，供日志展示「调整前实发 → 调整后实发」
        $rowBeforeSnap = [
            'gross' => isset($row['gross']) ? round((float) $row['gross'], 2) : null,
            'net' => isset($row['net']) ? round((float) $row['net'], 2) : null,
            'actual_tax' => isset($row['actual_tax']) ? round((float) $row['actual_tax'], 2) : null,
            'soc_total' => isset($row['soc_total']) ? round((float) $row['soc_total'], 2) : null,
        ];
        $userGaveTax = array_key_exists('actual_tax', $changes);
        // 季度绩效法季末月：命中 perf_quarter 时，出勤/系数微调必须按季度公式重算季度额，
        // 不允许退回"单月 基数×出勤/应出勤×系数"公式回写（否则会把季度额覆盖成单月额）。
        $pqBefore = is_array($row['perf_quarter'] ?? null) && empty($row['perf_quarter']['error']) ? $row['perf_quarter'] : null;
        $oldPerfAtt = (float)($row['perf_att'] ?? 0);
        // 日志明细：记录每个字段旧值→新值（旧值取微调前的 row）
        $changeItems = [];
        foreach ($changes as $field => $value) {
            $newVal = $field === 'remark' ? (string) $value : round((float) $value, 2);
            $changeItems[] = ['field' => $field, 'old' => $row[$field] ?? null, 'new' => $newVal];
            $row[$field] = $newVal;
        }

        // 出勤/绩效相关字段被微调时，按满勤基准重算 base_pay / perf_pay，
        // 否则应发不会跟着出勤变化（如把出勤改成 0 应发仍不变）。
        $attTouched = array_key_exists('act_att', $changes)
            || array_key_exists('req_att', $changes)
            || array_key_exists('perf_att', $changes)
            || array_key_exists('coef', $changes);
        if ($attTouched) {
            $req  = (float)($row['req_att'] ?? 0);
            $act  = (float)($row['act_att'] ?? 0);
            $perf = (float)($row['perf_att'] ?? $act);
            $coef = (float)($row['coef'] ?? 0);
            // 与核算同一分母口径：应出勤<=0 时，实际出勤>0 用当月日历天数兜底，否则用 1
            $denom = $req > 0 ? $req : ($act > 0 ? (float) date('t', strtotime($ym . '-01')) : 1.0);
            $baseRef = (float)($row['base_pay_ref'] ?? ($row['base_pay'] ?? 0));
            $row['base_pay'] = $act > 0 ? round($baseRef * $act / $denom, 2) : 0.0;
            $row['base_pay_ref'] = round($baseRef, 2);
            if ($pqBefore !== null) {
                // 季末月季度绩效：base/att/req 取季内已落库累计，按季度公式重算；
                // perf_att 被带走时把差额并入季度出勤（分母仍为季内 Σperf_req）。
                if (array_key_exists('perf_att', $changes)) {
                    $pqBefore['att'] = round(max(0.0, (float)($pqBefore['att'] ?? 0) + ($perf - $oldPerfAtt)), 2);
                }
                $qReq = (float)($pqBefore['req'] ?? 0);
                $qBaseAmt = (float)($pqBefore['base'] ?? 0);
                $qRatio = $qReq > 0 ? (float)$pqBefore['att'] / $qReq : 0.0;
                $pqBefore['ratio'] = round($qRatio, 4);
                $pqBefore['coef'] = $coef;
                $pqBefore['amount'] = round($qBaseAmt * $qRatio * $coef, 2);
                $row['perf_quarter'] = $pqBefore;
                $row['perf_pay'] = $pqBefore['amount'];
                $row['perf_pay_ref'] = $pqBefore['amount'];
            } else {
                $perfRef = (float)($row['perf_pay_ref'] ?? 0);
                // 历史行在系数为 0 时基准可能被写成 0，用固定月薪-基本工资兜底恢复
                if ($perfRef <= 0) $perfRef = max(0.0, (float)($row['fixed'] ?? 0) - (float)($row['base'] ?? 0));
                $row['perf_pay'] = $perf > 0 && $act > 0 ? round($perfRef * $perf / $denom * $coef, 2) : 0.0;
                // 锚定基准，避免多次微调互相复合
                $row['perf_pay_ref'] = round($perfRef, 2);
            }
        }

        try {
            $row = $calc->recomputeDerived($row, $staffId, $ym);
        } catch (\Throwable $e) {
            return $this->calcError($e, '微调重算失败', 400);
        }
        // 实发下限保护台账：微调后若实发被置 0，把原始负值回传给前端提示
        $netFlooredRaw = null;
        foreach ($calc->netFloorLog() as $v) { $netFlooredRaw = $v; break; }
        // 用户显式改过 actual_tax → 覆盖回去并按公式重算 net（叠加个税补差，口径与核算/微调重算一致）
        if ($userGaveTax) {
            $row['actual_tax'] = round((float)$changes['actual_tax'], 2);
            $row['withhold'] = $row['actual_tax'];
            $vars = [
                'gross' => (float)($row['gross'] ?? 0), 'soc_total' => (float)($row['soc_total'] ?? 0),
                'actual_tax' => $row['actual_tax'], 'welfare' => (float)($row['welfare'] ?? 0),
            ];
            $defaultNet = 'gross - soc_total - actual_tax - welfare';
            $net = round($rules->evaluate($rules->str('formula.net', ''), $vars, $defaultNet), 2);
            if ($rules->getLastError()) {
                return response()->json(['ok' => false, 'error' => '实发公式计算失败：' . ($rules->getLastError()['error'] ?? '未知错误')], 400);
            }
            $net = round($net + (float)($row['tax_diff'] ?? 0), 2);
            // 实发下限保护：负数按 0（与核算口径一致），原值用于回传提示
            if ($net < 0) {
                $netFlooredRaw = round($net, 2);
                $net = 0.0;
            }
            $row['net'] = $net;
        }

        $operator = (string) ($account->name ?? $account->username ?? 'admin');
        try {
            // 工资行更新与审计日志必须同生共死：日志失败时回滚工资修改，避免"改了钱但无痕"
            DB::transaction(function () use ($record, $row, $rowBeforeSnap, $staffId, $changeItems, $request, $account, $operator) {
                $affected = DB::table('payroll_results')->where('id', $record->id)->update([
                    'row_data' => json_encode($row, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
                ]);
                // 0 行 = 该行已被并发重算删除重建，绝不能"假成功"：抛错回滚审计日志并提示刷新
                if ($affected === 0) {
                    throw new RuntimeException('该工资行已被重新核算，请刷新后重试（本次微调未保存）');
                }

                // 微调审计日志（问题4）：只存字段级旧→新与关键合计快照，不存整行，避免表膨胀
                DB::table('payroll_adjust_logs')->insert([
                    'staff_legacy_id' => $staffId,
                    'staff_name' => (string) ($row['name'] ?? ''),
                    'project_name' => (string) ($record->project_name ?? ($row['project'] ?? '')),
                    'ym' => $request->string('ym')->toString(),
                    'changes' => json_encode($changeItems, JSON_UNESCAPED_UNICODE),
                    'row_before' => json_encode($rowBeforeSnap, JSON_UNESCAPED_UNICODE),
                    'row_after' => json_encode([
                        'gross' => isset($row['gross']) ? round((float) $row['gross'], 2) : null,
                        'net' => isset($row['net']) ? round((float) $row['net'], 2) : null,
                        'actual_tax' => isset($row['actual_tax']) ? round((float) $row['actual_tax'], 2) : null,
                        'soc_total' => isset($row['soc_total']) ? round((float) $row['soc_total'], 2) : null,
                    ], JSON_UNESCAPED_UNICODE),
                    'reason' => mb_substr(trim((string) $request->input('reason', '')), 0, 255),
                    'operator' => $operator,
                    'operator_role' => (string) ($account->role ?? ''),
                    'created_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['ok' => false, 'error' => '微调保存失败，工资与日志已回滚：' . $e->getMessage()], 500);
        }

        $changeText = implode('、', array_map(function ($it) {
            $label = self::FIELD_LABELS[$it['field']] ?? $it['field'];
            return $label . ' ' . ($it['old'] === null ? '空' : $it['old']) . ' → ' . $it['new'];
        }, $changeItems));
        $this->logOp($request, '微调', "{$ym} {$row['name']}（{$record->project_name}）：{$changeText}"
            . (trim((string) $request->input('reason', '')) !== '' ? '；原因：' . trim((string) $request->input('reason', '')) : ''));

        return response()->json(['ok' => true, 'row' => $row, 'net_floored_raw' => $netFlooredRaw]);
    }

    /**
     * 系统工资字段的中文名称（用于导入预览的下拉选项）
     */
    private const FIELD_LABELS = [
        'project' => '项目', 'department' => '部门', 'position' => '岗位', 'name' => '姓名',
        'status' => '人员状态', 'fixed' => '固定月薪', 'base' => '基本工资',
        'req_att' => '应出勤', 'act_att' => '实际出勤', 'coef' => '绩效系数',
        'base_pay' => '应发基本工资', 'perf_pay' => '应发绩效工资', 'sick_pay' => '病假工资',
        'night' => '夜班/话费补贴', 'meal' => '餐补', 'title_sub' => '其他补贴',
        'reward' => '月度奖励', 'backpay' => '补发工资', 'welfare' => '已发福利', 'punish' => '月度扣罚',
        'late_d' => '迟到早退扣款', 'miss_d' => '缺卡扣款', 'other_d' => '其他扣款',
        'uniform_d' => '工装扣款', 'gross' => '应发工资合计',
        'pen' => '养老保险', 'med' => '医疗保险', 'une' => '失业保险',
        'house' => '住房公积金', 'big' => '大病', 'soc_total' => '五险一金合计',
        'spec_total' => '专项附加扣除', 'actual_tax' => '本月个税', 'net' => '实发工资', 'remark' => '备注',
    ];

    /**
     * POST /api/payroll/import-preview
     * 预览导入列匹配结果（不写入数据库），返回每个 sheet 的列映射供用户确认/调整
     */
    public function importPreview(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅管理员可导入历史工资'], 403);
        }
        if (!$request->hasFile('file')) {
            return response()->json(['ok' => false, 'error' => '未收到文件'], 400);
        }
        $paramYm = trim((string) $request->input('ym', ''));

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getPathname());
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => '文件无法解析：' . $e->getMessage()], 400);
        }

        $fullMap = [
            '项目' => 'project', '部门' => 'department', '岗位' => 'position', '姓名' => 'name',
            '人员状态' => 'status', '固定月薪' => 'fixed', '基本工资' => 'base',
            '应出勤' => 'req_att', '实际出勤' => 'act_att', '绩效系数' => 'coef',
            '应发基本工资' => 'base_pay', '应发绩效工资' => 'perf_pay', '病假工资' => 'sick_pay',
            '夜班/话费补贴' => 'night', '餐补' => 'meal', '其他补贴' => 'title_sub',
            '月度奖励' => 'reward', '补发工资' => 'backpay', '已发福利' => 'welfare', '月度扣罚' => 'punish',
            '迟到早退扣款' => 'late_d', '缺卡扣款' => 'miss_d', '其他扣款' => 'other_d',
            '工装扣款' => 'uniform_d', '应发工资合计' => 'gross',
            '养老保险' => 'pen', '医疗保险' => 'med', '失业保险' => 'une',
            '住房公积金' => 'house', '大病' => 'big', '五险一金合计' => 'soc_total',
            '专项附加扣除' => 'spec_total', '本月个税' => 'actual_tax', '实发工资' => 'net', '备注' => 'remark',
        ];
        $aliasMap = [
            '公司' => 'project', '单位' => 'project', '所属公司' => 'project', '所属单位' => 'project',
            '本月工资合计' => 'gross', '应发合计' => 'gross', '工资合计' => 'gross', '应发工资' => 'gross',
            '出勤' => 'act_att', '实际出勤天数' => 'act_att', '出勤天数' => 'act_att',
            '应出勤天数' => 'req_att',
            '个税' => 'actual_tax', '个人所得税' => 'actual_tax', '代扣个税' => 'actual_tax',
            '实发' => 'net', '实发合计' => 'net',
            '五险' => 'soc_total', '社保公积金合计' => 'soc_total',
            '专项扣除' => 'spec_total',
        ];

        $sheets = [];
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheetName = trim($sheet->getTitle());
            $ym = $this->parseSheetMonth($sheetName, $paramYm);
            $highestCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());

            // 找表头行
            $headerRow = null;
            for ($row = 1; $row <= min(10, $sheet->getHighestRow()); $row++) {
                $vals = [];
                for ($c = 1; $c <= min(40, $highestCol); $c++) {
                    $vals[] = trim(trim((string) $this->cellValue($sheet, $c, $row)), " *＊");
                }
                if (in_array('姓名', $vals, true) && preg_grep('/应发/', $vals)) {
                    $headerRow = $row;
                    break;
                }
            }

            $columns = [];
            $dataRowCount = 0;
            if ($headerRow) {
                for ($c = 1; $c <= $highestCol; $c++) {
                    $h = trim(trim((string) $this->cellValue($sheet, $c, $headerRow)), " *＊");
                    if ($h === '' || $h === '序号') continue;
                    $matched = $fullMap[$h] ?? ($aliasMap[$h] ?? null);
                    if ($matched === null) {
                        // 模糊匹配
                        if (str_contains($h, '项目')) $matched = 'project';
                        elseif (str_contains($h, '应发') && str_contains($h, '合计')) $matched = 'gross';
                        elseif (str_contains($h, '五险一金') && str_contains($h, '合计')) $matched = 'soc_total';
                        elseif (str_contains($h, '专项附加')) $matched = 'spec_total';
                        elseif (str_contains($h, '个税')) $matched = 'actual_tax';
                        elseif (str_contains($h, '实发')) $matched = 'net';
                    }
                    $columns[] = [
                        'col' => $c,
                        'excel_name' => $h,
                        'matched_field' => $matched,
                    ];
                }
                $dataRowCount = max(0, $sheet->getHighestDataRow() - $headerRow);
            }

            $sheets[] = [
                'sheet_name' => $sheetName,
                'ym' => $ym,
                'header_row' => $headerRow,
                'data_rows' => $dataRowCount,
                'columns' => $columns,
            ];
        }

        return response()->json([
            'ok' => true,
            'sheets' => $sheets,
            'field_labels' => self::FIELD_LABELS,
            'required_fields' => ['name', 'gross', 'actual_tax'],
        ]);
    }

    /**
     * POST /api/payroll/import-history
     * 导入历史工资表（线下核算的月份），写入 payroll_results 归档行，使后续月份累计个税自洽。
     * 参数：file（Excel）、ym（可选）、col_mapping（可选，用户确认的列映射 JSON: {"sheet名": {"Excel列名": "field_key"}}）
     * 表头需包含：姓名、项目、应发工资合计、本月个税
     */
    public function importHistory(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅管理员可导入历史工资'], 403);
        }
        if (!$request->hasFile('file')) {
            return response()->json(['ok' => false, 'error' => '未收到文件'], 400);
        }
        $paramYm = trim((string) $request->input('ym', ''));
        // 用户确认的列映射：{"sheet名": {"Excel列名": "field_key"}}，为空则自动匹配
        $userColMapping = [];
        $rawMapping = $request->input('col_mapping');
        if (is_string($rawMapping) && $rawMapping !== '') {
            $decoded = json_decode($rawMapping, true);
            if (is_array($decoded)) $userColMapping = $decoded;
        } elseif (is_array($rawMapping)) {
            $userColMapping = $rawMapping;
        }

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getPathname());
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => '文件无法解析：' . $e->getMessage()], 400);
        }

        $stats = ['sheets' => 0, 'inserted' => 0, 'updated' => 0, 'skipped_before_hire' => 0, 'net_floored' => 0, 'errors' => [], 'error_rows' => []];
        $staffCache = []; // "name|project" => staff object 或 false

        // 整个导入一个事务：行级校验错误照常跳过并出错误报告；
        // 任何系统异常（数据库/解析）都整体回滚，不留"一半人改了、一半人没改"
        DB::beginTransaction();
        try {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheetName = trim($sheet->getTitle());
            $ym = $this->parseSheetMonth($sheetName, $paramYm);
            if ($ym === null) {
                $stats['errors'][] = "Sheet「{$sheetName}」无法识别月份（命名需为 YYYY-MM 或 M月）";
                $stats['error_rows'][] = ['ym' => '', 'row' => '', 'name' => '', 'project' => $sheetName, 'reason' => 'Sheet 名无法识别月份（需为 YYYY-MM 或 M月）'];
                continue;
            }
            $stats['sheets']++;

            // 定位表头行（含「姓名」且含「应发」的行）
            $highestCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestColumn());
            $headerRow = null;
            for ($row = 1; $row <= min(10, $sheet->getHighestRow()); $row++) {
                $vals = [];
                for ($c = 1; $c <= min(40, $highestCol); $c++) {
                    $vals[] = trim(trim((string) $this->cellValue($sheet, $c, $row)), " *＊");
                }
                if (in_array('姓名', $vals, true) && preg_grep('/应发/', $vals)) {
                    $headerRow = $row;
                    break;
                }
            }
            if (!$headerRow) {
                $stats['errors'][] = "{$ym} Sheet「{$sheetName}」未找到表头（需含「姓名」「应发工资合计」列）";
                $stats['error_rows'][] = ['ym' => $ym, 'row' => '', 'name' => '', 'project' => $sheetName, 'reason' => '未找到表头（需含「姓名」「应发工资合计」列）'];
                continue;
            }

            // 列映射：先按标准 35 列工资表精确匹配（列名同系统导出），
            // 再用模糊规则回退（兼容 7 列精简模板或列名微调）；表头的 */空白标记忽略
            $fullMap = [
                '项目' => 'project', '部门' => 'department', '岗位' => 'position', '姓名' => 'name',
                '人员状态' => 'status', '固定月薪' => 'fixed', '基本工资' => 'base',
                '应出勤' => 'req_att', '实际出勤' => 'act_att', '绩效系数' => 'coef',
                '应发基本工资' => 'base_pay', '应发绩效工资' => 'perf_pay', '病假工资' => 'sick_pay',
                '夜班/话费补贴' => 'night', '餐补' => 'meal', '其他补贴' => 'title_sub',
                '月度奖励' => 'reward', '补发工资' => 'backpay', '已发福利' => 'welfare', '月度扣罚' => 'punish',
                '迟到早退扣款' => 'late_d', '缺卡扣款' => 'miss_d', '其他扣款' => 'other_d',
                '工装扣款' => 'uniform_d', '应发工资合计' => 'gross',
                '养老保险' => 'pen', '医疗保险' => 'med', '失业保险' => 'une',
                '住房公积金' => 'house', '大病' => 'big', '五险一金合计' => 'soc_total',
                '专项附加扣除' => 'spec_total', '本月个税' => 'actual_tax', '实发工资' => 'net', '备注' => 'remark',
            ];
            // 常见别名映射（线下Excel常见写法）
            $aliasMap = [
                '公司' => 'project', '单位' => 'project', '所属公司' => 'project', '所属单位' => 'project',
                '本月工资合计' => 'gross', '应发合计' => 'gross', '工资合计' => 'gross', '应发工资' => 'gross',
                '出勤' => 'act_att', '实际出勤天数' => 'act_att', '出勤天数' => 'act_att',
                '应出勤天数' => 'req_att',
                '个税' => 'actual_tax', '个人所得税' => 'actual_tax', '代扣个税' => 'actual_tax',
                '实发' => 'net', '实发合计' => 'net',
                '五险' => 'soc_total', '社保公积金合计' => 'soc_total',
                '专项扣除' => 'spec_total',
            ];
            $cols = [];
            $headByCol = [];
            $sheetUserMap = $userColMapping[$sheetName] ?? ($userColMapping[$ym] ?? []);
            for ($c = 1; $c <= $highestCol; $c++) {
                $h = trim(trim((string) $this->cellValue($sheet, $c, $headerRow)), " *＊");
                $headByCol[$c] = $h;
                if ($h === '' || $h === '序号') continue;
                // 用户确认的映射优先级最高
                if (isset($sheetUserMap[$h]) && $sheetUserMap[$h] !== '') {
                    $cols[$sheetUserMap[$h]] = $c;
                } elseif (isset($fullMap[$h])) $cols[$fullMap[$h]] = $c;
                elseif (isset($aliasMap[$h])) $cols[$aliasMap[$h]] = $c;
            }
            // 模糊回退：精确映射没命中时按关键词找列（精简模板/列名微调）
            $findCol = function (callable $pred) use ($headByCol) {
                foreach ($headByCol as $c => $h) {
                    if ($h !== '' && $pred($h)) return $c;
                }
                return null;
            };
            if (!isset($cols['project'])) {
                $cp = $findCol(fn($h) => $h !== '项目' && str_contains($h, '项目'));
                if ($cp) $cols['project'] = $cp;
            }
            if (!isset($cols['gross'])) {
                $cg = $findCol(fn($h) => str_contains($h, '应发') && str_contains($h, '合计'));
                if ($cg) $cols['gross'] = $cg;
            }
            if (!isset($cols['soc_total'])) {
                $cs = $findCol(fn($h) => str_contains($h, '五险一金') && str_contains($h, '合计'));
                if ($cs) $cols['soc_total'] = $cs;
            }
            if (!isset($cols['spec_total'])) {
                $c2 = $findCol(fn($h) => str_contains($h, '专项附加'));
                if ($c2) $cols['spec_total'] = $c2;
            }
            if (!isset($cols['actual_tax'])) {
                $c3 = $findCol(fn($h) => str_contains($h, '个税'));
                if ($c3) $cols['actual_tax'] = $c3;
            }
            if (!isset($cols['net'])) {
                $c4 = $findCol(fn($h) => str_contains($h, '实发'));
                if ($c4) $cols['net'] = $c4;
            }
            foreach (['name', 'gross', 'actual_tax'] as $req) {
                if (!isset($cols[$req])) {
                    $missingCn = match ($req) {
                        'name' => '姓名', 'gross' => '应发工资合计', 'actual_tax' => '本月个税',
                    };
                    $stats['errors'][] = "{$ym} 缺少必需列：{$missingCn}";
                    $stats['error_rows'][] = ['ym' => $ym, 'row' => '', 'name' => '', 'project' => $sheetName, 'reason' => "缺少必需列：{$missingCn}"];
                    continue 2;
                }
            }

            // 数值列读取：列不存在或单元格为空时返回 null（由调用方决定默认值）
            $num = function (string $key, int $row) use ($sheet, $cols) {
                if (!isset($cols[$key])) return null;
                $v = $this->cellValue($sheet, $cols[$key], $row);
                if (is_object($v)) $v = method_exists($v, 'getPlainText') ? $v->getPlainText() : (string) $v;
                $v = trim((string) $v);
                return $v === '' ? null : round((float) $v, 2);
            };
            $txt = function (string $key, int $row) use ($sheet, $cols) {
                if (!isset($cols[$key])) return '';
                $v = $this->cellValue($sheet, $cols[$key], $row);
                if (is_object($v)) $v = method_exists($v, 'getPlainText') ? $v->getPlainText() : (string) $v;
                return trim((string) $v);
            };

            // 用 getHighestDataRow 而非 getHighestRow：模板预置了金额格式到1000行，
            // 但空 Sheet 不应按样式行空转；只扫描有实际值的行
            for ($row = $headerRow + 1; $row <= $sheet->getHighestDataRow(); $row++) {
                $name = trim((string) $this->cellValue($sheet, $cols['name'], $row));
                if ($name === '' || str_contains($name, '合计') || str_contains($name, '总计')) continue;
                $project = isset($cols['project']) ? trim((string) $this->cellValue($sheet, $cols['project'], $row)) : '';
                if ($project === '') {
                    $stats['errors'][] = "{$ym} 第{$row}行「{$name}」缺少项目";
                    $stats['error_rows'][] = ['ym' => $ym, 'row' => $row, 'name' => $name, 'project' => '', 'reason' => '缺少项目列'];
                    continue;
                }
                $cacheKey = $name . '|' . $project;
                if (!isset($staffCache[$cacheKey])) {
                    // 历史工资是事实数据：离职、已删档人员均可匹配（当月确实领薪）
                    // 两级匹配：先按 姓名+项目 精确匹配；失败时按姓名兜底（唯一即匹配，
                    // 应对线下表项目简称/错写/人员调档导致的项目不一致）
                    $resolve = function (string $proj) use ($name, $ym): array {
                        $matches = $proj === ''
                            ? DB::table('payroll_staff')->where('name', $name)->get()
                            : DB::table('payroll_staff')->where('name', $name)->where('project_name', $proj)->get();
                        if ($matches->count() === 1) return [$matches->first(), null];
                        if ($matches->count() > 1) {
                            // 重名消歧：同名多条档案（如正式+离职删档）时优先未删档人员
                            $active = $matches->where('deleted', false);
                            if ($active->count() === 1) return [$active->first(), null];
                            return [null, "{$ym} 「{$name}@{$proj}」存在重名人员，无法匹配"];
                        }
                        return [null, null];
                    };
                    [$staff, $err] = $resolve($project);
                    if ($staff === null && $err === null) {
                        [$staff, $err] = $resolve('');
                        if ($staff !== null) $staff->matched_by_name_only = true;
                    }
                    if ($err !== null) {
                        $stats['errors'][] = $err;
                        $stats['error_rows'][] = ['ym' => $ym, 'row' => $row, 'name' => $name, 'project' => $project, 'reason' => '存在重名人员，无法匹配，需人工核对'];
                        $staffCache[$cacheKey] = false;
                        continue;
                    }
                    if ($staff === null) {
                        $stats['errors'][] = "{$ym} 「{$name}@{$project}」不在系统人员档案中";
                        $stats['error_rows'][] = ['ym' => $ym, 'row' => $row, 'name' => $name, 'project' => $project, 'reason' => '不在系统人员档案中（姓名+项目与姓名兜底均未匹配，需先补建档案）'];
                        $staffCache[$cacheKey] = false;
                        continue;
                    }
                    $staffCache[$cacheKey] = $staff;
                }
                $staff = $staffCache[$cacheKey];
                if ($staff === false) continue;

                // 入职日前的月份跳过（年中入职员工不累计入职前）
                if (!empty($staff->hire_date)) {
                    $hireYm = substr((string) $staff->hire_date, 0, 7);
                    if ($ym < $hireYm) {
                        $stats['skipped_before_hire']++;
                        continue;
                    }
                }

                // 数值列：Excel 有值用 Excel，无列/空值按 0
                $numKeys = ['fixed', 'base', 'req_att', 'act_att', 'coef', 'base_pay', 'perf_pay', 'sick_pay',
                    'night', 'meal', 'title_sub', 'reward', 'backpay', 'welfare', 'punish', 'late_d', 'miss_d', 'other_d',
                    'uniform_d', 'gross', 'pen', 'med', 'une', 'house', 'big', 'soc_total', 'spec_total', 'actual_tax'];
                $vals = [];
                // 导入的历史金额统一规整到分（问题1 方案A：全口径到分；规范 Excel 只有两位小数，round 幂等）
                foreach ($numKeys as $k) $vals[$k] = round((float)($num($k, $row) ?? 0.0), 2);
                // 固定月薪/基本工资：Excel 留空时回退人员档案当前值
                if (($fixedExcel = $num('fixed', $row)) === null) $vals['fixed'] = round((float) ($staff->fixed_monthly ?? 0), 2);
                if (($baseExcel = $num('base', $row)) === null) $vals['base'] = round((float) ($staff->base_salary ?? 0), 2);

                $gross = $vals['gross'];
                $soc = $vals['soc_total'];
                $tax = $vals['actual_tax'];
                $welfare = $vals['welfare'];
                // 实发：Excel 有值用 Excel；否则按系统公式 应发-五险一金-个税-已发福利
                $netExcel = $num('net', $row);
                $net = $netExcel !== null ? round($netExcel, 2) : round($gross - $soc - $tax - $welfare, 2);
                // 实发下限保护：负数一律按 0 入库（与核算口径一致），并统计被修正行数
                if ($net < 0) {
                    $stats['net_floored']++;
                    $net = 0.0;
                }

                // 文本列：Excel 有值用 Excel，空值回退人员档案
                $department = $txt('department', $row);
                if ($department === '') $department = $this->deptFromPath($staff->dept_path ?? '', (string) $staff->project_name);
                $position = $txt('position', $row) ?: ((string) ($staff->position ?? ''));
                $status = $txt('status', $row) ?: ((string) ($staff->status ?? '') ?: '正式');
                $remark = $txt('remark', $row);

                $rowData = [
                    'staff_id' => $staff->legacy_id,
                    'name' => $staff->name,
                    'project' => $staff->project_name,
                    'department' => $department,
                    'position' => $position,
                    'status' => $status,
                    'fixed' => $vals['fixed'],
                    'base' => $vals['base'],
                    'req_att' => $vals['req_att'],
                    'act_att' => $vals['act_att'],
                    'coef' => $vals['coef'],
                    'base_pay' => $vals['base_pay'],
                    'perf_pay' => $vals['perf_pay'],
                    'sick_pay' => $vals['sick_pay'],
                    'night' => $vals['night'],
                    'meal' => $vals['meal'],
                    'title_sub' => $vals['title_sub'],
                    'reward' => $vals['reward'],
                    'backpay' => $vals['backpay'],
                    'welfare' => $welfare,
                    'punish' => $vals['punish'],
                    'late_d' => $vals['late_d'],
                    'miss_d' => $vals['miss_d'],
                    'other_d' => $vals['other_d'],
                    'uniform_d' => $vals['uniform_d'],
                    'gross' => $gross,
                    'pen' => $vals['pen'],
                    'med' => $vals['med'],
                    'une' => $vals['une'],
                    'house' => $vals['house'],
                    'big' => $vals['big'],
                    'soc_total' => $soc,
                    'spec_total' => $vals['spec_total'],
                    'actual_tax' => $tax,
                    'withhold' => $tax,
                    'net' => $net,
                    'remark' => $remark,
                    'imported_history' => true,
                ];

                $existing = DB::table('payroll_results')
                    ->where('year_month', $ym)->where('staff_legacy_id', $staff->legacy_id)->first();
                if ($existing) {
                    $before = $this->jsonValue($existing->row_data) ?: [];
                    // 已归档锁定的"正式核算工资"默认拒绝覆盖：历史导入不能把已核定的发薪数据静默替换掉。
                    // 但上一次历史导入自己产生的行（imported_history=true）允许重导修正，
                    // 否则补录历史数据一旦导错就再也无法重导。
                    $isHistoryRow = !empty($before['imported_history']);
                    if ((bool) $existing->archived && !$isHistoryRow && !$request->boolean('overwrite_archived')) {
                        $stats['errors'][] = "{$ym} {$staff->name}（{$staff->project_name}）已归档锁定，历史导入未覆盖";
                        $stats['error_rows'][] = ['ym' => $ym, 'row' => $row, 'name' => $staff->name,
                            'project' => $staff->project_name,
                            'reason' => '该月该行已归档锁定，历史导入不覆盖（如需覆盖请先解锁归档，或显式勾选覆盖已归档）'];
                        continue;
                    }
                    DB::table('payroll_results')->where('id', $existing->id)->update([
                        'row_data' => json_encode($rowData, JSON_UNESCAPED_UNICODE),
                        // 保持原归档状态，不再硬置 1（未归档的现行工资被导入覆盖后不应变成"已锁定"）
                        'archived' => (bool) $existing->archived,
                        'updated_at' => now(),
                    ]);
                    // 审计留痕：谁、何时、把哪行从多少改成多少（覆盖已归档行更必须有据可查）
                    DB::table('payroll_adjust_logs')->insert([
                        'staff_legacy_id' => $staff->legacy_id,
                        'staff_name' => (string) $staff->name,
                        'project_name' => (string) $staff->project_name,
                        'ym' => $ym,
                        'changes' => json_encode([
                            ['field' => 'gross', 'old' => $before['gross'] ?? null, 'new' => $rowData['gross']],
                            ['field' => 'net', 'old' => $before['net'] ?? null, 'new' => $rowData['net']],
                        ], JSON_UNESCAPED_UNICODE),
                        'row_before' => json_encode([
                            'gross' => $before['gross'] ?? null, 'net' => $before['net'] ?? null,
                            'actual_tax' => $before['actual_tax'] ?? null, 'soc_total' => $before['soc_total'] ?? null,
                        ], JSON_UNESCAPED_UNICODE),
                        'row_after' => json_encode([
                            'gross' => $rowData['gross'], 'net' => $rowData['net'],
                            'actual_tax' => $rowData['actual_tax'], 'soc_total' => $rowData['soc_total'],
                        ], JSON_UNESCAPED_UNICODE),
                        'reason' => '历史工资导入覆盖' . ((bool) $existing->archived ? '（覆盖已归档行）' : ''),
                        'operator' => (string) ($account->name ?? $account->username ?? 'admin'),
                        'operator_role' => (string) ($account->role ?? ''),
                        'created_at' => now(),
                    ]);
                    $stats['updated']++;
                } else {
                    DB::table('payroll_results')->insert([
                        'year_month' => $ym,
                        'staff_legacy_id' => $staff->legacy_id,
                        'project_name' => $staff->project_name,
                        'row_data' => json_encode($rowData, JSON_UNESCAPED_UNICODE),
                        'archived' => true,
                        'is_manager_row' => (int) ($staff->person_type === 'manager'),
                        'is_case_row' => (int) ($staff->person_type === 'case'),
                        'is_hq_row' => (int) ($staff->person_type === 'hq'),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $stats['inserted']++;
                }
            }
        }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->calcError($e, '导入失败，已全部回滚，未修改任何数据', 500);
        }

        // 有错误时生成错误报告 xlsx，供前端下载核对源表
        $errorFile = $stats['error_rows'] ? $this->writeImportErrorReport($stats) : null;
        $this->logOp($request, '薪资导入', "导入历史工资：Sheet {$stats['sheets']} 个，新增 {$stats['inserted']} 行，更新 {$stats['updated']} 行"
            . (count($stats['errors']) ? '，错误 ' . count($stats['errors']) . ' 项' : ''));

        return response()->json([
            'ok' => true,
            'sheets' => $stats['sheets'],
            'inserted' => $stats['inserted'],
            'updated' => $stats['updated'],
            'skipped_before_hire' => $stats['skipped_before_hire'],
            'net_floored' => $stats['net_floored'],
            'errors' => $stats['errors'],
            'error_file' => $errorFile,
        ]);
    }

    /**
     * 生成导入错误报告 xlsx（月份/行号/姓名/项目/原因），文件名即下载令牌，24 小时有效。
     */
    private function writeImportErrorReport(array $stats): string
    {
        $book = new Spreadsheet();
        $s = $book->getActiveSheet();
        $s->setTitle('导入错误');
        $s->setCellValue('A1', '历史工资导入错误报告');
        $s->setCellValue('A2', '生成时间：' . now()->format('Y-m-d H:i')
            . '　成功入库 ' . ($stats['inserted'] + $stats['updated']) . ' 行'
            . '　跳过入职前 ' . $stats['skipped_before_hire'] . ' 行'
            . '　错误 ' . count($stats['error_rows']) . ' 行');
        $s->fromArray(['序号', '月份', '表内行号', '姓名', '项目', '错误原因'], null, 'A4');
        $r = 5;
        foreach ($stats['error_rows'] as $i => $e) {
            $s->fromArray([$i + 1, $e['ym'], $e['row'], $e['name'], $e['project'], $e['reason']], null, "A{$r}");
            $r++;
        }
        $s->setCellValue('A' . ($r + 1), '说明：在源表中修正对应行后重新上传整个文件即可（同月同人已入库的自动更新，不会重复导入）。');
        foreach (range('A', 'F') as $col) $s->getColumnDimension($col)->setAutoSize(true);

        $dir = storage_path('app/import-errors');
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $token = bin2hex(random_bytes(16));
        $path = $dir . '/' . $token . '.xlsx';
        (new Xlsx($book))->save($path);
        Cache::put('payroll_import_error_report:' . $token, $path, now()->addDay());
        return $token;
    }

    /**
     * GET /api/payroll/import-history/error-report/{token}
     * 下载历史工资导入错误报告（token 来自导入响应的 error_file，24 小时有效）。
     */
    public function errorReport(Request $request, string $token)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $path = Cache::get('payroll_import_error_report:' . $token);
        if (!$path || !is_file($path)) {
            return response()->json(['ok' => false, 'error' => '错误报告不存在或已过期（有效期 24 小时），请重新导入生成'], 404);
        }
        return response()->download($path, '历史工资导入错误报告_' . now()->format('Ymd_Hi') . '.xlsx');
    }

    /**
     * 保存核算快照（核算成功后调用）
     * person_type: staff / mgr / case / hq
     */
    private function saveSnapshot(string $ym, string $personType, string $operator): void
    {
        try {
            $query = DB::table('payroll_results')->where('year_month', $ym);
            if ($personType === 'mgr') $query->where('is_manager_row', true);
            elseif ($personType === 'case') $query->where('is_case_row', true);
            elseif ($personType === 'hq') $query->where('is_hq_row', true);
            else $query->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);

            $rows = $query->get(['staff_legacy_id', 'project_name', 'row_data', 'archived', 'is_manager_row', 'is_case_row', 'is_hq_row', 'rules_hash']);
            $snapshotData = $rows->map(fn($r) => [
                'staff_legacy_id' => $r->staff_legacy_id,
                'project_name' => $r->project_name,
                'row_data' => is_string($r->row_data) ? $r->row_data : json_encode($r->row_data),
                'archived' => (bool) $r->archived,
                'is_manager_row' => (bool) $r->is_manager_row,
                'is_case_row' => (bool) $r->is_case_row,
                'is_hq_row' => (bool) $r->is_hq_row,
                'rules_hash' => $r->rules_hash,
            ])->toArray();

            $grossTotal = 0;
            $netTotal = 0;
            foreach ($rows as $r) {
                $rd = is_string($r->row_data) ? json_decode($r->row_data, true) : (array) $r->row_data;
                $grossTotal += (float) ($rd['gross'] ?? 0);
                $netTotal += (float) ($rd['net'] ?? 0);
            }

            $lastVer = (int) DB::table('payroll_snapshots')
                ->where('ym', $ym)->where('person_type', $personType)
                ->max('version');

            DB::table('payroll_snapshots')->insert([
                'ym' => $ym,
                'person_type' => $personType,
                'version' => $lastVer + 1,
                'snapshot_data' => json_encode($snapshotData),
                'gross_total' => $grossTotal,
                'net_total' => $netTotal,
                'headcount' => count($rows),
                'operator' => $operator,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // 快照失败不影响核算结果
            \Illuminate\Support\Facades\Log::warning('payroll.snapshot.save_failed', ['ym' => $ym, 'type' => $personType, 'err' => $e->getMessage()]);
        }
    }

    /**
     * GET /api/payroll/snapshots?ym=YYYY-MM&person_type=staff
     * 查询指定年月+人员类型的版本列表
     */
    public function snapshots(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ym = trim((string) $request->input('ym', ''));
        $type = trim((string) $request->input('person_type', 'staff'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '月份无效'], 400);
        }
        if (!in_array($type, ['staff', 'mgr', 'case', 'hq'], true)) {
            return response()->json(['ok' => false, 'error' => '人员类型无效'], 400);
        }
        $list = DB::table('payroll_snapshots')
            ->where('ym', $ym)->where('person_type', $type)
            ->orderBy('version', 'desc')
            ->get(['id', 'version', 'headcount', 'gross_total', 'net_total', 'operator', 'created_at']);
        return response()->json(['ok' => true, 'list' => $list]);
    }

    /**
     * POST /api/payroll/revert-snapshot
     * 回退到指定快照版本（删除当前数据，从快照恢复）
     * 参数：snapshot_id
     */
    public function revertSnapshot(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅管理员可回退版本'], 403);
        }
        $snapshotId = (int) $request->input('snapshot_id');
        if ($snapshotId <= 0) {
            return response()->json(['ok' => false, 'error' => '快照ID无效'], 400);
        }
        $snap = DB::table('payroll_snapshots')->where('id', $snapshotId)->first();
        if (!$snap) {
            return response()->json(['ok' => false, 'error' => '快照不存在'], 404);
        }

        DB::beginTransaction();
        try {
            $ym = $snap->ym;
            $type = $snap->person_type;

            // 删除当前数据
            $delQuery = DB::table('payroll_results')->where('year_month', $ym);
            if ($type === 'mgr') $delQuery->where('is_manager_row', true);
            elseif ($type === 'case') $delQuery->where('is_case_row', true);
            elseif ($type === 'hq') $delQuery->where('is_hq_row', true);
            else $delQuery->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
            // 已归档锁定的工资不允许被快照回退静默覆盖（与"归档后禁止重算/微调"同一规矩）
            if ((clone $delQuery)->where('archived', true)->exists()) {
                DB::rollBack();
                return response()->json(['ok' => false, 'error' => '该月存在已归档锁定的工资，回退会覆盖已核定数据。请先解锁归档后再回退。'], 400);
            }
            $deleted = $delQuery->delete();

            // 从快照恢复
            $data = json_decode($snap->snapshot_data, true);
            $restored = 0;
            foreach ($data as $row) {
                DB::table('payroll_results')->insert([
                    'year_month' => $ym,
                    'staff_legacy_id' => $row['staff_legacy_id'],
                    'project_name' => $row['project_name'],
                    'row_data' => $row['row_data'],
                    'archived' => $row['archived'] ? 1 : 0,
                    'is_manager_row' => $row['is_manager_row'] ? 1 : 0,
                    'is_case_row' => $row['is_case_row'] ? 1 : 0,
                    'is_hq_row' => $row['is_hq_row'] ? 1 : 0,
                    // 恢复规则指纹：快照里存了就连同恢复，否则追溯"按哪版规则算的"会断链
                    'rules_hash' => $row['rules_hash'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $restored++;
            }

            DB::commit();
            $typeLabels = ['staff' => '员工', 'mgr' => '管理人员', 'case' => '案场人员', 'hq' => '总部人员'];
            $this->logOp($request, '快照恢复', "{$ym} " . ($typeLabels[$type] ?? $type) . "工资恢复到快照 v{$snap->version}（恢复 {$restored} 行）");
            return response()->json(['ok' => true, 'deleted' => $deleted, 'restored' => $restored]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['ok' => false, 'error' => '回退失败：' . $e->getMessage()], 500);
        }
    }

    /** 从 dept_path（形如 "罗庄春暖花开/客服部"）解析末级部门名；末级等于项目名时回退上一级（与 PayrollCalculator 同逻辑） */
    private function deptFromPath(?string $deptPath, string $project): string
    {
        $path = trim((string) $deptPath);
        if ($path === '') return '';
        $parts = array_values(array_filter(array_map('trim', preg_split('#[\\\/]#u', $path)), fn($s) => $s !== ''));
        if (!$parts) return '';
        $last = end($parts);
        if ($last === $project && count($parts) >= 2) $last = $parts[count($parts) - 2];
        return $last === $project ? '' : (string) $last;
    }

    /** 从 sheet 名解析月份（YYYY-MM / M月 / YY.MM / YY年M月）；无法解析时回退到 $fallback */
    private function parseSheetMonth(string $sheetName, string $fallback): ?string
    {
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $sheetName, $m)) {
            return sprintf('%04d-%02d', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2})月$/', $sheetName, $m)) {
            $year = $fallback !== '' ? (int) substr($fallback, 0, 4) : (int) date('Y');
            return sprintf('%04d-%02d', $year, (int) $m[1]);
        }
        // YY.MM 格式（如 26.06 → 2026-06）
        if (preg_match('/^(\d{2})\.(\d{1,2})$/', $sheetName, $m)) {
            return sprintf('20%02d-%02d', (int) $m[1], (int) $m[2]);
        }
        // YY年M月 格式（如 26年6月 → 2026-06）
        if (preg_match('/^(\d{2})年(\d{1,2})月$/', $sheetName, $m)) {
            return sprintf('20%02d-%02d', (int) $m[1], (int) $m[2]);
        }
        if ($fallback !== '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $fallback)) {
            return $fallback;
        }
        return null;
    }
}
