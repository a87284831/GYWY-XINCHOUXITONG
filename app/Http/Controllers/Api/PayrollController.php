<?php

namespace App\Http\Controllers\Api;

use App\Services\CalcRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollController extends ApiController
{
    public function attendance(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) {
            return $account;
        }
        $ym = $request->string('ym')->toString();
        $project = $request->string('project')->toString();
        if ($this->isProjectScope($account)) {
            $project = (string) $account->project_name;
        } else {
            // 虚拟汇总选项（管理人员/案场人员）：聚合各项目考勤块中该类别的行
            $group = \App\Services\PayrollCalculator::ATT_VIRTUAL_GROUPS[$project] ?? null;
            if ($group) {
                return $this->attendanceVirtualGroup($ym, $project, $group, $request->boolean('warnings_only'));
            }
        }
        $record = DB::table('payroll_attendance')
            ->where('year_month', $ym)->where('project_name', $project)->first();
        $editor = $this->attendanceEditorContext();
        if (!$record) {
            return response()->json(['ok' => true, 'ym' => $ym, 'project' => $project,
                'rows' => [], 'order' => [], 'depts' => [], 'hire_dates' => [], 'stats' => [], 'locked' => false, 'symbol_warnings' => [],
                'symbols' => $editor['symbols'], 'deduction_rules' => $editor['deduction_rules'], 'custom_fields' => $editor['custom_fields'],
                'row_projects' => [], 'row_names' => [], 'row_edit_blocks' => [], 'can_edit' => false, 'edit_block_reason' => '本月尚无考勤数据']);
        }
        $rows = $this->jsonValue($record->rows) ?: [];
        // 顶部提示条只需未知符号告警：轻量返回，不计算整表统计
        $symbolWarnings = $this->symbolWarnings($rows, $project, $ym);
        if ($request->boolean('warnings_only')) {
            return response()->json(['ok' => true, 'ym' => $ym, 'project' => $project,
                'symbol_warnings' => $symbolWarnings]);
        }
        $symbols = \App\Services\PayrollCalculator::symbols(); $stats = [];
        // 缺卡阶梯规则（attView 预览金额与核算一致）
        $rules = new \App\Services\CalcRules();
        $missEnabled = $rules->flag('deduction_rules.miss_punch.enabled', true);
        $missFirst3 = $rules->num('deduction_rules.miss_punch.first_3', 30);
        $missAfter3 = $rules->num('deduction_rules.miss_punch.after_3', 50);
        $lateEnabled = $rules->flag('deduction_rules.late_early.enabled', true);
        $latePer = $rules->num('deduction_rules.late_early.per_time', 10);
        foreach ($rows as $name => $attendance) {
            $stats[$name] = $this->attendanceRowStats($attendance, $symbols, $missEnabled, $missFirst3, $missAfter3, $lateEnabled, $latePer);
        }
        // 查看已上传考勤：按人员档案部门排序（同部门保持上传表格行序），并回传部门/入职日期供页面显示
        $depts = $this->attendanceDeptMap($project, $rows);
        $hireDates = $this->attendanceHireDates($project, $rows);
        $order = $this->sortNamesByDept(\App\Services\PayrollCalculator::attendanceOrder($record, $rows), $depts);
        // 在线编辑权限：已归档 / 已有薪资核算结果 / 已锁定 一律只读
        $blockReason = $this->attendanceEditBlockReason($ym, $project, (bool) $record->locked);
        $rowProjects = []; $rowNames = []; $rowBlocks = [];
        foreach ($rows as $name => $att) {
            $rowProjects[$name] = $project;
            $rowNames[$name] = $name;
            $rowBlocks[$name] = $blockReason;
        }
        return response()->json(['ok' => true, 'ym' => $ym, 'project' => $project,
            // 乐观锁版本号：前端保存时回传，后端据此拒绝基于旧版本的覆盖（缺此字段会导致保存被误判冲突）
            'version' => (int) ($record->version ?? 0),
            'rows' => $this->jsonValue($record->rows),
            'order' => $order,
            'depts' => $depts,
            'hire_dates' => $hireDates,
            'stats' => $stats,
            'locked' => (bool) $record->locked,
            'symbol_warnings' => $symbolWarnings,
            'symbols' => $editor['symbols'],
            'deduction_rules' => $editor['deduction_rules'],
            'custom_fields' => $editor['custom_fields'],
            'row_projects' => $rowProjects,
            'row_names' => $rowNames,
            'row_edit_blocks' => $rowBlocks,
            'can_edit' => $blockReason === '' && count($rows) > 0,
            'edit_block_reason' => $blockReason,
            'meta' => ['uploaded_at' => $record->updated_at]]);
    }

    /** 考勤在线编辑所需上下文：符号库元数据、扣款规则、启用的自定义项（与模板/核算同源） */
    private function attendanceEditorContext(): array
    {
        $rules = new \App\Services\CalcRules();
        $symbols = [];
        foreach (\App\Services\PayrollCalculator::symbols() as $sym => $meta) {
            $symbols[] = [
                'symbol' => (string) $sym,
                'name' => (string) ($meta['name'] ?? $meta['label'] ?? ''),
                'category' => (string) ($meta['category'] ?? ''),
                'in_required' => !empty($meta['in_required']),
                'in_actual' => !empty($meta['in_actual']),
                'value' => (float) ($meta['value'] ?? 1),
                'repeatable' => \App\Services\PayrollCalculator::isRepeatableSymbol($meta),
            ];
        }
        $cf = [];
        $snap = DB::table('legacy_json_snapshots')->where('file_name', 'calc_rules.json')->first();
        $payload = $snap ? (json_decode((string) $snap->payload, true) ?: []) : [];
        foreach (($payload['rules']['custom_fields'] ?? []) as $f) {
            $nm = trim((string) ($f['name'] ?? ''));
            if (!empty($f['enabled']) && $nm !== '') $cf[] = $nm;
        }
        return [
            'symbols' => $symbols,
            'deduction_rules' => [
                'miss_enabled' => $rules->flag('deduction_rules.miss_punch.enabled', true),
                'miss_first3' => $rules->num('deduction_rules.miss_punch.first_3', 30),
                'miss_after3' => $rules->num('deduction_rules.miss_punch.after_3', 50),
                'late_enabled' => $rules->flag('deduction_rules.late_early.enabled', true),
                'late_per' => $rules->num('deduction_rules.late_early.per_time', 10),
            ],
            'custom_fields' => $cf,
        ];
    }

    /** 在线编辑拦截原因：已归档 > 已有薪资核算结果 > 已锁定（空串=可编辑） */
    private function attendanceEditBlockReason(string $ym, string $project, bool $locked): string
    {
        $q = DB::table('payroll_results')->where('year_month', $ym)->where('project_name', $project);
        if ((clone $q)->where('archived', true)->exists()) return '该月工资已归档，不能修改考勤';
        if ($q->exists()) return '该月已有薪资核算结果，不能修改考勤（如需修改请先删除当月核算结果）';
        if ($locked) return '考勤已锁定为最终版本，请先解锁再修改';
        return '';
    }

    /** 考勤查看的部门映射：优先按行内 staff_id，旧数据按同项目姓名兜底 */
    private function attendanceDeptMap(string $project, array $rows): array
    {
        $staff = DB::table('payroll_staff')->where('project_name', $project)->where('deleted', false)
            ->get(['legacy_id', 'name', 'dept_path']);
        $byId = []; $byName = [];
        foreach ($staff as $s) {
            $dept = \App\Services\PayrollCalculator::deptName($s->dept_path ?? null, $project);
            $byId[(int) $s->legacy_id] = $dept;
            if (!isset($byName[$s->name])) $byName[$s->name] = $dept;
        }
        $out = [];
        foreach ($rows as $name => $att) {
            $sid = is_array($att) ? ($att['staff_id'] ?? null) : null;
            $out[$name] = $sid !== null && isset($byId[(int) $sid])
                ? $byId[(int) $sid]
                : ($byName[$name] ?? '');
        }
        return $out;
    }

    /** 考勤查看的入职日期映射：优先按行内 staff_id，旧数据按同项目姓名兜底 */
    private function attendanceHireDates(string $project, array $rows): array
    {
        $staff = DB::table('payroll_staff')->where('project_name', $project)->where('deleted', false)
            ->get(['legacy_id', 'name', 'hire_date']);
        $byId = []; $byName = [];
        foreach ($staff as $s) {
            $hd = $s->hire_date ? substr((string) $s->hire_date, 0, 10) : '';
            $byId[(int) $s->legacy_id] = $hd;
            if (!isset($byName[$s->name])) $byName[$s->name] = $hd;
        }
        $out = [];
        foreach ($rows as $name => $att) {
            $sid = is_array($att) ? ($att['staff_id'] ?? null) : null;
            $out[$name] = $sid !== null && isset($byId[(int) $sid])
                ? $byId[(int) $sid]
                : ($byName[$name] ?? '');
        }
        return $out;
    }

    /** 按部门稳定排序：空部门排最后，同部门保持原行序（PHP 8 usort 稳定） */
    private function sortNamesByDept(array $names, array $depts): array
    {
        usort($names, function ($a, $b) use ($depts) {
            $da = (string) ($depts[$a] ?? '');
            $db = (string) ($depts[$b] ?? '');
            if ($da === '' && $db !== '') return 1;
            if ($da !== '' && $db === '') return -1;
            return strcmp($da, $db);
        });
        return $names;
    }

    /** 单块考勤的未知符号告警（考勤页提示条与核算告警共用口径） */
    private function symbolWarnings(array $rows, string $project, string $ym): array
    {
        $symbols = \App\Services\PayrollCalculator::symbols();
        $out = [];
        foreach ($rows as $name => $attendance) {
            $unknown = \App\Services\PayrollCalculator::unknownSymbols($attendance['days'] ?? [], $symbols);
            if (!$unknown) {
                continue;
            }
            $parts = [];
            foreach ($unknown as $day => $symbol) {
                $parts[] = "{$ym}-" . str_pad((string)$day, 2, '0', STR_PAD_LEFT) . "「{$symbol}」";
            }
            $out[] = [
                'name' => $name, 'project' => $project, 'ym' => $ym,
                'count' => count($unknown),
                'detail' => implode('、', array_slice($parts, 0, 8)) . (count($parts) > 8 ? ' 等' . count($parts) . ' 处' : ''),
            ];
        }
        return $out;
    }

    /**
     * 虚拟汇总选项查看：聚合全公司某类别（manager/case）人员分散在各项目考勤块中的行。
     * 口径与 uploadVirtualGroup 一致：按月 categoryMap 分类、过滤离职、管理人员不含物业总部。
     * 跨项目同名时显示名加项目后缀，避免键冲突互相覆盖。
     */
    private function attendanceVirtualGroup(string $ym, string $project, array $group, bool $warningsOnly = false): JsonResponse
    {
        $category = $group['category'];
        $catMap = \App\Services\PayrollCalculator::categoryMap($ym);
        $staff = DB::table('payroll_staff')->where('deleted', false)
            ->where(function ($q) use ($ym) {
                $q->where(function ($qq) { $qq->where('status', '!=', '离职')->whereNull('resign_date'); })
                  ->orWhere('resign_date', '>=', $ym . '-01');
            })
            ->get(['legacy_id', 'name', 'project_name', 'dept_path', 'hire_date'])
            ->filter(function ($p) use ($catMap, $category) {
                if (($catMap[(int) $p->legacy_id] ?? 'staff') !== $category) return false;
                return !($category === 'manager' && $p->project_name === \App\Services\PayrollCalculator::HQ_PROJECT);
            })->values();
        $byProject = []; $deptById = []; $deptByKey = []; $hireById = []; $hireByKey = [];
        foreach ($staff as $p) {
            $byProject[$p->project_name][$p->name] = true;
            $dept = \App\Services\PayrollCalculator::deptName($p->dept_path ?? null, (string) $p->project_name);
            $deptById[(int) $p->legacy_id] = $dept;
            $deptByKey[$p->project_name . '|' . $p->name] = $dept;
            $hd = $p->hire_date ? substr((string) $p->hire_date, 0, 10) : '';
            $hireById[(int) $p->legacy_id] = $hd;
            $hireByKey[$p->project_name . '|' . $p->name] = $hd;
        }

        $symbols = \App\Services\PayrollCalculator::symbols();
        $rules = new \App\Services\CalcRules();
        $missEnabled = $rules->flag('deduction_rules.miss_punch.enabled', true);
        $missFirst3 = $rules->num('deduction_rules.miss_punch.first_3', 30);
        $missAfter3 = $rules->num('deduction_rules.miss_punch.after_3', 50);
        $lateEnabled = $rules->flag('deduction_rules.late_early.enabled', true);
        $latePer = $rules->num('deduction_rules.late_early.per_time', 10);

        $entries = [];
        foreach ($byProject as $proj => $namesInProj) {
            $record = DB::table('payroll_attendance')->where('record_key', $ym . '|' . $proj)->first();
            if (!$record) continue;
            $recordRows = $this->jsonValue($record->rows) ?: [];
            // 块内按上传表格行序（MySQL JSON 会重排对象键，需用 data.order 还原）
            foreach (\App\Services\PayrollCalculator::attendanceOrder($record, $recordRows) as $name) {
                $attendance = $recordRows[$name];
                if (!isset($namesInProj[$name])) continue;
                $entries[] = ['name' => $name, 'project' => $proj, 'att' => $attendance,
                    'dept' => $deptById[(int) ($attendance['staff_id'] ?? 0)] ?? ($deptByKey[$proj . '|' . $name] ?? ''),
                    'hire' => $hireById[(int) ($attendance['staff_id'] ?? 0)] ?? ($hireByKey[$proj . '|' . $name] ?? ''),
                    'st' => $warningsOnly ? [] : $this->attendanceRowStats($attendance, $symbols, $missEnabled, $missFirst3, $missAfter3, $lateEnabled, $latePer)];
            }
        }
        // 顶部提示条：只返回未知符号告警（跨项目按各自项目名标注）
        if ($warningsOnly) {
            $warnings = [];
            foreach ($entries as $e) {
                $warnings = array_merge($warnings, $this->symbolWarnings([$e['name'] => $e['att']], $e['project'], $ym));
            }
            return response()->json(['ok' => true, 'ym' => $ym, 'project' => $project,
                'symbol_warnings' => $warnings]);
        }
        // 虚拟组跨项目合并：按项目 → 部门排序；同项目同部门保持各项目上传表格行序
        usort($entries, function ($a, $b) {
            $cmp = strcmp((string) $a['project'], (string) $b['project']);
            if ($cmp !== 0) return $cmp;
            $da = (string) ($a['dept'] ?? ''); $db = (string) ($b['dept'] ?? '');
            if ($da === '' && $db !== '') return 1;
            if ($da !== '' && $db === '') return -1;
            return strcmp($da, $db);
        });
        $nameCounts = [];
        foreach ($entries as $e) { $nameCounts[$e['name']] = ($nameCounts[$e['name']] ?? 0) + 1; }
        $editor = $this->attendanceEditorContext();
        $rows = []; $stats = []; $depts = []; $hireDates = []; $rowProjects = []; $rowNames = []; $rowBlocks = [];
        $blockCache = [];
        foreach ($entries as $e) {
            $key = $nameCounts[$e['name']] > 1 ? $e['name'] . '（' . $e['project'] . '）' : $e['name'];
            $rows[$key] = $e['att'];
            $stats[$key] = $e['st'];
            $depts[$key] = $e['dept'] ?? '';
            $hireDates[$key] = $e['hire'] ?? '';
            $rowProjects[$key] = $e['project'];
            $rowNames[$key] = $e['name'];
            if (!isset($blockCache[$e['project']])) {
                $rec = DB::table('payroll_attendance')->where('record_key', $ym . '|' . $e['project'])->first();
                $blockCache[$e['project']] = $this->attendanceEditBlockReason($ym, $e['project'], $rec ? (bool) $rec->locked : false);
            }
            $rowBlocks[$key] = $blockCache[$e['project']];
        }
        $firstReason = '';
        foreach ($rowBlocks as $r) { if ($r !== '') { $firstReason = $r; break; } }
        return response()->json(['ok' => true, 'ym' => $ym, 'project' => $project,
            // version 供在线保存做乐观锁（并发覆盖保护）；虚拟组多块时前端不会校验
            'version' => (int) ($record->version ?? 0),
            'rows' => $rows, 'order' => array_keys($rows), 'depts' => $depts, 'hire_dates' => $hireDates, 'stats' => $stats, 'locked' => false,
            'symbols' => $editor['symbols'], 'deduction_rules' => $editor['deduction_rules'], 'custom_fields' => $editor['custom_fields'],
            'row_projects' => $rowProjects, 'row_names' => $rowNames, 'row_edit_blocks' => $rowBlocks,
            'can_edit' => count($rows) > 0 && $firstReason === '', 'edit_block_reason' => $firstReason,
            'meta' => ['uploaded_at' => '']]);
    }

    /**
     * 单行考勤统计（含迟到早退/缺卡扣款预览）：应出勤按符号 value 加权。
     * 扣款金额一律以系统设置（deduction_rules）为准，不再叠加/沿用上传表里的手填扣款列。
     */
    private function attendanceRowStats(array $attendance, array $symbols, bool $missEnabled, float $missFirst3, float $missAfter3, bool $lateEnabled = true, float $latePer = 10.0): array
    {
        // 统计列一律走存值锚定（缺列才数格子）：与核算、导出同一口径
        $st = \App\Services\PayrollCalculator::storedStats($attendance, $symbols);
        // 应出勤/实际出勤展示值：与核算、导出共用同一判定（字段缺失才回退，填 0 就是 0）
        $st['req_attend'] = \App\Services\PayrollCalculator::storedOrFallback($attendance, 'req_attend', $st['required']);
        $st['act_attend'] = \App\Services\PayrollCalculator::storedOrFallback($attendance, 'act_attend', $st['attend']);
        // 应出勤按 value 加权（让"半"符号算 0.5 天，与人力手填口径对齐；required 仍按 in_required 计 1 天，核算逻辑不变）
        $st['required_value'] = 0.0;
        foreach (($attendance['days'] ?? []) as $d) {
            // 按次符号重复填写（如「□□」）当天仍只算 1 天，不按字符数重复计天
            $parsed = \App\Services\PayrollCalculator::daySymbol((string)$d, $symbols);
            if ($parsed && !empty($parsed[0]['in_required'])) $st['required_value'] += (float)($parsed[0]['value'] ?? 1);
        }
        // 上传后即可见的扣款预览：严格按系统设置金额计算（关闭则 0）
        $st['miss_deduct'] = $missEnabled
            ? round(\App\Services\PayrollCalculator::missPunchAmount((int)$st['miss'], $missFirst3, $missAfter3), 2)
            : 0.0;
        $st['late_deduct'] = $lateEnabled
            ? round(((float)($st['late'] ?? 0) + (float)($st['early'] ?? 0)) * $latePer, 2)
            : 0.0;
        return $st;
    }

    public function payroll(Request $request): JsonResponse
    {
        $account = $this->requirePerm($request, 'payroll');
        if ($account instanceof JsonResponse) {
            return $account;
        }
        $ym = $request->string('ym')->toString();
        // 管理人员工资表视图：仅总部可查看（type=manager）
        $managerView = $request->input('type') === 'manager';
        if ($managerView && $this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '管理人员工资表仅总部可见'], 403);
        }
        // 案场人员工资表视图：各项目可查看本项目案场人员（type=case）
        $caseView = $request->input('type') === 'case';
        // 总部人员工资表视图：仅总部可查看（type=hq）
        $hqView = $request->input('type') === 'hq';
        if ($hqView && $this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '总部人员工资表仅总部可见'], 403);
        }
        $query = DB::table('payroll_results')->where('year_month', $ym);
        if ($managerView) {
            $query->where('is_manager_row', true)->where('is_hq_row', false);
        } elseif ($caseView) {
            $query->where('is_case_row', true)->where('is_hq_row', false);
        } elseif ($hqView) {
            $query->where('is_hq_row', true);
        } else {
            // 项目工资表（含项目账号与总部视图）一律不含管理人员行、案场人员行与总部行
            $query->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
        }
        if ($this->isProjectScope($account)) {
            // 项目账号：本项目该月已核算即可查看（不要求先归档）；是否已归档通过 archived 返回供页面判断
            $scopeQuery = DB::table('payroll_results')->where('year_month', $ym)
                ->where('project_name', (string) $account->project_name);
            if ($caseView) {
                $scopeQuery->where('is_case_row', true)->where('is_hq_row', false);
            } else {
                $scopeQuery->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
            }
            if (!$scopeQuery->exists()) {
                return response()->json(['ok' => false, 'error' => '本月薪资尚未核算，核算完成后才能查看'], 403);
            }
            $query->where('project_name', (string) $account->project_name);
        } elseif ($request->filled('project')) {
            $query->where('project_name', $request->string('project'));
        }
        if ($request->filled('department')) {
            $dept = $request->string('department')->toString();
            $query->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(row_data, '$.department')) = ?", [$dept]);
        }
        $rows = $query->get()->map(fn ($row) => $this->jsonValue($row->row_data))->filter()->values();
        // 统一按 项目→部门→岗位→姓名 排序（兼容历史落库未排序的数据）
        $rows = collect(\App\Services\PayrollCalculator::orderRows($rows->all()))->values();
        // 部门清单（供前端筛选下拉）
        $departments = $rows->pluck('department')->filter(fn ($d) => (string)$d !== '')->unique()->values();
        // 微调日志（问题4）：按当前列表行的人员口径附带，员工/管理/案场/总部四视图天然隔离
        $staffIds = $rows->pluck('staff_id')->filter()->values()->all();
        $logs = $staffIds
            ? DB::table('payroll_adjust_logs')->where('ym', $ym)
                ->whereIn('staff_legacy_id', $staffIds)->orderBy('id', 'desc')->limit(500)->get()
                ->map(fn ($l) => $this->formatAdjustLog($l))->values()
            : collect();
        // 微调高亮名单：本月有微调日志的人员（前端标黄，与日志口径一致）
        $adjustedIds = $staffIds
            ? DB::table('payroll_adjust_logs')->where('ym', $ym)
                ->whereIn('staff_legacy_id', $staffIds)->distinct()->pluck('staff_legacy_id')
                ->map(fn ($v) => (int) $v)->values()->all()
            : [];
        return response()->json(['ok' => true, 'ym' => $ym, 'rows' => $rows,
            'departments' => $departments,
            // 该月所有项目均已完成归档才视为"已核定锁定"（避免仅部分项目归档时误报已锁定）
            // 项目账号按本项目对应视图行是否全部归档判定，便于未归档/已归档状态下按钮准确禁用
            'archived' => $this->scopeArchived($account, $ym, $managerView, $caseView, $hqView),
            'adjusted_staff_ids' => $adjustedIds,
            'logs' => $logs]);
    }

    /**
     * GET /api/payroll/adjust-logs?staff_id=X&ym=可选
     * 单人微调历史（微调弹窗内展示）：admin 全量；项目账号限本项目人员且仅可见已归档月份。
     */
    public function adjustLogs(Request $request): JsonResponse
    {
        $account = $this->requirePerm($request, 'payroll');
        if ($account instanceof JsonResponse) {
            return $account;
        }
        $staffId = (int) $request->input('staff_id');
        if ($staffId <= 0) {
            return response()->json(['ok' => false, 'error' => 'staff_id 参数错误'], 400);
        }
        $query = DB::table('payroll_adjust_logs')->where('staff_legacy_id', $staffId);
        $ym = trim((string) $request->input('ym', ''));
        if ($ym !== '') {
            $query->where('ym', $ym);
        }
        if ($this->isProjectScope($account)) {
            $own = DB::table('payroll_staff')->where('legacy_id', $staffId)
                ->where('project_name', (string) $account->project_name)->exists();
            if (!$own) {
                return response()->json(['ok' => false, 'error' => '仅可查看本项目人员的微调记录'], 403);
            }
            // 与工资列表可见性一致：可见本项目已核算月份的记录（未归档也可查看本项目人员的微调记录）
            $visibleYms = DB::table('payroll_results')->where('staff_legacy_id', $staffId)
                ->where('project_name', (string) $account->project_name)
                ->pluck('year_month')->all();
            $query->whereIn('ym', $visibleYms);
        }
        $logs = $query->orderBy('id', 'desc')->limit(100)->get()
            ->map(fn ($l) => $this->formatAdjustLog($l))->values();
        return response()->json(['ok' => true, 'logs' => $logs]);
    }

    /** 微调日志行输出：JSON 列解码为数组；时间统一转北京时间（库内按 UTC 存储） */
    private function formatAdjustLog(object $l): array
    {
        return [
            'id' => (int) $l->id,
            'staff_id' => (int) $l->staff_legacy_id,
            'staff_name' => (string) $l->staff_name,
            'project' => (string) $l->project_name,
            'ym' => (string) $l->ym,
            'changes' => json_decode((string) ($l->changes ?? '[]'), true) ?: [],
            'row_before' => json_decode((string) ($l->row_before ?? '{}'), true) ?: [],
            'row_after' => json_decode((string) ($l->row_after ?? '{}'), true) ?: [],
            'reason' => (string) ($l->reason ?? ''),
            'operator' => (string) $l->operator,
            'operator_role' => (string) $l->operator_role,
            'created_at' => $this->localTime($l->created_at ?? null),
        ];
    }

    /** UTC 存储时间 → Asia/Shanghai 展示时间（'Y-m-d H:i:s'） */
    private function localTime(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '';
        }
        try {
            return \Carbon\Carbon::parse($ts, config('app.timezone') ?: 'UTC')
                ->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return $ts;
        }
    }

    /** 微调字段中文标签（导出用，与前端 FIELD_CN 保持一致） */
    private const ADJUST_FIELD_CN = [
        'req_att' => '应出勤', 'act_att' => '实际出勤', 'perf_att' => '绩效计薪出勤', 'coef' => '绩效系数',
        'night' => '夜班/话费补贴', 'meal' => '餐补', 'title_sub' => '其他补贴', 'reward' => '月度奖励', 'backpay' => '补发工资', 'welfare' => '已发福利(计税不发现金)',
        'punish' => '月度扣罚', 'late_d' => '迟到早退扣款', 'miss_d' => '缺卡扣款', 'other_d' => '其他扣款', 'uniform_d' => '工装扣款',
        'pen' => '养老保险', 'med' => '医疗保险', 'une' => '失业保险', 'house' => '公积金', 'big' => '大病',
        'spec_rent' => '租房租金', 'spec_loan' => '住房贷款利息', 'spec_child' => '子女教育', 'spec_elder' => '赡养老人',
        'spec_edu' => '继续教育', 'spec_baby' => '婴幼儿照护',
        'actual_tax' => '本月实缴个税', 'tax_diff' => '个税补差(±计实发)', 'remark' => '备注',
    ];

    /** 日志数值格式化：去尾零（0 → "0"，200.0 → "200"，30.5 → "30.5"） */
    private function logNum(mixed $v): string
    {
        if ($v === null || $v === '') return '(空)';
        if (!is_numeric($v)) return (string) $v;
        $s = number_format((float) $v, 2, '.', '');
        return rtrim(rtrim($s, '0'), '.');
    }

    /** 单条日志的调整内容中文描述：'餐补: 0 → 200；月度奖励: 0 → 100' */
    private function formatChangesCn(array $changes): string
    {
        $parts = [];
        foreach ($changes as $c) {
            $label = self::ADJUST_FIELD_CN[$c['field'] ?? ''] ?? (string) ($c['field'] ?? '');
            if (($c['field'] ?? '') === 'remark') {
                $old = ($c['old'] ?? '') === '' ? '(空)' : (string) $c['old'];
                $new = ($c['new'] ?? '') === '' ? '(空)' : (string) $c['new'];
                $parts[] = "备注: {$old} → {$new}";
                continue;
            }
            $parts[] = "{$label}: {$this->logNum($c['old'] ?? null)} → {$this->logNum($c['new'] ?? null)}";
        }
        return implode('；', $parts);
    }

    /**
     * GET /api/payroll/adjust-logs/export?ym=YYYY-MM
     * 微调日志 Excel 导出（仅总部管理员，薪酬微调专项改造）：当月全部微调记录留档对账。
     */
    public function exportAdjustLogs(Request $request): StreamedResponse|JsonResponse
    {
        $account = $this->requirePerm($request, 'payroll');
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅总部管理员可导出微调日志'], 403);
        }
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => 'ym 参数格式应为 YYYY-MM'], 400);
        }
        $logs = DB::table('payroll_adjust_logs')->where('ym', $ym)->orderBy('id')->get();
        $this->logOp($request, '工资导出', "{$ym} 导出微调日志，共 {$logs->count()} 条");

        $headers = ['时间', '操作人', '角色', '项目', '姓名', '月份', '调整内容', '调整后实发', '原因'];
        return response()->streamDownload(function () use ($logs, $headers) {
            $ss = new Spreadsheet();
            $sheet = $ss->getActiveSheet()->setTitle('微调日志');
            $sheet->fromArray($headers, null, 'A1');
            $r = 2;
            foreach ($logs as $l) {
                $rowAfter = json_decode((string) ($l->row_after ?? '{}'), true) ?: [];
                $sheet->fromArray([
                    $this->localTime($l->created_at ?? null),
                    (string) $l->operator,
                    (string) $l->operator_role,
                    (string) $l->project_name,
                    (string) $l->staff_name,
                    (string) $l->ym,
                    $this->formatChangesCn(json_decode((string) ($l->changes ?? '[]'), true) ?: []),
                    isset($rowAfter['net']) && $rowAfter['net'] !== null ? round((float) $rowAfter['net'], 2) : '',
                    (string) ($l->reason ?? ''),
                ], null, "A{$r}");
                $r++;
            }
            foreach (range('A', 'I') as $col) $sheet->getColumnDimension($col)->setAutoSize(true);
            $writer = new Xlsx($ss);
            $writer->save('php://output');
        }, "微调日志_{$ym}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * GET /api/payroll/delete-logs
     * 删除日志列表（仅总部管理员）：整月删除操作的审计留痕。
     */
    public function deleteLogs(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅总部管理员可查看删除日志'], 403);
        }
        $logs = DB::table('payroll_delete_logs')->orderBy('id', 'desc')->limit(200)->get()
            ->map(fn ($l) => [
                'id' => (int) $l->id,
                'ym' => (string) $l->ym,
                'scope' => json_decode((string) ($l->scope_info ?? '{}'), true) ?: [],
                'operator' => (string) $l->operator,
                'operator_role' => (string) $l->operator_role,
                'created_at' => (string) $l->created_at,
            ])->values();
        return response()->json(['ok' => true, 'logs' => $logs]);
    }

    /**
     * GET /api/payroll/delete-logs/export
     * 删除日志 Excel 导出（仅总部管理员）。
     */
    public function exportDeleteLogs(Request $request): StreamedResponse|JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅总部管理员可导出删除日志'], 403);
        }
        $logs = DB::table('payroll_delete_logs')->orderBy('id', 'desc')->limit(2000)->get();
        $this->logOp($request, '工资导出', "导出薪资删除日志，共 {$logs->count()} 条");

        $headers = ['时间', '操作人', '角色', '删除月份', '删除维度', '总行数', '员工行', '管理行', '案场行', '总部行', '微调日志', '涉及项目', '应发合计', '实发合计'];
        return response()->streamDownload(function () use ($logs, $headers) {
            $ss = new Spreadsheet();
            $sheet = $ss->getActiveSheet()->setTitle('删除日志');
            $sheet->fromArray($headers, null, 'A1');
            $r = 2;
            foreach ($logs as $l) {
                $scope = json_decode((string) ($l->scope_info ?? '{}'), true) ?: [];
                $sheet->fromArray([
                    (string) $l->created_at,
                    (string) $l->operator,
                    (string) $l->operator_role,
                    (string) $l->ym,
                    (string) ($scope['scope_label'] ?? '全部维度'),
                    (int) ($scope['total_rows'] ?? 0),
                    (int) ($scope['staff_rows'] ?? 0),
                    (int) ($scope['manager_rows'] ?? 0),
                    (int) ($scope['case_rows'] ?? 0),
                    (int) ($scope['hq_rows'] ?? 0),
                    (int) ($scope['adjust_logs'] ?? 0),
                    implode('、', $scope['projects'] ?? []),
                    $scope['total_gross'] ?? '',
                    $scope['total_net'] ?? '',
                ], null, "A{$r}");
                $r++;
            }
            foreach (range('A', 'N') as $col) $sheet->getColumnDimension($col)->setAutoSize(true);
            $writer = new Xlsx($ss);
            $writer->save('php://output');
        }, '薪资删除日志.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** 该月案场人员工资表是否已全部归档锁定 */
    private function allCaseArchived(string $ym): bool
    {
        $rows = DB::table('payroll_results')->where('year_month', $ym)
            ->where('is_case_row', true)->where('is_hq_row', false)->get();
        return !$rows->isEmpty() && $rows->every(fn ($r) => (int) $r->archived === 1);
    }

    /** 该月管理人员工资表是否已全部归档锁定 */
    private function allMgrsArchived(string $ym): bool
    {
        $rows = DB::table('payroll_results')->where('year_month', $ym)
            ->where('is_manager_row', true)->where('is_hq_row', false)->get();
        return !$rows->isEmpty() && $rows->every(fn ($r) => (int) $r->archived === 1);
    }

    /** 按行类型拆分：基层 / 管理 / 案场 / 总部（总部不计入项目汇总）。 */
    private function splitSummaryRows($records): array
    {
        $out = ['base' => collect(), 'manager' => collect(), 'case' => collect(), 'hq' => collect()];
        foreach ($records as $record) {
            $row = $this->jsonValue($record->row_data);
            if ((int) ($record->is_hq_row ?? 0) === 1) $out['hq']->push($row);
            elseif ((int) ($record->is_manager_row ?? 0) === 1) $out['manager']->push($row);
            elseif ((int) ($record->is_case_row ?? 0) === 1) $out['case']->push($row);
            else $out['base']->push($row);
        }
        return $out;
    }

    private function sumRows($rows, string $field): float
    {
        return round($rows->sum(fn ($row) => (float) ($row[$field] ?? 0)), 2);
    }

    public function summary(Request $request): JsonResponse
    {
        $account = $this->requirePerm($request, 'payroll');
        if ($account instanceof JsonResponse) {
            return $account;
        }
        $ym = $request->string('ym')->toString();
        // 隔离审计（2026-12-31）：项目账号的汇总口径不含管理人员与总部人员，
        // 人数/应发/实发/年度累计/预算执行率全部只算基层与案场，避免汇总数字里夹带管理人员薪资。
        $hideMgmt = $this->isProjectScope($account);
        $query = DB::table('payroll_results')->where('year_month', $ym);
        if ($hideMgmt) {
            $query->where('project_name', $account->project_name)
                ->where('is_manager_row', false)->where('is_hq_row', false);
        }
        $year = substr($ym, 0, 4); $month = (int) substr($ym, 5, 2);
        $budgets = DB::table('payroll_budgets')->where('year', (int) $year)->get()->keyBy('project_name');
        // 一次取回当年至当前月全部核算结果（累计预算执行率用），避免逐项目 N+1 查询
        $ytdQuery = DB::table('payroll_results')->whereBetween('year_month', [$year . '-01', $ym]);
        if ($hideMgmt) $ytdQuery->where('is_manager_row', false)->where('is_hq_row', false);
        $allYtd = $ytdQuery->get()->groupBy('project_name');
        $items = [];
        foreach ($query->get()->groupBy('project_name') as $project => $records) {
            $split = $this->splitSummaryRows($records);
            $budget = isset($budgets[$project]) ? ($this->jsonValue($budgets[$project]->data) ?: []) : [];
            $monthBudget = (float) ($budget['months'][(string) $month] ?? 0);
            $annualBudget = (float) ($budget['annual'] ?? 0);
            $ytdSplit = $this->splitSummaryRows($allYtd[$project] ?? collect());

            $baseGross = $this->sumRows($split['base'], 'gross');
            $managerGross = $this->sumRows($split['manager'], 'gross');
            $hqGross = $this->sumRows($split['hq'], 'gross');
            $caseGross = $this->sumRows($split['case'], 'gross');
            // 展示口径：基层 + 管理 + 总部合并；案场仍单独列示
            $gross = round($baseGross + $managerGross + $hqGross, 2);
            $baseNet = $this->sumRows($split['base'], 'net');
            $managerNet = $this->sumRows($split['manager'], 'net');
            $hqNet = $this->sumRows($split['hq'], 'net');
            $caseNet = $this->sumRows($split['case'], 'net');
            $ytdBase = $this->sumRows($ytdSplit['base'], 'gross');
            $ytdManager = $this->sumRows($ytdSplit['manager'], 'gross');
            $ytdHq = $this->sumRows($ytdSplit['hq'], 'gross');
            $ytdCase = $this->sumRows($ytdSplit['case'], 'gross');
            $ytdGross = round($ytdBase + $ytdManager + $ytdHq, 2);

            $items[] = [
                'project' => $project,
                'headcount' => $split['base']->count() + $split['manager']->count() + $split['hq']->count(),
                'base_headcount' => $split['base']->count(),
                'manager_headcount' => $split['manager']->count(),
                'case_headcount' => $split['case']->count(),
                'base_gross' => $baseGross, 'manager_gross' => $managerGross, 'case_gross' => $caseGross,
                'base_net' => $baseNet, 'manager_net' => $managerNet, 'case_net' => $caseNet,
                'gross' => $gross, 'net' => round($baseNet + $managerNet + $hqNet, 2),
                'month_budget' => $monthBudget,
                'month_rate' => $monthBudget > 0 ? round($gross / $monthBudget, 4) : 0,
                'annual_budget' => $annualBudget,
                'ytd_base_gross' => $ytdBase, 'ytd_manager_gross' => $ytdManager, 'ytd_case_gross' => $ytdCase,
                'ytd_gross' => $ytdGross,
                'annual_rate' => $annualBudget > 0 ? round($ytdGross / $annualBudget, 4) : 0,
                'calculated' => true,
            ];
        }
        $total = ['headcount' => array_sum(array_column($items, 'headcount')),
            'base_headcount' => array_sum(array_column($items, 'base_headcount')),
            'manager_headcount' => array_sum(array_column($items, 'manager_headcount')),
            'case_headcount' => array_sum(array_column($items, 'case_headcount')),
            'base_gross' => round(array_sum(array_column($items, 'base_gross')), 2),
            'manager_gross' => round(array_sum(array_column($items, 'manager_gross')), 2),
            'case_gross' => round(array_sum(array_column($items, 'case_gross')), 2),
            'gross' => round(array_sum(array_column($items, 'gross')), 2),
            'net' => round(array_sum(array_column($items, 'net')), 2),
            'case_net' => round(array_sum(array_column($items, 'case_net')), 2),
            'month_budget' => round(array_sum(array_column($items, 'month_budget')), 2),
            'month_rate' => 0, 'annual_budget' => round(array_sum(array_column($items, 'annual_budget')), 2),
            'ytd_base_gross' => round(array_sum(array_column($items, 'ytd_base_gross')), 2),
            'ytd_manager_gross' => round(array_sum(array_column($items, 'ytd_manager_gross')), 2),
            'ytd_case_gross' => round(array_sum(array_column($items, 'ytd_case_gross')), 2),
            'ytd_gross' => round(array_sum(array_column($items, 'ytd_gross')), 2), 'annual_rate' => 0];
        $total['month_rate'] = $total['month_budget'] > 0 ? round($total['gross'] / $total['month_budget'], 4) : 0;
        $total['annual_rate'] = $total['annual_budget'] > 0 ? round($total['ytd_gross'] / $total['annual_budget'], 4) : 0;
        $caseTotal = ['headcount' => $total['case_headcount'], 'gross' => $total['case_gross'], 'net' => $total['case_net']];
        $archived = $this->isProjectScope($account)
            ? (DB::table('payroll_results')->where('year_month', $ym)
                ->where('project_name', $account->project_name)
                ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false)
                ->where('archived', false)->doesntExist()
                && DB::table('payroll_results')->where('year_month', $ym)
                    ->where('project_name', $account->project_name)->exists())
            : $this->allArchived($ym);
        return response()->json(['ok' => true, 'ym' => $ym, 'items' => $items, 'total' => $total,
            'case_total' => $caseTotal, 'archived' => $archived,
            // 项目账号口径说明：汇总不含管理人员/总部人员（前端据此在表头标注）
            'excludes_managers' => $hideMgmt]);
    }

    /** GET /api/payroll/archive-status?ym=2026-10：导出前只读查询归档状态。 */
    public function archiveStatus(Request $request): JsonResponse
    {
        $account = $this->requirePerm($request, 'payroll');
        if ($account instanceof JsonResponse) return $account;
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '月份格式应为 YYYY-MM'], 400);
        }
        if ($this->isProjectScope($account)) {
            $rows = DB::table('payroll_results')->where('year_month', $ym)
                ->where('project_name', $account->project_name)
                ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false)
                ->get(['archived']);
            return response()->json([
                'ok' => true, 'ym' => $ym, 'project' => (string) $account->project_name,
                'calculated' => $rows->isNotEmpty(),
                'archived' => $rows->isNotEmpty() && $rows->every(fn ($r) => (int) $r->archived === 1),
            ]);
        }
        return response()->json(['ok' => true, 'ym' => $ym, 'project' => null,
            'calculated' => true, 'archived' => $this->allArchived($ym)]);
    }

    /**
     * 列表视图「已归档锁定」状态：项目账号按本项目该视图行判定（便于微调按钮状态），
     * 总部账号沿用全月全项目口径（原逻辑不变）。
     */
    private function scopeArchived(object $account, string $ym, bool $managerView, bool $caseView, bool $hqView): bool
    {
        if ($this->isProjectScope($account)) {
            $q = DB::table('payroll_results')->where('year_month', $ym)
                ->where('project_name', (string) $account->project_name);
            if ($caseView) {
                $q->where('is_case_row', true)->where('is_hq_row', false);
            } else {
                $q->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
            }
            $rows = $q->get(['archived']);
            return !$rows->isEmpty() && $rows->every(fn ($r) => (int) $r->archived === 1);
        }
        if ($managerView) return $this->allMgrsArchived($ym);
        if ($caseView) return $this->allCaseArchived($ym);
        if ($hqView) return $this->allHqArchived($ym);
        return $this->allArchived($ym);
    }

    /** 该月总部人员工资表是否已全部归档锁定 */
    private function allHqArchived(string $ym): bool
    {
        $rows = DB::table('payroll_results')->where('year_month', $ym)
            ->where('is_hq_row', true)->get();
        return !$rows->isEmpty() && $rows->every(fn ($r) => (int) $r->archived === 1);
    }
    /**
     * 该月所有项目是否均已归档（部分归档不算整体锁定；仅按员工表行判定，
     * 管理/案场/总部人员表各自独立锁定）。
     * 口径必须与员工视图查询一致：排除 is_manager_row / is_case_row / is_hq_row，
     * 否则案场行归档会让员工工资表误报"已锁定"（问题5）。
     */
    private function allArchived(string $ym): bool
    {
        $rows = DB::table('payroll_results')->where('year_month', $ym)
            ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false)
            ->select('project_name', DB::raw('MAX(archived) AS archived'))->groupBy('project_name')->get();
        return !$rows->isEmpty() && $rows->every(fn ($r) => (int) $r->archived === 1);
    }

    // ---------------- 季度/半年度绩效系数 ----------------

    /** 批量保存系数（同键 upsert，仅总部可操作） */
    public function savePeriodCoef(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) {
            return $account;
        }
        if ($this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '仅总部可录入绩效系数'], 403);
        }
        $type = $request->string('period_type')->toString();
        $key = trim($request->string('period_key')->toString());
        if (!in_array($type, ['quarterly', 'half_year'], true) || !preg_match('/^\d{4}-(Q[1-4]|H[12])$/', $key)) {
            return response()->json(['ok' => false, 'error' => '周期类型或标识无效'], 422);
        }
        $items = $request->input('items', []);
        if (!is_array($items)) {
            return response()->json(['ok' => false, 'error' => 'items 格式无效'], 422);
        }
        $saved = 0;
        foreach ($items as $it) {
            $sid = (int)($it['staff_legacy_id'] ?? 0);
            $coef = $it['coef'] ?? null;
            if ($sid <= 0 || !is_numeric($coef)) {
                continue;
            }
            // 双写：period_coefs 表（quarterly 法读）+ payroll_results 季度末月行（quarter_grade 法读主表 coef）
            DB::table('payroll_period_coefs')->upsert(
                ['staff_legacy_id' => $sid, 'period_type' => $type, 'period_key' => $key,
                    'coef' => round((float)$coef, 2), 'created_at' => now(), 'updated_at' => now()],
                ['staff_legacy_id', 'period_type', 'period_key'],
                ['coef', 'updated_at']
            );
            // quarter_grade 法：coef 同时写到季度末月行的 row_data.coef（PHP 处理 JSON，兼容 SQLite/MySQL）
            $month = $this->periodKeyToMonth($key);
            $existingResultRow = DB::table('payroll_results')
                ->where('year_month', $month)->where('staff_legacy_id', $sid)->where('archived', false)->first();
            if ($existingResultRow) {
                $rd = json_decode((string)$existingResultRow->row_data, true) ?: [];
                $rd['coef'] = round((float)$coef, 2);
                DB::table('payroll_results')->where('id', $existingResultRow->id)
                    ->update(['row_data' => json_encode($rd, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
            $saved++;
        }
        $this->logOp($request, '系数保存', "保存{$key} 绩效系数 {$saved} 人");
        return response()->json(['ok' => true, 'saved' => $saved]);
    }

    /** 周期 key → 季度末月（2026-Q1→2026-04, 2026-Q4→2027-01） */
    private function periodKeyToMonth(string $key): string
    {
        if (preg_match('/(\d{4})-(Q\d|H\d)/', $key, $m)) {
            $y = (int)$m[1]; $p = $m[2];
            $map = ['Q1' => '04', 'Q2' => '07', 'Q3' => '10', 'Q4' => '01', 'H1' => '07', 'H2' => '01'];
            $mm = $map[$p] ?? '04';
            $y2 = in_array($p, ['Q4', 'H2']) ? $y + 1 : $y;
            return "{$y2}-{$mm}";
        }
        return '2026-04';
    }

    /** 按周期查询已录系数（联人员姓名/项目/职级） */
    public function listPeriodCoef(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) {
            return $account;
        }
        $type = $request->string('period_type')->toString();
        $key = trim($request->string('period_key')->toString());
        $rows = DB::table('payroll_period_coefs')
            ->where('period_type', $type)->where('period_key', $key)->get();
        $staff = $rows->isEmpty() ? collect() : DB::table('payroll_staff')
            ->whereIn('legacy_id', $rows->pluck('staff_legacy_id')->all())->get()->keyBy('legacy_id');
        $items = $rows->map(function ($r) use ($staff) {
            $s = $staff[$r->staff_legacy_id] ?? null;
            $data = $s ? ($this->jsonValue($s->data) ?: []) : [];
            return [
                'staff_legacy_id' => (int)$r->staff_legacy_id,
                'name' => $s->name ?? '', 'project' => $s->project_name ?? '',
                'position' => $s->position ?? '', 'pay_grade' => (string)($data['pay_grade'] ?? ''),
                'coef' => (float)$r->coef,
            ];
        })->values();
        return response()->json(['ok' => true, 'period_type' => $type, 'period_key' => $key, 'items' => $items]);
    }

    /** 按核算月列出管理/总部人员的系数录入状态（仅季度末月可用） */
    public function pendingPeriodCoef(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) {
            return $account;
        }
        if ($this->isProjectScope($account)) {
            return response()->json(['ok' => false, 'error' => '仅总部可查看系数录入状态'], 403);
        }
        $ym = $request->string('ym')->toString();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '无效月份'], 422);
        }
        // 可选分类过滤：管理/总部 tab 各自录系数时只列本类人员（2026-10-20 用户报告弹窗混类）
        $category = $request->string('category')->toString();
        if ($category !== '' && !in_array($category, ['manager', 'hq'], true)) {
            return response()->json(['ok' => false, 'error' => '无效人员类型'], 422);
        }
        $year = (int)substr($ym, 0, 4);
        $month = (int)substr($ym, 5, 2);
        // 季度末月 → 刚结束季度的标识；7月/1月同时返回半年度标识
        [$qKey, $qFirstYm, $hKey] = match ($month) {
            4 => ["{$year}-Q1", "{$year}-01", null],
            7 => ["{$year}-Q2", "{$year}-04", "{$year}-H1"],
            10 => ["{$year}-Q3", "{$year}-07", null],
            1 => [($year - 1) . '-Q4', ($year - 1) . '-10', ($year - 1) . '-H2'],
            default => [null, null, null],
        };
        if ($qKey === null) {
            return response()->json(['ok' => false, 'error' => '当前月份不是季度末月，无需录入季度系数'], 422);
        }
        // 半年度系数仅「分期兑现绩效法(quarterly)」使用；季度绩效法(quarter_grade)/月度法均无半年度
        $calcRules = app(CalcRules::class);
        $cycles = [
            'manager' => $calcRules->raw('pay_rules.manager.cycle', 'monthly') ?: 'monthly',
            'hq' => $calcRules->raw('pay_rules.hq.cycle', 'monthly') ?: 'monthly',
        ];
        $effectiveHKey = in_array('quarterly', $cycles, true) ? $hKey : null;
        $staffQ = DB::table('payroll_staff')->where('deleted', false);
        $staffQ = $category !== ''
            ? $staffQ->where('person_type', $category)
            : $staffQ->whereIn('person_type', ['manager', 'hq']);
        $staff = $staffQ->get()
            // 周期开始前已离职的人员无需录入
            ->filter(fn ($s) => empty($s->resign_date) || substr((string)$s->resign_date, 0, 7) >= $qFirstYm)
            // 季度绩效法下仅「季度型」档位人员需要季度系数；月度型档位直接当月发放，不进名单
            ->filter(function ($s) use ($calcRules, $cycles) {
                if (($cycles[$s->person_type] ?? 'monthly') !== 'quarter_grade') {
                    return true;
                }
                $data = $this->jsonValue($s->data) ?: [];
                $grade = trim((string)($data['pay_grade'] ?? ''));
                $rule = $calcRules->getPayRule($s->person_type, $grade);
                return ($rule['configured'] ?? false) && ($rule['mode'] ?? 'monthly') === 'quarter';
            })
            ->values();
        $coefs = DB::table('payroll_period_coefs')
            ->whereIn('staff_legacy_id', $staff->pluck('legacy_id')->all() ?: [0])
            ->where(function ($q) use ($qKey, $effectiveHKey) {
                $q->where(fn ($w) => $w->where('period_type', 'quarterly')->where('period_key', $qKey));
                if ($effectiveHKey) {
                    $q->orWhere(fn ($w) => $w->where('period_type', 'half_year')->where('period_key', $effectiveHKey));
                }
            })->get();
        $qCoefs = $coefs->where('period_type', 'quarterly')->keyBy('staff_legacy_id');
        $hCoefs = $coefs->where('period_type', 'half_year')->keyBy('staff_legacy_id');
        $items = $staff->map(function ($s) use ($qCoefs, $hCoefs, $effectiveHKey) {
            $data = $this->jsonValue($s->data) ?: [];
            return [
                'staff_legacy_id' => (int)$s->legacy_id,
                'name' => $s->name, 'project' => $s->project_name, 'position' => $s->position,
                'person_type' => $s->person_type,
                'pay_grade' => (string)($data['pay_grade'] ?? ''),
                'coef' => isset($qCoefs[$s->legacy_id]) ? (float)$qCoefs[$s->legacy_id]->coef : null,
                'half_coef' => $effectiveHKey && isset($hCoefs[$s->legacy_id]) ? (float)$hCoefs[$s->legacy_id]->coef : null,
            ];
        })->values();
        return response()->json(['ok' => true, 'ym' => $ym, 'period' => $qKey, 'half_period' => $effectiveHKey, 'items' => $items]);
    }
}
