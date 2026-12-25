<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 薪资核算服务：读取"系统设置→工资计算规则"（CalcRules），按 UI 配置的参数与
 * 公式驱动计算。原 PayrollWriteController::calculate() 的硬编码全部迁移到这里，
 * 并按 UI 里的 13 类规则做真正生效。
 *
 * 与旧实现的关键差异：
 *   1. 病假系数 / 旷工倍数 / 缺卡阶梯 / 试用期不计绩效 / 是否按日期分段 等
 *      全部从 calc_rules 读取；缺省值保持与旧代码一致，避免未配置时结果漂移。
 *   2. 应发(gross) 与 实发(net) 使用 rules.formula.gross / rules.formula.net
 *      通过 Expr 求值（表达式引擎，无 eval）。
 *   3. 累计预扣的起点受 tax.cum_start 影响（jan=当年一月, prev_dec=上年十二月）。
 *   4. 无考勤数据时不再 delete+空 insert，避免误清空历史结果。
 *   5. 重算保留 archived 标记；未被重新核算的归档行原样回插，不再静默丢失。
 *   6. 公式求值失败（含未定义变量）直接抛异常，整月结果不落库，避免静默按 0 计薪。
 *   7. 考勤缺人不再静默跳过：missing 名单随结果返回，由前端透出提示。
 *   8. 写库走 GET_LOCK 命名锁 + chunk 批量插入，并记录规则快照哈希 rules_hash 便于追溯。
 */
class PayrollCalculator
{
    /** 类别到内部键的映射（考勤符号分类）。 */
    private const CATEGORIES = [
        '事假' => 'personal', '病假' => 'sick', '产假' => 'maternity', '年假调休' => 'paid',
        '缺卡' => 'miss', '旷工' => 'absent', '迟到' => 'late', '早退' => 'early',
    ];

    /**
     * 考勤统计列存值键（上传时按模板统计列落库）=> attendanceStats 内部键。
     * 核算、导出、考勤页必须共用 storedStats()，存值缺失（null/未提供）才回退数格子。
     */
    public const STAT_FIELDS = [
        'stat_personal' => 'personal', 'stat_sick' => 'sick', 'stat_maternity' => 'maternity',
        'stat_paid' => 'paid', 'stat_miss' => 'miss', 'stat_absent' => 'absent',
        'stat_late' => 'late', 'stat_early' => 'early',
    ];

    // 注意：welfare（已发福利/奖励）在应发公式中是加项（计入计税口径），在实发公式中是减项
    // （实发时扣回——即"福利计税但不实发"）。两条默认公式成对设计，对拍测试已锁定该口径；
    // 若在系统设置里自定义公式，必须成对同步调整，勿只改其一。
    private const DEFAULT_GROSS = 'base_pay + perf_pay + sick_pay + night + meal + title_sub + reward + backpay + welfare - punish - miss_d - late_d - other_d - uniform_d';

    /**
     * 绩效配置缺失错误码 → 中文文案。Task 3 归档检查将消费 perfErrorCode()
     * 据此决定是否拦截归档；文案需与 warnings danger reason 保持一致。
     */
    public const PERF_ERROR_CN = [
        'missing_coef'       => '季度/半年度绩效系数未录入',
        'missing_pay_grade'  => '薪酬档位缺失',
        'invalid_pay_grade'  => '薪酬档位不在专员级/主管级/经理级范围内',
        'missing_pay_rule'   => '该档位未配置绩效发放规则',
    ];

    /** 国家综合所得年度累计预扣率表（7 级），存储级距不全时的兜底 */
    public const DEFAULT_TAX_BRACKETS = [
        [36000, 0.03, 0], [144000, 0.10, 2520], [300000, 0.20, 16920],
        [420000, 0.25, 31920], [660000, 0.30, 52920], [960000, 0.35, 85920],
        [99999999999, 0.45, 181920],
    ];
    private const DEFAULT_NET   = 'gross - soc_total - actual_tax - welfare';

    /**
     * 实发下限保护台账（staff_id => 原负值）。
     * 实发按公式算出负数时一律置 0 落库（2026-12-16 口径），原值仅用于在核算结果里给出提示，不写库。
     */
    private array $netFloored = [];

    public function __construct(private readonly CalcRules $rules = new CalcRules()) {}

    /** 总部载体项目名（与 payroll_projects 表一致）：该项目人员走自己的考勤/工资入口，不计入跨项目管理表 */
    public const HQ_PROJECT = '物业公司总部';

    /** 季度绩效系数预取："staffId|ym" => coef|null；由 calculateGroup 一次填充，避免逐人查「本月已存工资行」造成 N+1 */
    private array $rowCoefPrefetch = [];

    /**
     * 考勤下拉框的跨项目虚拟"项目"：哨兵值 => [显示名, 人员分类]。
     * 下载 = 全公司该类人员（按项目分组）一张表；上传 = 按人合并回各自项目考勤块。
     */
    public const ATT_VIRTUAL_GROUPS = [
        '__managers__' => ['label' => '管理人员', 'category' => 'manager'],
        '__case__'     => ['label' => '案场人员', 'category' => 'case'],
    ];

    /**
     * 当月生效人员分类映射：legacy_id => category（staff/manager/case/hq）。
     *
     * person_type 保存"当前"分类，person_type_since 是该分类的生效日：
     *   - 生效日 <= 核算月月末：本月已按当前分类生效，直接使用；
     *   - 生效日 >  核算月月末：当前分类是该月之后才调整的，本月旧分类无记录可查，
     *     回退按基层员工（staff）核算并记日志——宁可少算，不冒算。
     */
    public static function categoryMap(string $ym): array
    {
        $monthEnd = date('Y-m-t', strtotime($ym . '-01'));
        $rows = DB::table('payroll_staff')->where('deleted', false)
            ->get(['legacy_id', 'person_type', 'person_type_since']);
        $map = [];
        foreach ($rows as $r) {
            $since = substr((string)($r->person_type_since ?? ''), 0, 10);
            if ($since !== '' && $since > $monthEnd && ($r->person_type ?: 'staff') !== 'staff') {
                \Illuminate\Support\Facades\Log::info('person_type_since 晚于核算月份，该月按基层员工核算', [
                    'legacy_id' => $r->legacy_id, 'person_type' => $r->person_type,
                    'person_type_since' => $since, 'ym' => $ym,
                ]);
                $map[$r->legacy_id] = 'staff';
                continue;
            }
            $map[$r->legacy_id] = $r->person_type ?: 'staff';
        }
        return $map;
    }

    /**
     * 计算并写库。返回 ['count'=>int,'skipped'=>array,'preserved_archived'=>int,'missing'=>array,'warnings'=>array]
     * 项目员工核算：限定项目清单，类别=staff。
     */
    public function calculate(string $ym, array $projects): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new RuntimeException('无效月份：' . $ym);
        }
        $projects = array_values(array_filter(array_map('strval', $projects), fn($p) => $p !== '' && $p !== self::HQ_PROJECT));
        if (!$projects) throw new RuntimeException('未指定项目');
        return $this->calculateGroup($ym, 'staff', [false, false, false], $projects);
    }

    /**
     * 管理人员核算：按月份汇总所有项目的管理人员（is_manager=1），
     * 生成独立的管理人员工资表（payroll_results.is_manager_row=1）。
     * 考勤仍取自各项目考勤块（管理人员随项目一起上传考勤）。
     */
    public function calculateManagers(string $ym): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new RuntimeException('无效月份：' . $ym);
        }
        return $this->calculateGroup($ym, 'manager', [true, false, false]);
    }

    /**
     * 案场人员核算：按月份汇总所有项目的案场人员（is_case_field=1），
     * 生成独立的案场人员工资表（payroll_results.is_case_row=1）。
     * 考勤仍取自各项目考勤块（案场人员随项目一起上传考勤）。
     */
    public function calculateCaseStaff(string $ym): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new RuntimeException('无效月份：' . $ym);
        }
        return $this->calculateGroup($ym, 'case', [false, true, false]);
    }

    /**
     * 总部人员核算：物业总部所有人员（无论是否管理人员/案场标记）单独核算，
     * 生成独立的总部人员工资表（payroll_results.is_hq_row=1）。
     * 考勤取自物业总部考勤块（总部考勤表单独上传）。
     */
    public function calculateHq(string $ym): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new RuntimeException('无效月份：' . $ym);
        }
        return $this->calculateGroup($ym, 'hq', [false, false, true]);
    }

    /**
     * 归档异常清单（danger 类）：locked=true 归档前调用，返回范围内需用户确认的异常名单。
     * 仅含两类：缺基数未核算者（missing_base）与绩效配置错误行（perf_error）；
     * info 类（net≤0）不在此列，不拦截归档。
     *
     * 与 calculateGroup 同源（同一份 symbols / categoryMap / 考勤块 / 行类型 where），
     * 防止两处口径漂移。findAttRow 保持 private，本方法作为同类实例方法用 $this 调用。
     *
     * @param string $ym    核算月 YYYY-MM
     * @param string $scope 'staff'|'manager'|'case'|'hq'
     * @return array<int,array{name:string,project:string,reason:string,kind:string}>
     */
    public function archiveBlockers(string $ym, string $scope): array
    {
        [$isManager, $isCase, $isHq] = match ($scope) {
            'manager' => [true, false, false],
            'case'    => [false, true, false],
            'hq'      => [false, false, true],
            default   => [false, false, false], // staff
        };

        $symbols   = self::symbols();
        $attBlocks = DB::table('payroll_attendance')->where('year_month', $ym)->where('locked', true)->get()->keyBy('project_name');
        $catMap    = self::categoryMap($ym);
        $staff     = DB::table('payroll_staff')->where('deleted', false)->get()
            ->filter(fn ($p) => ($catMap[$p->legacy_id] ?? 'staff') === $scope);
        // 与核算同源：同名脏档案被剔除后，不再作为归档拦截项出现
        [$staff] = $this->resolveDuplicateStaffNames($staff);

        $blockers = [];

        // 1) missing_base：薪资基数为 0 且当月有实际出勤的人员（核算时已被跳过，无 results 行）
        foreach ($staff as $p) {
            // 与核算同源：入职日晚于本月月末的人本就不出工资行，不能算「基数缺失」拦截项
            if (self::hiredAfterMonth($p->hire_date ?? null, $ym)) continue;
            $block = $attBlocks[$isHq ? self::HQ_PROJECT : $p->project_name] ?? null;
            if (!$block) continue; // 无考勤块无从判出勤，与核算 no_attendance 护栏一致
            $attRows = $this->jsonValue($block->rows) ?: [];
            $att = $this->findAttRow($attRows, $p);
            if ($att === null) continue; // 无考勤行属 info missing，不拦截归档
            $actual = self::actualAttendance($att, $symbols);
            if (self::hasMissingBase($p) && $actual > 0) {
                $isResigned = trim((string)$p->status) === '离职';
                $blockers[] = [
                    'name' => $p->name, 'project' => $p->project_name,
                    'reason' => $isResigned
                        ? "离职人员本月有出勤{$actual}天但固定月薪/基本工资均为0，未生成工资行；请补录钉钉花名册薪资并同步后重算"
                        : '薪资数据缺失（固定月薪/基本工资均为0），未生成工资行；请检查钉钉花名册同步后重算',
                    'kind' => 'missing_base',
                ];
            }
        }

        // 2) perf_error：已落库但绩效配置错误的 results 行（仅未归档范围；行类型 where 与 archive update 完全一致）
        $resQ = DB::table('payroll_results')->where('year_month', $ym)->where('archived', false);
        if ($isManager) {
            $resQ->where('is_manager_row', true)->where('is_hq_row', false);
        } elseif ($isCase) {
            $resQ->where('is_case_row', true);
        } elseif ($isHq) {
            $resQ->where('is_hq_row', true);
        } else {
            $resQ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
        }
        foreach ($resQ->get() as $r) {
            $row = $this->jsonValue($r->row_data) ?: [];
            $code = self::perfErrorCode($row);
            if ($code === null) continue;
            $blockers[] = [
                'name' => $row['name'] ?? '', 'project' => $row['project'] ?? $r->project_name,
                'reason' => '绩效工资未计入：' . (self::PERF_ERROR_CN[$code] ?? $code) . '，请补录后重算',
                'kind' => 'perf_error',
            ];
        }

        return $blockers;
    }

    /**
     * 四类人员共用的核算主体：取考勤 → 逐人计算 → 命名锁下事务内删旧插新（chunk）。
     *
     * @param string     $category 类别键（staff/manager/case/hq），来自 categoryMap
     * @param array      $flags    [is_manager_row, is_case_row, is_hq_row]
     * @param array|null $projects 仅项目核算（staff）用：限定项目清单；其余三类汇总全部项目
     * @return array{count:int,skipped:array,preserved_archived:int,missing:array,warnings:array}
     */
    private function calculateGroup(string $ym, string $category, array $flags, ?array $projects = null): array
    {
        // 每轮核算清空实发下限台账，避免上一轮残留导致误报
        $this->netFloored = [];
        [$isManager, $isCase, $isHq] = $flags;
        $symbols   = self::symbols();
        $attBlocks = DB::table('payroll_attendance')->where('year_month', $ym)->where('locked', true)->get()->keyBy('project_name');
        $catMap    = self::categoryMap($ym);
        $staffQ    = DB::table('payroll_staff')->where('deleted', false);
        if ($category === 'staff') $staffQ->whereIn('project_name', $projects)->where('project_name', '!=', self::HQ_PROJECT);
        // 取人：排除钉钉占位档案（name='待同步'）——其无姓名/无项目/无考勤基数，永不出工资行，
        // 出现在任何核算提示里都是噪音。单独统计数量，循环结束后聚合为一条 info 提示（不静默降级，规则#8）。
        $catStaff = $staffQ->get()->filter(fn ($p) => ($catMap[$p->legacy_id] ?? 'staff') === $category);
        $placeholderCount = $catStaff->filter(fn ($p) => trim((string)$p->name) === '待同步')->count();
        $staff = $catStaff->reject(fn ($p) => trim((string)$p->name) === '待同步');
        // 同名档案治理（2026-11-11）：仅按「项目+姓名」分组；脏档案（离职但无离职日期）自动剔除，
        // 其余同名组合只出名单不自动处理。详见 resolveDuplicateStaffNames()。
        [$staff, $dupWarnings] = $this->resolveDuplicateStaffNames($staff);

        // 预取累计预扣个税所需的历史核算结果（避免逐员工 N+1 查询）。
        // 下界随起算口径变化：prev_dec 需把「上年12月」纳入（次月发薪 → 该行属本纳税年度），
        // 逐人再按各自 startMonth 过滤，故这里取一个覆盖全部人员的统一下界即可。
        $historyFloor = $this->rules->str('tax.cum_start', 'jan') === 'prev_dec'
            ? ((int)substr($ym, 0, 4) - 1) . '-12'
            : substr($ym, 0, 4) . '-01';
        // 季度/半年度绩效回溯窗口：起算月可能晚于季初（1 月算上年 Q4、7 月算上半年），
        // 预取下界再前移 5 个月，让 accumulatePeriodPerf 全部命中内存，消除逐人回退查库。
        // 个税累计仍按各人 startMonth 逐行过滤，多取的历史行不计入。
        $historyFloor = date('Y-m', strtotime($historyFloor . '-01 -5 month'));
        $historyByStaff = collect();
        if (!$staff->isEmpty()) {
            $historyByStaff = DB::table('payroll_results')
                ->where('year_month', '>=', $historyFloor)
                ->where('year_month', '<', $ym)
                ->whereIn('staff_legacy_id', $staff->pluck('legacy_id')->all())
                ->get()->groupBy('staff_legacy_id');
        }

        // 季度绩效法人员需读「本月已存工资行」里弹窗录入的系数：一次性预取，避免逐人查库（N+1）
        $this->rowCoefPrefetch = [];
        if (!$staff->isEmpty()) {
            $rows = DB::table('payroll_results')
                ->where('year_month', $ym)
                ->where('archived', false)
                ->whereIn('staff_legacy_id', $staff->pluck('legacy_id')->all())
                ->get(['staff_legacy_id', 'row_data']);
            foreach ($rows as $r) {
                $rd = $this->jsonValue($r->row_data) ?: [];
                $this->rowCoefPrefetch[$r->staff_legacy_id . '|' . $ym] =
                    (isset($rd['coef']) && is_numeric($rd['coef'])) ? (float) $rd['coef'] : null;
            }
        }

        // 安全护栏：该月没有任何可用考勤就别动已有结果（防止 recalc 把有结果无考勤的历史清空）
        if ($category === 'staff') {
            $anyAttendance = false;
            foreach ($projects as $p) { if (isset($attBlocks[$p])) { $anyAttendance = true; break; } }
            if (!$anyAttendance) return ['count' => 0, 'skipped' => ['no_attendance'], 'preserved_archived' => 0, 'missing' => [], 'warnings' => $dupWarnings];
        } elseif ($isHq) {
            // 总部人员考勤统一取总部载体项目考勤块（总部考勤表单独上传）
            if (!isset($attBlocks[self::HQ_PROJECT])) return ['count' => 0, 'skipped' => ['no_attendance'], 'preserved_archived' => 0, 'missing' => [], 'warnings' => $dupWarnings];
        } elseif ($attBlocks->isEmpty()) {
            return ['count' => 0, 'skipped' => ['no_attendance'], 'preserved_archived' => 0, 'missing' => [], 'warnings' => $dupWarnings];
        }

        $rows = []; $missing = []; $warnings = $dupWarnings;
        $monthEnd = date('Y-m-t', strtotime($ym . '-01'));
        $preHireSkipped = []; $noHireDate = [];
        foreach ($staff as $person) {
            // 入职日拦截（2026-11-13）：入职日晚于核算月月末 → 当月不生成工资行；
            // 入职日恰在月内或月末仍照常出行（按天折算属另一决策，本次不做）。
            // 入职日为空保持原行为（照常出行），但汇总进 info 提示以便业务补录。
            $hire = trim((string) ($person->hire_date ?? ''));
            if (self::hiredAfterMonth($hire, $ym)) {
                $missing[] = [
                    'name' => $person->name, 'project' => $person->project_name,
                    'reason' => "入职日期 {$hire} 晚于本月月末 {$monthEnd}，未生成工资行（按入职日拦截，非考勤缺失）",
                    'level' => 'info',
                ];
                $preHireSkipped[] = ['name' => $person->name, 'project' => $person->project_name, 'hire_date' => $hire];
                continue;
            }
            $block   = $attBlocks[$isHq ? self::HQ_PROJECT : $person->project_name] ?? null;
            $attRows = $block ? ($this->jsonValue($block->rows) ?: []) : [];
            $att = $this->findAttRow($attRows, $person);
            if (!$att) {
                // 口径A（2026-10-19）：核算月初之前已离职的人员不进「考勤缺人」info 清单。
                // 离职人员行保留（deleted=false），不过滤会让所有历史离职人员每月重复出现在核算提示里；
                // 当月内离职（含月初当天，resign_date >= 月初）或无离职日期者仍提示，
                // 防止吞掉「当月离职却无考勤」的真实异常。
                if (!empty($person->resign_date)
                    && substr((string)$person->resign_date, 0, 10) < $ym . '-01') {
                    continue;
                }
                // 考勤缺人不再静默跳过：汇总进 missing（info），由调用方透传前端提示
                $isResigned = trim((string)$person->status) === '离职';
                $reason = $isResigned
                    ? (empty($person->resign_date)
                        ? '离职人员，档案缺离职日期，本月无考勤记录（已跳过）；请补录离职日期'
                        : '离职人员，本月无考勤记录（已跳过）')
                    : '考勤表中无此人的记录（已跳过）';
                $missing[] = [
                    'name' => $person->name, 'project' => $person->project_name,
                    'reason' => $reason,
                    'level' => 'info',
                ];
                continue;
            }
            // 数据缺失护栏（适用所有人员）：薪资基数固定月薪/基本工资均为 0 且当月有实际出勤
            // → 不得静默出 0 工资行：跳过本行并进 missing danger 清单，提示补录/同步钉钉花名册后重算。
            // 有考勤行但实际出勤为 0（整月公休等）不在此列，正常核算出行。
            $actual = self::actualAttendance($att, $symbols);
            if (self::hasMissingBase($person) && $actual > 0) {
                $isResigned = trim((string)$person->status) === '离职';
                $missing[] = [
                    'name' => $person->name, 'project' => $person->project_name,
                    'reason' => $isResigned
                        ? "离职人员本月有出勤{$actual}天但固定月薪/基本工资均为0，未生成工资行；请补录钉钉花名册薪资并同步后重算"
                        : '薪资数据缺失（固定月薪/基本工资均为0），未生成工资行；请检查钉钉花名册同步后重算',
                    'level' => 'danger',
                ];
                continue;
            }
            $row = $this->computeRow($person, $att, $symbols, $ym, $historyByStaff[$person->legacy_id] ?? collect(), $category);
            // 薪资历史分段为 0 的静默归零护栏：档案已有薪酬但本月生效的分段仍是 0（典型为
            // 「入职定薪 0 基线 + 钉钉调薪按同步当月 1 号生效」），会让基本工资/绩效算出 0。
            if ($actual > 0 && $this->salarySegmentsAllZero($person, $ym)) {
                \Illuminate\Support\Facades\Log::warning('payroll.calc.salary_segment_zero', [
                    'ym' => $ym, 'project' => $person->project_name, 'name' => $person->name,
                    'fixed_monthly' => $person->fixed_monthly, 'base_salary' => $person->base_salary,
                ]);
                $warnings[] = [
                    'name' => $person->name, 'project' => $person->project_name,
                    'reason' => '本月薪资生效分段为0（档案已有薪酬，但本月取到的薪资历史段仍是0，常见于钉钉调薪按同步当月生效），基本工资/绩效已按0计算；请补录本月生效的薪资或调整生效日后重算',
                    'level' => 'danger',
                ];
            }
            // 行级 warnings（Task 2）：实发负值被 0 下限保护（info）、合法 0 实发（info）与绩效配置缺失（danger）。
            // 行照常生成落库（只有 Task 1 基数缺失才跳过）；顺序：先 net info 再 perf danger。
            $floored = $this->netFloored[(int) ($row['staff_id'] ?? 0)] ?? null;
            if ($floored !== null) {
                $warnings[] = [
                    'name' => $row['name'], 'project' => $row['project'],
                    'reason' => '原实发 ' . $floored . ' 元（出勤' . $row['act_att'] . '天，应发不足以覆盖社保/个税/扣款），已按 0 处理；如需向员工补扣请人工微调后重算',
                    'level' => 'info',
                ];
            } elseif ((float)($row['net'] ?? 0) <= 0.0) {
                $warnings[] = [
                    'name' => $row['name'], 'project' => $row['project'],
                    'reason' => '实发' . $row['net'] . '元（出勤' . $row['act_att'] . '天），请确认是否为产假/停薪等合法情形',
                    'level' => 'info',
                ];
            }
            $code = self::perfErrorCode($row);
            if ($code !== null) {
                $warnings[] = [
                    'name' => $row['name'], 'project' => $row['project'],
                    'reason' => '绩效工资未计入：' . (self::PERF_ERROR_CN[$code] ?? $code) . '，请补录后重算',
                    'level' => 'danger',
                ];
            } elseif ($this->rules->flag('performance.enabled', true)
                && empty($row['perf_detail']) && empty($row['perf_quarter']) && empty($row['perf_req'])
                && (!array_key_exists('coef', $att) || $att['coef'] === null || $att['coef'] === '')
                && (float)($row['perf_pay_ref'] ?? 0) > 0) {
                // 月度绩效系数未录入（2026-12-25）：仍按 0 计、不阻断核算与归档，
                // 但必须提示——系数留空与"有意为 0"外观相同，无提示则漏填无人察觉。
                $warnings[] = [
                    'name' => $row['name'], 'project' => $row['project'],
                    'reason' => '本月绩效系数未录入（考勤表「绩效系数」列为空），绩效工资已按 0 计算；如非有意请补录后重算',
                    'level' => 'info',
                ];
            }
            // 符号失配不再静默：当前符号库识别不了的字符会被跳过，导致出勤少算 → 工资错误
            $unknown = self::unknownSymbols($att['days'] ?? [], $symbols);
            if ($unknown) {
                $detail = [];
                foreach ($unknown as $day => $symbol) {
                    $detail[] = "{$ym}-" . str_pad((string)$day, 2, '0', STR_PAD_LEFT) . "「{$symbol}」";
                }
                \Illuminate\Support\Facades\Log::warning('payroll.symbol_unknown', [
                    'ym' => $ym, 'project' => $person->project_name, 'name' => $person->name, 'symbols' => $detail,
                ]);
                $warnings[] = [
                    'name' => $person->name, 'project' => $person->project_name,
                    'reason' => '考勤符号无法识别（已按缺失处理，可能少算出勤）：' . implode('、', array_slice($detail, 0, 8))
                        . (count($detail) > 8 ? ' 等' . count($detail) . ' 处' : '') . '；请在符号库补录或重传考勤',
                    'level' => 'danger',
                ];
            }
            $rows[] = $row;
            // 历史存量应出勤为 0：兜底保留，但必须让核算结果可见，不能静默按日历天数发钱
            if ((float) ($row['req_att'] ?? 0) <= 0 && (float) ($row['act_att'] ?? 0) > 0) {
                \Illuminate\Support\Facades\Log::warning('payroll.calc.req_att_fallback', [
                    'ym' => $ym, 'project' => $person->project_name, 'name' => $person->name,
                    'act_att' => $row['act_att'], 'denom' => $row['req_att'] <= 0 ? 'calendar_days' : $row['req_att'],
                ]);
                $warnings[] = [
                    'name' => $person->name, 'project' => $person->project_name,
                    'reason' => '本月应出勤缺失（存值为0），已按当月日历天数计算基本工资，请核对考勤表',
                    'level' => 'warning',
                ];
            }
            if ($hire === '') $noHireDate[] = $person->name;
        }

        // 入职日拦截清单：result.missing 已逐人透传；再落一条日志便于预检/审计（不写业务表）
        if ($preHireSkipped) {
            \Illuminate\Support\Facades\Log::info('payroll.skip_before_hire', [
                'ym' => $ym, 'category' => $category, 'count' => count($preHireSkipped), 'people' => $preHireSkipped,
            ]);
        }
        if ($noHireDate) {
            $missing[] = [
                'name' => '入职日期缺失汇总',
                'project' => '',
                'reason' => '花名册缺入职日期 ' . count($noHireDate) . ' 人（'
                    . implode('、', array_slice($noHireDate, 0, 8)) . (count($noHireDate) > 8 ? ' 等' : '')
                    . '），已按现有口径照常核算；请补录入职日期',
                'level' => 'info',
            ];
        }

        // 占位档案聚合提示（不静默，规则#8）：多为钉钉已注销/被删账号，建议清理
        if ($placeholderCount > 0) {
            $missing[] = [
                'name' => '占位档案汇总',
                'project' => '',
                'reason' => "钉钉占位档案 {$placeholderCount} 条（姓名为「待同步」、未同步到真实姓名），未参与核算；多为已注销/被删账号，建议核对后清理",
                'level' => 'info',
            ];
        }

        if (!$rows) return ['count' => 0, 'skipped' => ['no_matching_staff'], 'preserved_archived' => 0, 'missing' => $missing, 'warnings' => $warnings];

        // 统一按 项目→部门→岗位→姓名 排序后落库，列表与导出顺序一致
        $rows = self::orderRows($rows);
        $rulesHash = $this->rulesHash();
        $staffIds = $staff->pluck('legacy_id')->all();
        $removed  = []; // 本次重算被移除工资行的人（调项目/离职/无考勤），返回给前端提示防漏发

        $preserved = $this->withCalcLock($ym, function () use ($ym, $projects, $rows, $category, $isManager, $isCase, $isHq, $rulesHash, $staffIds, &$removed) {
            return DB::transaction(function () use ($ym, $projects, $rows, $category, $isManager, $isCase, $isHq, $rulesHash, $staffIds, &$removed) {
                $delQ = DB::table('payroll_results')->where('year_month', $ym);
                if ($category === 'staff') {
                    // 仅项目表行；管理人员行/案场人员行/总部行不受项目核算影响
                    $delQ->whereIn('project_name', $projects)
                        ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false);
                } elseif ($isManager) {
                    $delQ->where('is_manager_row', true)->where('is_hq_row', false);
                } elseif ($isCase) {
                    $delQ->where('is_case_row', true);
                } else {
                    $delQ->where('is_hq_row', true);
                }

                // 调项目残留清理：本次要核算的人，在同月其他项目下还留着旧工资行。
                // 不清理则插入时撞 (year_month, staff_legacy_id) 唯一键，整批 500。
                // 已归档残留绝不动：抛出中文业务错误，提示先解锁原项目归档。
                if ($category === 'staff' && $staffIds) {
                    $residual = DB::table('payroll_results')->where('year_month', $ym)
                        ->where('is_manager_row', false)->where('is_case_row', false)->where('is_hq_row', false)
                        ->whereIn('staff_legacy_id', $staffIds)
                        ->whereNotIn('project_name', $projects)->get();
                    $lockedResidual = $residual->where('archived', true);
                    if ($lockedResidual->isNotEmpty()) {
                        $names = $lockedResidual->map(fn ($r) => (($this->jsonValue($r->row_data)['name'] ?? $r->staff_legacy_id)
                            . '（原项目 ' . $r->project_name . '）'))->implode('、');
                        throw new RuntimeException('以下人员已调入本次核算项目，但其原项目工资已归档锁定：'
                            . $names . '。请先解锁原项目归档后再核算。');
                    }
                    if ($residual->isNotEmpty()) {
                        DB::table('payroll_results')->whereIn('id', $residual->pluck('id'))->delete();
                    }
                }

                // 记录本次将删除的行，供"工资行被移除人员"提示（调项目后重算原项目会丢行，不提示易漏发）
                $beforeRows = (clone $delQ)->get(['staff_legacy_id', 'project_name', 'row_data', 'archived']);

                // 归档保全：先快照归档行；重算后未被重新核算的人原样回插，归档标记不再静默丢失
                $archivedRows = (clone $delQ)->where('archived', true)->get();
                $archivedIds  = $archivedRows->pluck('staff_legacy_id')->all();

                $delQ->delete();

                $records = []; $insertedIds = [];
                foreach ($rows as $row) {
                    $records[] = [
                        'year_month' => $ym, 'staff_legacy_id' => $row['staff_id'],
                        'project_name' => $row['project'], 'row_data' => json_encode($row, JSON_UNESCAPED_UNICODE),
                        'rules_hash' => $rulesHash,
                        'archived' => false, 'is_manager_row' => (int)$isManager, 'is_case_row' => (int)$isCase, 'is_hq_row' => (int)$isHq,
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                    $insertedIds[] = $row['staff_id'];
                }
                // chunk 批量插入，避免逐行 insert 的开销
                foreach (array_chunk($records, 100) as $chunk) {
                    DB::table('payroll_results')->insert($chunk);
                }

                // 未被本次重插的归档行原样回插（保留原 id/归档标记/历史数据）
                $restored = 0;
                foreach ($archivedRows as $ar) {
                    if (!in_array($ar->staff_legacy_id, $insertedIds, true)) {
                        DB::table('payroll_results')->insert((array)$ar);
                        $restored++;
                    }
                }

                // 重新核算过的归档人员：重插行恢复归档标记（唯一键 ym+staff_id 冲突，只能事后恢复）
                // 仅标记本次重插的人；原样回插者本身已带 archived=true，不得重复计数/更新
                $preserved = $restored;
                $reMarkIds = array_values(array_intersect($archivedIds, $insertedIds));
                if ($reMarkIds) {
                    $preserved += (clone $delQ)->whereIn('staff_legacy_id', $reMarkIds)
                        ->update(['archived' => true, 'updated_at' => now()]);
                }
                // 被移除 = 删除前有行、本次未重新插入、且不是被归档回插的人
                $restoredIds = [];
                foreach ($archivedRows as $ar) {
                    if (!in_array($ar->staff_legacy_id, $insertedIds, true)) $restoredIds[] = $ar->staff_legacy_id;
                }
                foreach ($beforeRows as $b) {
                    if (in_array($b->staff_legacy_id, $insertedIds, true)) continue;
                    if (in_array($b->staff_legacy_id, $restoredIds, true)) continue;
                    $removed[] = [
                        'name' => (string) (($this->jsonValue($b->row_data)['name'] ?? '') ?: $b->staff_legacy_id),
                        'project' => (string) $b->project_name,
                    ];
                }
                return $preserved;
            });
        });

        return ['count' => count($rows), 'skipped' => [], 'preserved_archived' => $preserved, 'missing' => $missing, 'warnings' => $warnings, 'removed' => $removed];
    }

    /**
     * 考勤行匹配：上传考勤时已按档案给每行打上 staff_id / dingtalk_userid 标记，
     * 核算时优先按 dingtalk_userid → staff_id 匹配（同名安全），最后回退姓名（兼容旧数据）。
     *
     * 姓名兜底约束（2026-11-11）：若行上的明确标记指向另一条「在岗」档案，则不允许当前档案
     * 借用该行——否则同项目同名两条在岗档案会重复出行。无标记的旧考勤数据仍可按姓名兜底。
     */
    private function findAttRow(array $attRows, object $person): ?array
    {
        $duid = trim((string)($person->dingtalk_userid ?? ''));
        if ($duid !== '') {
            foreach ($attRows as $row) {
                if (trim((string)($row['dingtalk_userid'] ?? '')) === $duid) return $row;
            }
        }
        foreach ($attRows as $row) {
            if ((int)($row['staff_id'] ?? 0) === (int)$person->legacy_id) return $row;
        }
        $row = $attRows[$person->name] ?? null;
        if ($row === null) return null;

        $markerId = (int)($row['staff_id'] ?? 0);
        $markerDuid = trim((string)($row['dingtalk_userid'] ?? ''));
        $hasMarker = $markerId > 0 || $markerDuid !== '';
        $pointsToSelf = ($markerId > 0 && $markerId === (int)$person->legacy_id)
            || ($markerDuid !== '' && $markerDuid === $duid);
        if ($hasMarker && !$pointsToSelf) {
            $ownerActive = DB::table('payroll_staff')->where('deleted', false)
                ->where('status', '<>', '离职')
                ->where(function ($q) use ($markerId, $markerDuid) {
                    if ($markerId > 0) $q->where('legacy_id', $markerId);
                    if ($markerDuid !== '') {
                        $markerId > 0 ? $q->orWhere('dingtalk_userid', $markerDuid) : $q->where('dingtalk_userid', $markerDuid);
                    }
                })->exists();
            if ($ownerActive) return null;
        }
        return $row;
    }

    /**
     * 同项目同名档案治理（2026-11-11，用户口径）：
     *  - 只按「项目 + 姓名」分组，跨项目同名绝不合并（如孙涛 425 罗庄 / 511 日照 各算各的）；
     *  - 组内恰有 1 条「status=离职 且 resign_date 为空」的脏档案，且存在在岗档案时：
     *    本次核算剔除该脏档案并返回 info 提示；不阻断整月，也不影响正常离职人员；
     *  - 其余同名组合（两个在岗 / 两个都有离职日期 / 多条脏档案）不自动处理，
     *    返回 danger 名单供 HR 到人员档案合并，避免工资重复出行；
     *  - 单档案人员（含当月离职、按日分段者）不会命中任何规则。
     *
     * @return array{0:\Illuminate\Support\Collection,1:array<int,array{name:string,project:string,reason:string,level:string}>}
     */
    private function resolveDuplicateStaffNames($staff): array
    {
        $warnings = [];
        $drop = [];
        foreach ($staff->groupBy(fn ($p) => (string)$p->project_name . "\x1F" . trim((string)$p->name)) as $group) {
            if ($group->count() < 2) continue;
            $name = trim((string)$group->first()->name);
            if ($name === '' || $name === '待同步') continue;
            $project = (string)($group->first()->project_name ?? '');
            $dirty = $group->filter(fn ($p) => trim((string)$p->status) === '离职' && empty($p->resign_date));
            $active = $group->filter(fn ($p) => trim((string)$p->status) !== '离职');

            if ($dirty->count() === 1 && $active->count() >= 1) {
                $bad = $dirty->first();
                $drop[] = (int)$bad->legacy_id;
                $warnings[] = [
                    'name' => $name, 'project' => $project,
                    'reason' => '同项目同名档案：已自动剔除「状态离职但未填离职日期」的档案（工号 ' . $bad->legacy_id
                        . '），在岗档案照常核算；请到人员档案合并或补录离职日期',
                    'level' => 'info',
                ];
                continue;
            }

            $ids = $group->map(fn ($p) => $p->legacy_id . '(' . ($p->status ?: '未知')
                . (empty($p->resign_date) ? '' : ',' . substr((string)$p->resign_date, 0, 10)) . ')')->implode('、');
            $warnings[] = [
                'name' => $name, 'project' => $project,
                'reason' => '同项目存在 ' . $group->count() . ' 条同名档案（' . $ids
                    . '），本次未自动处理，请到人员档案核实并合并，避免工资重复出行',
                'level' => 'danger',
            ];
        }
        if ($drop) {
            $staff = $staff->reject(fn ($p) => in_array((int)$p->legacy_id, $drop, true))->values();
        }
        return [$staff, $warnings];
    }

    /**
     * 薪资基数缺失判定：固定月薪与基本工资均为 0（松散比较，null/''/0 均视为 0）。
     * 仅缺一项（如固定月薪有值、基本工资为 0）不算缺失，正常核算。
     */
    public static function hasMissingBase(object $person): bool
    {
        return (float)$person->fixed_monthly == 0.0 && (float)$person->base_salary == 0.0;
    }

    /**
     * 入职日是否晚于核算月月末（用于「未入职不出当月工资行」）。
     * 入职日为空/缺失返回 false（保持原行为，不拦截）；当日入职或月末入职返回 false。
     */
    public static function hiredAfterMonth(?string $hireDate, string $ym): bool
    {
        $hire = trim((string)$hireDate);
        if ($hire === '') return false;
        return substr($hire, 0, 10) > date('Y-m-t', strtotime($ym . '-01'));
    }

    /**
     * 实际出勤天数：只认"字段缺失（null/未提供）"才回退按符号统计；
     * 存值为 0 就是 0，不再用 <=0 判定，避免把真实 0 天重新数成有出勤。
     */
    public static function actualAttendance(array $att, array $symbols): float
    {
        $fallback = (float)self::attendanceStats($att['days'] ?? [], $symbols)['attend'];
        return (float)self::storedOrFallback($att, 'act_attend', $fallback);
    }

    /**
     * 存值锚定统一判定：字段缺失（不存在或 null）才回退 $fallback；
     * 显式存 0（或空串）一律按 0 处理。核算、导出、页面必须共用本函数，禁止各写一套。
     */
    public static function storedOrFallback(array $row, string $key, mixed $fallback = 0): mixed
    {
        if (!array_key_exists($key, $row) || $row[$key] === null) {
            return $fallback;
        }
        return $row[$key];
    }

    /**
     * 考勤统计（存值锚定）：每个统计项优先读上传时落库的存值，只有存值缺失（null/未提供）才数格子。
     * 核算、导出、考勤页统一调用本方法，禁止各写一套，否则同一张考勤表会出现三套数字。
     */
    public static function storedStats(array $att, array $symbols): array
    {
        $stats = self::attendanceStats($att['days'] ?? [], $symbols);
        foreach (self::STAT_FIELDS as $key => $statKey) {
            $stats[$statKey] = (float) self::storedOrFallback($att, $key, $stats[$statKey]);
        }
        return $stats;
    }

    /**
     * 考勤块人员行序：上传时按 Excel 行序写入 data.order。
     * MySQL JSON 类型会重排对象键，rows 自身的键序不可靠，必须靠该数组还原上传行序；
     * 旧数据没有 data.order 时退回 rows 现有键序（并在末尾补上任何遗漏的姓名）。
     *
     * @param object|null $record payroll_attendance 行（含 rows/data 字段）
     * @param array $rows 已解析的 rows（姓名 => 考勤）
     * @return string[]
     */
    public static function attendanceOrder($record, array $rows): array
    {
        $data = is_object($record) ? ($record->data ?? null) : null;
        if (is_string($data)) $data = json_decode($data, true) ?: [];
        if (!is_array($data)) $data = [];
        $order = [];
        foreach ((array) ($data['order'] ?? []) as $name) {
            $name = (string) $name;
            if ($name !== '' && isset($rows[$name]) && !in_array($name, $order, true)) $order[] = $name;
        }
        foreach (array_keys($rows) as $name) {
            if (!in_array($name, $order, true)) $order[] = (string) $name;
        }
        return $order;
    }

    /**
     * 把整月存值按权重分摊到各薪资段：
     *  - 权重之和 > 0 时按权重比例分摊（每段 <= 存值）；
     *  - 权重全为 0 时退回按日历天数分摊（保证各段之和仍等于存值）；
     *  - 余数落在最后一个有权重的段上，确保各段之和严格等于 $total（不虚高、不丢天）。
     *
     * @param float $total          整月存值（出勤天数 / 病假天数 / 旷工天数等）
     * @param array $weights        各段"按符号数出来"的权重
     * @param array $fallbackWeights 权重全 0 时的备用权重（各段日历天数）
     */
    private static function allocateAnchored(float $total, array $weights, array $fallbackWeights): array
    {
        $n = count($weights);
        $out = array_fill(0, $n, 0.0);
        if ($n === 0) return $out;
        $w = array_map(fn ($v) => max(0.0, (float) $v), array_values($weights));
        $sum = array_sum($w);
        if ($sum <= 0) {
            $w = array_map(fn ($v) => max(0.0, (float) $v), array_values($fallbackWeights));
            $sum = array_sum($w);
        }
        if ($sum <= 0) {
            $w = array_fill(0, $n, 1.0);
            $sum = (float) $n;
        }
        $lastIdx = null;
        foreach ($w as $i => $v) { if ($v > 0) $lastIdx = $i; }
        $acc = 0.0;
        foreach ($w as $i => $v) {
            if ($i === $lastIdx) {
                $out[$i] = $total - $acc;
            } elseif ($v > 0) {
                $out[$i] = $total * $v / $sum;
                $acc += $out[$i];
            }
        }
        return $out;
    }

    /**
     * 考勤中无法被当前符号库识别的字符：返回 [日 => 字符]，供核算告警与考勤页提示共用。
     */
    public static function unknownSymbols(array $days, array $symbols): array
    {
        $out = [];
        foreach ($days as $idx => $symbol) {
            $symbol = trim((string) $symbol);
            if ($symbol === '') continue;
            if (!self::daySymbol($symbol, $symbols)) $out[$idx + 1] = $symbol;
        }
        return $out;
    }

    /**
     * 符号属性变更影响面：比较新旧符号库的 in_actual / in_required / value，
     * 找出仍未归档月份中使用了这些符号的人数，供保存符号库前二次确认。
     * 已归档月份工资已冻结，不列入影响面。
     *
     * @return array{symbols: string[], months: array<string,int>, people: int}
     */
    public static function symbolImpact(array $oldItems, array $newItems): array
    {
        $old = [];
        foreach ($oldItems as $it) {
            if (!is_array($it)) continue;
            $s = trim((string) ($it['symbol'] ?? ''));
            if ($s === '') continue;
            $old[$s] = [
                'in_actual' => !empty($it['in_actual']),
                'in_required' => !empty($it['in_required']),
                'value' => (float) ($it['value'] ?? 1),
            ];
        }
        $changed = [];
        foreach ($newItems as $it) {
            if (!is_array($it)) continue;
            $s = trim((string) ($it['symbol'] ?? ''));
            if ($s === '' || !isset($old[$s])) continue;
            $new = [
                'in_actual' => !empty($it['in_actual']),
                'in_required' => !empty($it['in_required']),
                'value' => (float) ($it['value'] ?? 1),
            ];
            if ($old[$s]['in_actual'] !== $new['in_actual']
                || $old[$s]['in_required'] !== $new['in_required']
                || abs($old[$s]['value'] - $new['value']) > 0.0001) {
                $changed[$s] = true;
            }
        }
        if (!$changed) return ['symbols' => [], 'months' => [], 'people' => 0];

        $hasUnarchived = DB::table('payroll_results')->where('archived', false)
            ->distinct()->pluck('year_month')->flip()->all();
        $hasAny = DB::table('payroll_results')->distinct()->pluck('year_month')->flip()->all();

        $newMap = [];
        foreach ($newItems as $it) {
            if (is_array($it) && isset($it['symbol'])) $newMap[trim((string) $it['symbol'])] = $it;
        }
        $months = [];
        $names = [];
        $blocks = DB::table('payroll_attendance')->orderBy('year_month')->get(['year_month', 'rows']);
        foreach ($blocks as $block) {
            $ym = (string) $block->year_month;
            // 有核算结果且全部已归档 → 该月金额已冻结，不计入影响面
            if (isset($hasAny[$ym]) && !isset($hasUnarchived[$ym])) continue;
            $rows = json_decode((string) $block->rows, true) ?: [];
            foreach ($rows as $name => $att) {
                if (!is_array($att)) continue;
                foreach (($att['days'] ?? []) as $cell) {
                    $cell = trim((string) $cell);
                    if ($cell === '') continue;
                    $hit = isset($changed[$cell]);
                    if (!$hit) {
                        // 按次符号重复填写（如「□□」）按解析出的符号项判断是否属于被改属性的符号
                        $parsed = self::daySymbol($cell, $newMap);
                        if ($parsed) {
                            foreach ($changed as $sym => $_) {
                                if (($newMap[$sym] ?? null) === $parsed[0]) { $hit = true; break; }
                            }
                        }
                    }
                    if (!$hit) continue;
                    $months[$ym] = ($months[$ym] ?? 0) + 1;
                    $names[$ym . '|' . $name] = true;
                    break;
                }
            }
        }
        return ['symbols' => array_keys($changed), 'months' => $months, 'people' => count($names)];
    }

    /**
     * 提取行的绩效错误码：季度绩效法新口径取 perf_quarter.error；否则顶层
     * perf_detail.error 优先，为空再取嵌套 perf_detail.half_year.error；
     * 均无或字段不存在返回 null。
     */
    public static function perfErrorCode(array $rowData): ?string
    {
        // 季度绩效法新口径：错误挂在 perf_quarter.error
        $quarter = $rowData['perf_quarter'] ?? null;
        if (is_array($quarter)) {
            $qe = trim((string)($quarter['error'] ?? ''));
            if ($qe !== '') return $qe;
        }
        $detail = $rowData['perf_detail'] ?? null;
        if (!is_array($detail)) return null;
        $top = trim((string)($detail['error'] ?? ''));
        if ($top !== '') return $top;
        $half = $detail['half_year'] ?? null;
        if (is_array($half)) {
            $h = trim((string)($half['error'] ?? ''));
            if ($h !== '') return $h;
        }
        return null;
    }

    /**
     * 核算写库互斥锁：同一月份同时只允许一个核算任务（MySQL GET_LOCK 命名锁），
     * 防止并发重算交错删插。非 MySQL 后端（如测试用 sqlite 内存库）没有命名锁，直接执行。
     */
    private function withCalcLock(string $ym, callable $fn)
    {
        $name = 'payroll_calc_' . $ym;
        try {
            $lock = DB::selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$name]);
            $ok = $lock !== null && (int)($lock->acquired ?? 0) === 1;
        } catch (\Throwable) {
            $ok = true; // 非 MySQL 后端
        }
        if (!$ok) throw new RuntimeException('本月已有另一核算任务正在进行，请稍后重试');
        try {
            return $fn();
        } finally {
            try { DB::statement('DO RELEASE_LOCK(?)', [$name]); } catch (\Throwable) {}
        }
    }

    /**
     * 规则快照哈希：本次核算使用的 calc_rules + symbols 快照指纹，
     * 落库到 payroll_results.rules_hash，便于事后追溯该月按哪套规则计算。
     */
    private function rulesHash(): string
    {
        $snaps = DB::table('legacy_json_snapshots')
            ->whereIn('file_name', ['calc_rules.json', 'symbols.json'])
            ->pluck('payload', 'file_name');
        return md5(($snaps['calc_rules.json'] ?? '') . '|' . ($snaps['symbols.json'] ?? ''));
    }

    /** 单行完整计算 */
    private function computeRow(object $person, array $att, array $symbols, string $ym, $historyByStaff = null, string $category = 'staff'): array
    {
        // 统计列一律走存值锚定（缺列才数格子）：出勤/病假/旷工/缺卡/迟到早退等口径与导出、页面一致
        $stats = self::storedStats($att, $symbols);

        // 应出勤 h 与 实际出勤 actual：存值锚定（字段缺失才回退，填 0 就是 0）
        $hFallback = ($this->rules->str('base_salary.prorate_base', 'required') === 'calendar')
            ? (float)date('t', strtotime($ym . '-01'))
            : $stats['required'];
        $h = (float)self::storedOrFallback($att, 'req_attend', $hFallback);
        $actual = (float)self::storedOrFallback($att, 'act_attend', $stats['attend']);

        // coef 默认从考勤表读（月度法始终用考勤 coef）；未填写（缺失/null/空串）一律按 0，不做 1.0 兜底
        $coef = array_key_exists('coef', $att) && $att['coef'] !== null && $att['coef'] !== ''
            ? (float)$att['coef'] : 0.0;

        // 分母：正常情况下等于应出勤存值；存值为 0（异常/手填 0）时只对"除法"兜底，
        // 展示与落库的 req_att 仍保留存值 0，避免除以 1 把金额放大到整月基数×出勤倍数。
        $denom = $h;
        if ($denom <= 0) $denom = $actual > 0 ? (float)date('t', strtotime($ym . '-01')) : 1.0;

        // 分段（可关闭 segment_by_date）
        $segments = $this->salarySegments($person, $ym);
        if (!$this->rules->flag('base_salary.segment_by_date', true)) {
            $segments = [[
                'from' => 1,
                'to' => (int)date('t', strtotime($ym . '-01')),
                'fixed' => (float)$person->fixed_monthly,
                'base' => (float)$person->base_salary,
                'probation' => $this->isProbationAllMonth($person, $ym),
            ]];
        }

        $segmentAttend = array_fill(0, count($segments), 0.0);
        $segmentSick   = array_fill(0, count($segments), 0.0);
        $segmentAbsent = array_fill(0, count($segments), 0.0);
        $segmentDays   = [];
        foreach ($segments as $i => $seg) {
            $segmentDays[$i] = (float)($seg['to'] - $seg['from'] + 1);
        }
        foreach (($att['days'] ?? []) as $dayIndex => $symbol) {
            $day = $dayIndex + 1;
            $parsed = self::daySymbol((string)$symbol, $symbols);
            $item = $parsed ? $parsed[0] : null;
            foreach ($segments as $i => $seg) {
                if ($day >= $seg['from'] && $day <= $seg['to']) {
                    if (!empty($item['in_actual'])) $segmentAttend[$i] += (float)($item['value'] ?? 1);
                    if (($item['category'] ?? '') === '病假') $segmentSick[$i]++;
                    if (($item['category'] ?? '') === '旷工') $segmentAbsent[$i]++;
                    break;
                }
            }
        }

        // 段出勤锚定整月存值：各段 = 存值 × (本段格子计薪出勤 / 全月格子计薪出勤)，
        // 余数落在最后一段，保证各段之和严格等于整月存值且不虚高。
        // 非转正人员只有一段，等于直接用存值；存值为 0 时各段均为 0（不再被格子数反推成满勤）。
        // 病假/旷工同样锚定统计列存值，只按格子占比切段。
        $anchoredAttend = self::allocateAnchored($actual, $segmentAttend, $segmentDays);
        // 满勤基准：把"应出勤"按同一分段权重分摊，供微调按出勤/系数可恢复地缩放
        $fullTotal = $h > 0 ? $h : ($actual > 0 ? (float)date('t', strtotime($ym . '-01')) : 0.0);
        $anchoredFull = self::allocateAnchored($fullTotal, $segmentAttend, $segmentDays);
        $anchoredSick   = self::allocateAnchored((float)$stats['sick'], $segmentSick, $segmentDays);
        $anchoredAbsent = self::allocateAnchored((float)$stats['absent'], $segmentAbsent, $segmentDays);

        // 病假参数
        $sickEnabled = $this->rules->flag('sick_pay.enabled', true);
        $factorA     = $this->rules->num('sick_pay.params.factor_a', 0.7);
        $factorB     = $this->rules->num('sick_pay.params.factor_b', 0.6);
        $sickBase    = $this->rules->str('sick_pay.params.sick_base', 'base'); // base | fixed

        // 绩效参数
        $perfEnabled = $this->rules->flag('performance.enabled', true);
        $perfSkipProbation = $this->rules->flag('performance.probation_excluded', true);

        // 旷工扣款
        $absentEnabled = $this->rules->flag('deduction_rules.absent.enabled', true);
        $absentMult    = $this->rules->num('deduction_rules.absent.multiplier', 2);

        $basePay = 0.0; $perfPay = 0.0; $sickPay = 0.0; $absentFine = 0.0;
        $baseFull = 0.0; $perfFull = 0.0;
        foreach ($segments as $i => $seg) {
            $segDays = $anchoredAttend[$i];
            $basePay += $seg['base'] * $segDays / $denom;
            // 满勤基准：按应出勤分摊后的满勤段天数计算，不受当月实际出勤影响；
            // 供微调按出勤/系数可恢复地缩放（单段满勤时等于 seg.base，不因日历天数与应出勤差异被放大）
            $baseFull += $seg['base'] * $anchoredFull[$i] / $denom;

            if ($perfEnabled && !($perfSkipProbation && !empty($seg['probation']))) {
                $perfPay += max(0, $seg['fixed'] - $seg['base']) * $coef * $segDays / $denom;
                $perfFull += max(0, $seg['fixed'] - $seg['base']) * $anchoredFull[$i] / $denom;
            }
            if ($sickEnabled) {
                $sickSegBase = $sickBase === 'fixed' ? $seg['fixed'] : $seg['base'];
                $sickPay += $anchoredSick[$i] * $sickSegBase * $factorA * $factorB / $denom;
            }
            if ($absentEnabled) {
                // 旷工罚款 = Σ(段基本/H×(倍数−1)×段旷工天数)：旷工当日已在出勤扣回 1 倍，
                // 罚款仅按「倍数−1」计，避免多扣一倍（与旧版/设计文档 1:1）。
                $absentFine += $anchoredAbsent[$i] * $seg['base'] * max(0, $absentMult - 1) / $denom;
            }
        }
        // 绩效计薪出勤：仅统计非试用段（试用期不参与绩效计薪，perf_att 显示 0）
        // 段出勤已锚定整月存值，perf_att 合计不会超过整月实际出勤
        $perfAttend = 0.0;
        foreach ($segments as $i => $seg) {
            if ($perfEnabled && !($perfSkipProbation && !empty($seg['probation']))) {
                $perfAttend += $anchoredAttend[$i];
            }
        }
        $perfAttend = round($perfAttend, 2);

        // 季度绩效法（新口径）落库键：perf_req=剔除试用段后的应出勤，
        // perf_base_month=当月满勤基数（max(0,fixed-base)，按薪资段加权、入/离职按在职日历天数折算，
        // 试用段同样剔除；整月试用则为 0）。
        // 仅季度型人员写入，月度/分期兑现人员 row_data 保持原样。
        $perfReq = null;
        $perfBaseMonth = null;
        $perfQuarter = null;

        $basePay = round($basePay, 2);
        $perfPay = round($perfPay, 2);
        $sickPay = round($sickPay, 2);

        // 满勤基准：供"微调"按出勤/系数可恢复地缩放 base_pay、perf_pay。
        // 用整段天数计算，不能反推（系数为 0 时反推会把基准写成 0，之后上调系数无法恢复绩效）。
        $basePayRef = round($baseFull, 2);
        $perfPayRef = round($perfFull, 2);

        // 季度绩效覆盖：管理/总部人员在季度末月按季度累计计算；7月/1月同时发半年度部分（两笔分开）
        $perfDetail = null;
        if (in_array($category, ['manager', 'hq'], true)) {
            $personData = $this->jsonValue($person->data) ?: [];
            $payGrade = trim((string)($personData['pay_grade'] ?? ''));
            $payRule = $this->rules->getPayRule($category, $payGrade);
            if (($payRule['cycle'] ?? 'monthly') === 'quarterly') {
                // quarterly 法：quarter 和 half_year 系数独立录入，继续读 period_coefs 表（与 quarter_grade 法不同）
                $year = (int)substr($ym, 0, 4);
                $month = (int)substr($ym, 5, 2);
                // 档位校验（显式失败，禁止静默按 default 发放）：空 → missing_pay_grade；不在三档 → invalid_pay_grade；未配比例 → missing_pay_rule
                $gradeError = null;
                if ($payGrade === '') {
                    $gradeError = 'missing_pay_grade';
                } elseif (!in_array($payGrade, CalcRules::PAY_GRADES, true)) {
                    $gradeError = 'invalid_pay_grade';
                } elseif (empty($payRule['configured'])) {
                    $gradeError = 'missing_pay_rule';
                }
                if ($this->isQuarterEnd($month)) {
                    // 季度部分：发"刚结束的季度"（4月发Q1、7月发Q2、10月发Q3、1月发上年Q4）
                    [$qKey, $qYms] = $this->quarterPeriod($year, $month);
                    if ($gradeError) {
                        $perfPay = 0.0;
                        $perfDetail = ['error' => $gradeError, 'period' => $qKey, 'pay_grade' => $payGrade];
                    } else {
                        [$qBase, $qMonths] = $this->accumulatePeriodPerf($person, $category, $qYms, $historyByStaff);
                        // quarterly 法：quarter coef 独立录入，继续读 period_coefs
                        $qCoef = $this->periodCoef((int)$person->legacy_id, 'quarterly', $qKey);
                        if ($qCoef === null) {
                            // 缺季度系数：季度部分为 0 并标记（半年度部分有系数仍发）
                            $perfPay = 0.0;
                            $perfDetail = ['error' => 'missing_coef', 'period' => $qKey, 'pay_grade' => $payGrade];
                        } else {
                            $qRatio = $payRule['quarter_ratio'] ?? 0.0;
                            $perfPay = round($qBase * $qCoef * $qRatio, 2);
                            $perfDetail = [
                                'period' => $qKey, 'type' => 'quarterly', 'pay_grade' => $payGrade,
                                'ratio' => $qRatio, 'coef' => $qCoef,
                                'months' => $qMonths,
                            ];
                        }
                    }
                    // 半年度部分（7月发H1、1月发上年H2）
                    if ($this->isHalfYearEnd($month)) {
                        [$hKey, $hYms] = $this->halfYearPeriod($year, $month);
                        if ($gradeError) {
                            $perfDetail['half_year'] = ['error' => $gradeError, 'period' => $hKey, 'pay_grade' => $payGrade];
                        } else {
                            [$hBase, $hMonths] = $this->accumulatePeriodPerf($person, $category, $hYms, $historyByStaff);
                            // quarterly 法：half_year coef 独立录入
                            $hCoef = $this->periodCoef((int)$person->legacy_id, 'half_year', $hKey);
                            if ($hCoef === null) {
                                $perfDetail['half_year'] = ['error' => 'missing_coef', 'period' => $hKey];
                            } else {
                                $hRatio = $payRule['half_year_ratio'] ?? 0.0;
                                $perfPay = round($perfPay + round($hBase * $hCoef * $hRatio, 2), 2);
                                $perfDetail['half_year'] = [
                                    'period' => $hKey, 'ratio' => $hRatio, 'coef' => $hCoef,
                                    'months' => $hMonths,
                                ];
                            }
                        }
                    }
                } else {
                    // 季度中：绩效为 0
                    $perfPay = 0.0;
                }
            } elseif (($payRule['cycle'] ?? '') === 'quarter_grade') {
                // 季度绩效法：季度型（总部三档、管理人员经理级）按季度累计发放，其余档位月度发放
                // 已存工资行里可能有弹窗录入的系数：所有档位都要读，不能只读经理级，
                // 否则专员/主管级永远只能拿到考勤系数（2026-10-21 总部 4 月缺系数事故）
                $coefKey = (int)$person->legacy_id . '|' . $ym;
                if (array_key_exists($coefKey, $this->rowCoefPrefetch)) {
                    // 核算主路径：命中预取（同月同人唯一行），不再逐人查库
                    $rowCoef = $this->rowCoefPrefetch[$coefKey];
                } else {
                    // 微调重算等其他入口未预取：按原逻辑查库
                    $existingRow = DB::table('payroll_results')->where('staff_legacy_id', (int)$person->legacy_id)->where('year_month', $ym)->where('archived', false)->first();
                    $rowCoef = null;
                    if ($existingRow && $existingRow->row_data) {
                        $rd = json_decode((string)$existingRow->row_data, true) ?: [];
                        if (isset($rd['coef']) && is_numeric($rd['coef'])) $rowCoef = (float)$rd['coef'];
                    }
                }
                $year = (int)substr($ym, 0, 4);
                $month = (int)substr($ym, 5, 2);
                $isQuarterMode = ($payRule['mode'] ?? 'monthly') === 'quarter';
                $gradeError = null;
                if ($payGrade === '') {
                    $gradeError = 'missing_pay_grade';
                } elseif (!in_array($payGrade, CalcRules::PAY_GRADES, true)) {
                    $gradeError = 'invalid_pay_grade';
                }
                if ($isQuarterMode) {
                    // 新口径开关 performance.quarter_sum（默认开）：季度绩效 = 季度满勤基数 × 季度出勤率 × 季度系数；
                    // 关闭即回退旧算法（季度系数 × Σ(当月基数 × 当月出勤/应出勤)），用于紧急回滚。
                    $quarterSum = $this->rules->flag('performance.quarter_sum', true);
                    if ($quarterSum) {
                        $perfReq = $this->monthlyPerfReq($att, $symbols, $segments, $h, $perfEnabled, $perfSkipProbation);
                        $perfBaseMonth = $this->monthlyPerfBase($person, $segments, $ym, $perfSkipProbation);
                    }
                    if ($this->isQuarterEnd($month)) {
                        [$qKey, $qYms] = $this->quarterPeriod($year, $month);
                        if ($gradeError) {
                            $perfPay = 0.0;
                            $perfQuarter = ['error' => $gradeError, 'period' => $qKey, 'pay_grade' => $payGrade];
                        } else {
                            // 「是否已录入」以周期系数表为显式凭证：1.00 是合法系数，不能用 coef==1.0 判空；
                            // 未走弹窗双写的历史/导入行仅在 coef≠1.0 时兼容读取
                            $periodCoef = $this->periodCoef((int)$person->legacy_id, 'quarterly', $qKey);
                            $qCoef = $periodCoef ?? (($rowCoef !== null && $rowCoef != 1.0) ? $rowCoef : null);
                            if ($quarterSum) {
                                // 新口径：季内缺考勤/缺工资行的月份直接跳过（不进分子分母）；三月全缺 → 记 0 + info
                                [$qBase, $qAtt, $qReq, $qMonths] = $this->accumulateQuarterPerf($person, $category, $qYms, $historyByStaff);
                                if (!$qMonths) {
                                    $perfPay = 0.0;
                                    \Illuminate\Support\Facades\Log::info('季度绩效：季内无有效月度数据，按 0 计', [
                                        'staff_id' => $person->legacy_id, 'name' => $person->name,
                                        'period' => $qKey, 'ym' => $ym,
                                    ]);
                                    $perfQuarter = [
                                        'period' => $qKey, 'months' => [], 'base' => 0.0,
                                        'att' => 0.0, 'req' => 0.0, 'ratio' => 0.0,
                                        'coef' => $qCoef, 'amount' => 0.0, 'pay_grade' => $payGrade,
                                    ];
                                } elseif ($qCoef === null) {
                                    $perfPay = 0.0;
                                    $perfQuarter = ['error' => 'missing_coef', 'period' => $qKey, 'pay_grade' => $payGrade];
                                } else {
                                    $qRatio = $qReq > 0 ? $qAtt / $qReq : 0.0;
                                    $amount = round($qBase * $qRatio * $qCoef, 2);
                                    $coef = $qCoef;
                                    $perfPay = $amount;
                                    $perfQuarter = [
                                        'period' => $qKey, 'months' => $qMonths,
                                        'base' => $qBase, 'att' => $qAtt, 'req' => $qReq,
                                        'ratio' => round($qRatio, 4), 'coef' => $qCoef, 'amount' => $amount,
                                        'pay_grade' => $payGrade,
                                    ];
                                }
                            } else {
                                // legacy 旧算法（回滚用）
                                [$qBase, $qMonths] = $this->accumulatePeriodPerf($person, $category, $qYms, $historyByStaff);
                                if ($qCoef === null) {
                                    $perfPay = 0.0;
                                    $perfDetail = ['error' => 'missing_coef', 'period' => $qKey, 'pay_grade' => $payGrade];
                                } else {
                                    $coef = $qCoef;
                                    $perfPay = round($qBase * $qCoef, 2);
                                    $perfDetail = [
                                        'period' => $qKey, 'type' => 'quarterly', 'pay_grade' => $payGrade,
                                        'coef' => $qCoef, 'months' => $qMonths,
                                    ];
                                }
                            }
                        }
                    } else {
                        // 季度型·季度中月份：绩效为 0（perf_req/perf_base_month 仍按月落库，供季末读取）
                        $perfPay = 0.0;
                    }
                } elseif ($gradeError && $this->isQuarterEnd($month)) {
                    // 季度绩效法档位异常仅在季度末月挂错（非末月无展示位，当月按常规段发放）
                    $perfPay = 0.0;
                    [$qKey] = $this->quarterPeriod($year, $month);
                    $perfQuarter = ['error' => $gradeError, 'period' => $qKey, 'pay_grade' => $payGrade];
                }
                // 月度型且档位正常：保留常规段 perfPay，无 perf_detail，不查询季度系数
            }
        }

        // 缺卡阶梯
        $missPunchEnabled = $this->rules->flag('deduction_rules.miss_punch.enabled', true);
        $missFirst3 = $this->rules->num('deduction_rules.miss_punch.first_3', 30);
        $missAfter3 = $this->rules->num('deduction_rules.miss_punch.after_3', 50);
        // 缺卡扣款一律以系统设置金额为准（不再叠加考勤表手填的缺卡扣款列）
        $miss = $missPunchEnabled
            ? round(self::missPunchAmount((int)$stats['miss'], $missFirst3, $missAfter3), 2)
            : 0.0;
        $other = round((float)($att['other_deduct'] ?? 0) + $absentFine, 2);

        // 五险一金（个人）：分项先各自四舍五入到分，再合计——
        // 保证 soc_total 与五个落库分项"到分后之和"严格相等（问题1 方案A）
        $pen = round((float)($att['pen'] ?? 0), 2);
        $med = round((float)($att['med'] ?? 0), 2);
        $une = round((float)($att['une'] ?? 0), 2);
        $house = round((float)($att['house'] ?? 0), 2);
        $big = round((float)($att['big'] ?? 0), 2);
        $social = round($pen + $med + $une + $house + $big, 2);

        // 专项附加：读员工表；rules.special_deduction.items 里若有 disabled 则过滤
        $data = $this->jsonValue($person->data) ?: [];
        $specials = collect($data['special_deductions'] ?? []);
        $items = $this->rules->raw('special_deduction.items', null);
        if (is_array($items)) {
            $disabled = [];
            foreach ($items as $it) {
                if (is_array($it) && array_key_exists('enabled', $it) && !$this->rulesFlag($it['enabled'])) {
                    $disabled[] = (string)($it['key'] ?? $it['name'] ?? '');
                }
            }
            if ($disabled) {
                $specials = $specials->reject(fn($x) => in_array((string)($x['type'] ?? $x['key'] ?? $x['name'] ?? ''), $disabled, true));
            }
        }
        // 专项附加：合计直接由六个"到分"分项汇总，保证 spec_total 与分项和严格相等
        $specKeyMap = [
            '租房租金' => 'spec_rent', '住房贷款' => 'spec_loan', '住房贷款利息' => 'spec_loan',
            '子女教育' => 'spec_child', '赡养老人' => 'spec_elder',
            '继续教育' => 'spec_edu', '婴幼儿照护' => 'spec_baby', '婴幼儿' => 'spec_baby',
        ];
        $specBreak = ['spec_rent' => 0.0, 'spec_loan' => 0.0, 'spec_child' => 0.0,
            'spec_elder' => 0.0, 'spec_edu' => 0.0, 'spec_baby' => 0.0];
        foreach ($specials as $item) {
            $itemName = (string)($item['item'] ?? $item['name'] ?? $item['type'] ?? $item['key'] ?? '');
            foreach ($specKeyMap as $kw => $key) {
                if ($itemName !== '' && mb_strpos($itemName, $kw) !== false) {
                    $specBreak[$key] = round($specBreak[$key] + (float)($item['amount'] ?? 0), 2);
                    break;
                }
            }
        }
        $spec = round(array_sum($specBreak), 2);

        // 奖惩整体开关（金额分项一律先到分再进公式/落库，问题1 方案A）
        $rpEnabled = $this->rules->flag('reward_punish.enabled', true);
        $rpFull = $this->rules->flag('reward_punish.full_in_gross', true);
        $reward  = $rpEnabled && $rpFull ? round((float)($att['reward'] ?? 0), 2) : 0.0;
        $welfare = $rpEnabled && $rpFull ? round((float)($att['welfare'] ?? 0), 2) : 0.0;
        // 补发工资：真实现金补发，计入应发→计税→实发（不受 full_in_gross 折算影响）
        $backpay = $rpEnabled ? round((float)($att['backpay'] ?? 0), 2) : 0.0;
        $punish  = $rpEnabled ? round((float)($att['punish'] ?? 0), 2) : 0.0;

        // 餐补 / 其他津贴 mode（full=全额，prorate=按出勤折算且不超过全额，与旧版一致）
        $mealMode  = $this->rules->str('meal_subsidy.mode', 'full');
        $allowMode = $this->rules->str('allowances.mode', 'full');
        $prorate = static fn(float $v, string $mode): float =>
            $mode === 'prorate' && $h > 0 ? min($v, $v * ($actual / $h)) : $v;
        // 折算会产生多位小数：折算后立即四舍五入到分
        $meal      = round($prorate((float)($att['meal_sub'] ?? 0), $mealMode), 2);
        $night     = round($prorate((float)($att['night_sub'] ?? 0), $allowMode), 2);
        $titleSub  = round($prorate((float)($att['title_sub'] ?? 0), $allowMode), 2);
        // 迟到早退自动扣款：按统计次数核算（考勤表仅保留"迟到(次)/早退(次)"统计列，扣款列已移除）
        $lateEarlyEnabled = $this->rules->flag('deduction_rules.late_early.enabled', true);
        $lateEarlyPer = $this->rules->num('deduction_rules.late_early.per_time', 10);
        // 迟到早退扣款一律以系统设置金额为准（不再取考勤表手填扣款列的较大值）
        // 次数夹 0：负数统计同样不能产生"负扣款"
        $lateD = $lateEarlyEnabled
            ? round((max(0.0, (float)($stats['late'] ?? 0)) + max(0.0, (float)($stats['early'] ?? 0))) * $lateEarlyPer, 2)
            : 0.0;
        $uniformD  = round((float)($att['uniform_deduct'] ?? 0), 2);

        // 变量池 → 交给用户公式
        $vars = [
            'base_pay' => $basePay, 'perf_pay' => $perfPay, 'sick_pay' => $sickPay,
            'night' => $night, 'meal' => $meal, 'title_sub' => $titleSub,
            'reward' => $reward, 'backpay' => $backpay, 'welfare' => $welfare,
            'punish' => $punish, 'late_d' => $lateD, 'miss_d' => $miss,
            'other_d' => $other, 'uniform_d' => $uniformD,
            'coef' => $coef, 'req_att' => $h, 'act_att' => $actual,
            'h' => $h, 'actual' => $actual,
        ];
        $__cfVars = $this->rules->raw('custom_fields', []);
        if (is_array($__cfVars)) { foreach ($__cfVars as $__f) { if (empty($__f['enabled'])) continue; $__cn = trim((string)($__f['name'] ?? '')); if ($__cn !== '') $vars[$__cn] = round((float)($att['cf_' . $__cn] ?? $__f['default'] ?? 0), 2); } }
        $gross = round($this->rules->evaluate(
            $this->rules->str('formula.gross', ''), $vars, self::DEFAULT_GROSS
        ), 2);
        // 公式失败（含变量名打错）立即中止整月核算，绝不把 0 应发静默落库
        if ($err = $this->rules->getLastError()) {
            throw new RuntimeException("应发公式计算失败（员工 {$person->name}）：{$err['error']}；表达式：{$err['expr']}");
        }

        // 累计预扣个税
        $taxConfig = $this->taxConfig();
        $basicDeduction = (float)($taxConfig['basic_deduction'] ?? 5000);
        // 个税扣除模式：0=普通（每月 basic_deduction 累计）；1=6万扣除（年初一次性按全年6万）
        $taxMode = (int)($data['tax_mode'] ?? 0);
        $cumStartMode = $this->rules->str('tax.cum_start', 'jan');
        $hireMonth = $person->hire_date ? substr((string)$person->hire_date, 0, 7) : null;
        $startMonth = $this->taxStartMonth($ym, $hireMonth, $cumStartMode);
        $monthNumber = 0; $cursor = $startMonth;
        while ($cursor <= $ym) { $monthNumber++; $cursor = date('Y-m', strtotime($cursor . '-01 +1 month')); }
        $incomeBefore = 0.0; $socialBefore = 0.0; $specBefore = 0.0; $taxBefore = 0.0;
        if ($monthNumber > 1) {
            foreach ($historyByStaff ?: collect() as $oldResult) {
                // 与累计口径一致：只累计个税起算月（含）之后的历史行，入职/复职前的旧行不计入
                $oldYm = substr((string)($oldResult->year_month ?? ''), 0, 7);
                if ($oldYm !== '' && $oldYm < $startMonth) continue;
                $old = $this->jsonValue($oldResult->row_data) ?: [];
                $incomeBefore  += (float)($old['gross'] ?? 0);
                $socialBefore  += (float)($old['soc_total'] ?? 0);
                $specBefore    += (float)($old['spec_total'] ?? 0);
                // 已缴税款 = 实缴个税 + 个税补差（与 recomputeDerived 同口径，2026-10-26）
                $taxBefore     += (float)($old['actual_tax'] ?? 0) + (float)($old['tax_diff'] ?? 0);
            }
        }
        // 独立计税口径：年中入职只累计本系统内（入职月起）的收入/扣除/已预扣税，
        // 原单位数据不叠加，年度汇算清缴由员工自行处理
        // 累计预扣个税：与微调重算共用 taxFromCumulative（唯一实现）
        $taxInfo      = $this->taxFromCumulative($incomeBefore, $socialBefore, $specBefore, $taxBefore,
            $gross, $social, $spec, $monthNumber, $taxMode, $taxConfig, $basicDeduction);
        $tax          = $taxInfo['tax'];
        $cumDeduction = $taxInfo['cum_deduction'];
        $cumTaxable   = $taxInfo['cum_taxable'];
        $cumTax       = $taxInfo['cum_tax'];

        $vars['gross'] = $gross;
        $vars['soc_total'] = round($social, 2);
        $vars['spec_total'] = round($spec, 2);
        $vars['actual_tax'] = $tax;
        $net = round($this->rules->evaluate(
            $this->rules->str('formula.net', ''), $vars, self::DEFAULT_NET
        ), 2);
        if ($err = $this->rules->getLastError()) {
            throw new RuntimeException("实发公式计算失败（员工 {$person->name}）：{$err['error']}；表达式：{$err['expr']}");
        }
        // 实发下限保护：负数一律按 0 落库，原负值记入台账供核算结果提示（避免员工倒贴、账目出现负工资）
        if ($net < 0) {
            $this->netFloored[(int) $person->legacy_id] = round($net, 2);
            $net = 0.0;
        }
        // 核算时个税补差恒为 0（tax_diff 是微调修正项，落库占位 0；微调重算时才叠加，见 recomputeDerived）

        $__cfResult = [];
        $__cfList = $this->rules->raw('custom_fields', []);
        if (is_array($__cfList)) { foreach ($__cfList as $__f) { if (empty($__f['enabled'])) continue; $__cn = trim((string)($__f['name'] ?? '')); if ($__cn !== '') $__cfResult[$__cn] = round((float)($att['cf_' . $__cn] ?? $__f['default'] ?? 0), 2); } }
        $rowData = array_merge([
            'staff_id' => $person->legacy_id, 'project' => $person->project_name,
            'department' => self::deptName($person->dept_path ?? null, $person->project_name),
            'position' => $person->position ?: '', 'name' => $person->name,
            'status' => $person->status ?: '正式',
            'hire_date' => $person->hire_date ? substr((string)$person->hire_date, 0, 10) : '',
            'fixed' => round((float)$person->fixed_monthly, 2),
            'base' => round((float)$person->base_salary, 2),
            'req_att' => $h, 'act_att' => $actual, 'perf_att' => $perfAttend, 'coef' => $coef,
            'base_pay' => $basePay, 'perf_pay' => $perfPay,
            'base_pay_ref' => $basePayRef, 'perf_pay_ref' => $perfPayRef,
            'sick_days' => $stats['sick'], 'sick_pay' => $sickPay,
            'night' => $night, 'meal' => $meal, 'title_sub' => $titleSub,
            'reward' => $reward, 'backpay' => $backpay, 'welfare' => $welfare, 'punish' => $punish,
            'late_d' => $lateD, 'miss_d' => $miss, 'other_d' => $other,
            'uniform_d' => $uniformD, 'gross' => $gross,
            'pen' => $pen, 'med' => $med, 'une' => $une, 'house' => $house, 'big' => $big,
            'soc_total' => $social,
            'spec_total' => $spec,
            'spec_rent' => $specBreak['spec_rent'],
            'spec_loan' => $specBreak['spec_loan'],
            'spec_child' => $specBreak['spec_child'],
            'spec_elder' => $specBreak['spec_elder'],
            'spec_edu' => $specBreak['spec_edu'],
            'spec_baby' => $specBreak['spec_baby'],
            'cum_deduction' => round($cumDeduction, 2),
            'cum_taxable' => round($cumTaxable, 2),
            'cum_tax' => round($cumTax, 2), 'paid_before' => round($taxBefore, 2),
            'withhold' => $tax, 'actual_tax' => $tax, 'tax_diff' => 0,
            'net' => $net, 'remark' => (string)($att['remark'] ?? ''),
            // bank_card 不再写入工资行：发薪/报表均取人员档案，行内冗余只会放大敏感数据暴露面
            'overrides' => [],
            'perf_detail' => $perfDetail,
        ], $__cfResult);
        // 季度绩效法专用键：仅季度型人员写入（月度/分期兑现人员 row_data 保持原样）
        if ($perfReq !== null || $perfQuarter !== null) {
            if ($perfReq !== null) {
                $rowData['perf_req'] = $perfReq;
                $rowData['perf_base_month'] = $perfBaseMonth;
            }
            $rowData['perf_quarter'] = $perfQuarter;
        }
        return $rowData;
    }

    /**
     * 实发下限保护台账：本轮核算/微调中被置 0 的原始负值（staff_id => 原实发）。
     * 仅用于给前端提示，不落库。
     */
    public function netFloorLog(): array
    {
        return $this->netFloored;
    }

    /** 微调后重算派生列（gross/net/tax），保持行内其它字段不变。 */
    public function recomputeDerived(array $row, ?int $staffId = null, ?string $ym = null): array
    {
        // 每次微调重算只反映本次的实发下限修正，先清空上一轮台账
        $this->netFloored = [];
        // 与核算同口径（问题1 方案A）：进公式的分项一律先到分，保证行内勾稽
        $m2 = static fn($v) => round((float)($v ?? 0), 2);
        $vars = [
            'base_pay' => $m2($row['base_pay'] ?? 0),
            'perf_pay' => $m2($row['perf_pay'] ?? 0),
            'sick_pay' => $m2($row['sick_pay'] ?? 0),
            'night' => $m2($row['night'] ?? 0), 'meal' => $m2($row['meal'] ?? 0),
            'title_sub' => $m2($row['title_sub'] ?? 0),
            'reward' => $m2($row['reward'] ?? 0), 'backpay' => $m2($row['backpay'] ?? 0), 'welfare' => $m2($row['welfare'] ?? 0),
            'punish' => $m2($row['punish'] ?? 0),
            'late_d' => $m2($row['late_d'] ?? 0), 'miss_d' => $m2($row['miss_d'] ?? 0),
            'other_d' => $m2($row['other_d'] ?? 0), 'uniform_d' => $m2($row['uniform_d'] ?? 0),
            'coef' => (float)($row['coef'] ?? 0),
            'req_att' => (float)($row['req_att'] ?? 0), 'act_att' => (float)($row['act_att'] ?? 0),
        ];
        $__cfR = $this->rules->raw('custom_fields', []);
        if (is_array($__cfR)) { foreach ($__cfR as $__f) { if (empty($__f['enabled'])) continue; $__cn = trim((string)($__f['name'] ?? '')); if ($__cn !== '') $vars[$__cn] = $m2($row[$__cn] ?? $__f['default'] ?? 0); } }
        $gross = round($this->rules->evaluate(
            $this->rules->str('formula.gross', ''), $vars, self::DEFAULT_GROSS), 2);
        // 公式失败立即中止微调重算，不允许静默按 0 落库
        if ($err = $this->rules->getLastError()) {
            throw new RuntimeException("应发公式计算失败（微调重算）：{$err['error']}；表达式：{$err['expr']}");
        }
        // 五险分项到分后回写并合计（与核算路径一致）
        foreach (['pen', 'med', 'une', 'house', 'big'] as $sf) {
            if (array_key_exists($sf, $row)) $row[$sf] = $m2($row[$sf]);
        }
        $soc = round($m2($row['pen'] ?? 0) + $m2($row['med'] ?? 0) + $m2($row['une'] ?? 0)
            + $m2($row['house'] ?? 0) + $m2($row['big'] ?? 0), 2);
        $row['soc_total'] = $soc;

        // 专项附加：若行内带 spec_* 字段（微调过）则重新汇总，否则沿用原 spec_total
        $specFields = ['spec_rent', 'spec_loan', 'spec_child', 'spec_elder', 'spec_edu', 'spec_baby'];
        $hasSpecFields = count(array_intersect($specFields, array_keys($row))) > 0;
        if ($hasSpecFields) {
            // 缺失的分项沿用行内原值（旧结果可能只回传了被改的几项），避免误清零
            foreach ($specFields as $sf) {
                if (!array_key_exists($sf, $row)) $row[$sf] = 0.0;
                $row[$sf] = $m2($row[$sf]);
            }
            $spec = round(array_sum(array_map(fn($f) => (float)($row[$f] ?? 0), $specFields)), 2);
        } else {
            $spec = round((float)($row['spec_total'] ?? 0), 2);
        }
        $row['spec_total'] = $spec;

        $taxConfig = $this->taxConfig();
        $basicDeduction = (float)($taxConfig['basic_deduction'] ?? 5000);

        // 有 staffId+ym 时按年度累计预扣重算个税（与核算 1:1，支持微调后正确计税）
        if ($staffId !== null && $ym !== null) {
            $person = DB::table('payroll_staff')->where('legacy_id', $staffId)->first();
            $personData = $person ? ($this->jsonValue($person->data) ?: []) : [];
            // 个税扣除模式：0=普通（每月 basic_deduction 累计）；1=6万扣除（年初一次性按全年6万）
            $taxMode = (int)($personData['tax_mode'] ?? 0);
            $cumStartMode = $this->rules->str('tax.cum_start', 'jan');
            $hireMonth = $person && $person->hire_date
                ? substr((string)$person->hire_date, 0, 7) : null;
            $startMonth = $this->taxStartMonth($ym, $hireMonth, $cumStartMode);
            $monthNumber = 0; $cursor = $startMonth;
            while ($cursor <= $ym) { $monthNumber++; $cursor = date('Y-m', strtotime($cursor . '-01 +1 month')); }
            $incomeBefore = 0.0; $socialBefore = 0.0; $specBefore = 0.0; $taxBefore = 0.0;
            if ($monthNumber > 1) {
                // 历史累计仅取「个税起算月」之后的行：避免入职/复职前的旧年度记录被错误累计
                // （如年中入职、离职后重新入职——历史查询口径必须与 monthNumber 的起算月一致）
                $previous = DB::table('payroll_results')
                    ->where('staff_legacy_id', $staffId)
                    ->where('year_month', '>=', $startMonth)
                    ->where('year_month', '<', $ym)->get();
                foreach ($previous as $oldResult) {
                    $old = $this->jsonValue($oldResult->row_data) ?: [];
                    $incomeBefore += (float)($old['gross'] ?? 0);
                    $socialBefore += (float)($old['soc_total'] ?? 0);
                    $specBefore   += (float)($old['spec_total'] ?? 0);
                    // 已缴税款 = 实缴个税 + 个税补差：补差代表实际多缴/少缴的税款（±计实发），
                    // 不并入会导致下月累计已缴与实际不符（2026-10-26 用户确认口径）
                    $taxBefore    += (float)($old['actual_tax'] ?? 0) + (float)($old['tax_diff'] ?? 0);
                }
            }
            // 微调后按新金额重新累计计税：与核算共用 taxFromCumulative（唯一实现）
            $taxInfo = $this->taxFromCumulative($incomeBefore, $socialBefore, $specBefore, $taxBefore,
                $gross, $soc, $spec, $monthNumber, $taxMode, $taxConfig, $basicDeduction);
            $tax = $taxInfo['tax'];
            $row['cum_deduction'] = $taxInfo['cum_deduction'];
            $row['cum_taxable'] = $taxInfo['cum_taxable'];
            $row['cum_tax'] = $taxInfo['cum_tax'];
            $row['paid_before'] = $taxInfo['paid_before'];
        } else {
            // 兜底：无 staffId/ym（历史调用）时按单月简化计税
            $monthTaxable = max(0, $gross - $soc - $basicDeduction - $spec);
            $tax = round($this->taxAmount($monthTaxable, $taxConfig), 2);
        }

        $vars['gross'] = $gross; $vars['soc_total'] = $soc; $vars['actual_tax'] = $tax;
        $net = round($this->rules->evaluate(
            $this->rules->str('formula.net', ''), $vars, self::DEFAULT_NET), 2);
        if ($err = $this->rules->getLastError()) {
            throw new RuntimeException("实发公式计算失败（微调重算）：{$err['error']}；表达式：{$err['expr']}");
        }
        // 个税补差：公式外人工修正项（可正可负），直接计入实发、不参与计税；旧行无此字段按 0 处理
        $net = round($net + (float)($row['tax_diff'] ?? 0), 2);
        // 实发下限保护：负数按 0（与核算口径一致），原值记入台账供微调接口回传提示
        if ($net < 0) {
            $this->netFloored[(int) ($staffId ?? 0)] = round($net, 2);
            $net = 0.0;
        }

        $row['gross'] = $gross;
        $row['actual_tax'] = $tax;
        $row['withhold'] = $tax;
        $row['net'] = $net;
        return $row;
    }

    // ---------------- helpers ----------------

    private function rulesFlag(mixed $v): bool
    {
        if (is_bool($v)) return $v;
        if (is_numeric($v)) return (bool)$v;
        if (is_string($v)) return !in_array(strtolower(trim($v)), ['false','0','no','off',''], true);
        return (bool)$v;
    }

    /**
     * 考勤符号表（symbols.json 快照）。考勤解析与薪资核算共用。
     */
    public static function symbols(): array
    {
        $snap = DB::table('legacy_json_snapshots')->where('file_name', 'symbols.json')->first();
        $items = $snap ? (json_decode((string)$snap->payload, true)['items'] ?? []) : [];
        return collect($items)->mapWithKeys(fn($i) => [(string)($i['symbol'] ?? '') => $i])->all();
    }

    /**
     * 符号查找：先精确匹配，未命中时按"勾号家族"别名容错（√/V/v/∨/✓/✔ 互认）。
     * 背景：生产符号库曾把正常出勤录成 V，而考勤表用 √，精确匹配查不到导致
     * 全月出勤按 0 天计、基本/绩效工资全 0。别名容错让两侧任一写法都能命中，
     * 已入库的历史考勤无需重传即可正确核算。
     */
    public static function symbolLookup(string $symbol, array $symbols): ?array
    {
        $key = trim($symbol);
        if ($key === '') return null;
        if (isset($symbols[$key])) return $symbols[$key];
        $alias = self::symbolAlias($key);
        foreach ($symbols as $sym => $item) {
            if (self::symbolAlias(trim((string)$sym)) === $alias) return $item;
        }
        return null;
    }

    private static function symbolAlias(string $s): string
    {
        return in_array($s, ['√', '∨', 'V', 'v', '✓', '✔'], true) ? '√' : $s;
    }

    /**
     * 是否按次统计符号（归类统计为 缺卡/迟到/早退）：
     * 这类符号允许在同一天格子里重复填写，如「□□」= 当天缺卡 2 次、「迟迟」= 迟到 2 次。
     */
    public static function isRepeatableSymbol(array $meta): bool
    {
        $cat = self::CATEGORIES[$meta['category'] ?? ''] ?? null;
        return in_array($cat, ['miss', 'late', 'early'], true);
    }

    /**
     * 解析单日格子（考勤解析/统计/核算/报表/导出共用，禁止各处各写一套）：
     *  - 单个符号（含勾号别名容错）→ [符号项, 1]
     *  - 按次符号重复填写（如「□□」）→ [符号项, 重复次数]；仅允许同一符号重复，混合写法视为无效
     *  - 空/无法识别 → null
     *
     * @return array{0: array, 1: int}|null
     */
    public static function daySymbol(string $cell, array $symbols): ?array
    {
        $cell = trim($cell);
        if ($cell === '') return null;
        $item = self::symbolLookup($cell, $symbols);
        if ($item !== null) return [$item, 1];
        $chars = preg_split('//u', $cell, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($chars) < 2) return null;
        $first = self::symbolLookup($chars[0], $symbols);
        if ($first === null || !self::isRepeatableSymbol($first)) return null;
        foreach ($chars as $ch) {
            if ($ch !== $chars[0]) return null;
        }
        return [$first, count($chars)];
    }

    /** 模板/导出表头说明：按次符号可重复填写的提示文字（无按次符号返回空串） */
    public static function repeatSymbolNote(array $symbols): string
    {
        $items = [];
        $example = '';
        $missExample = '';
        foreach ($symbols as $sym => $meta) {
            if (!self::isRepeatableSymbol($meta)) continue;
            $sym = trim((string) $sym);
            if ($sym === '') continue;
            $name = trim((string) ($meta['name'] ?? $meta['label'] ?? ''));
            if ($name !== '') $items[] = "{$name}「{$sym}」";
            if ($example === '') $example = $sym;
            if (($meta['category'] ?? '') === '缺卡' && $missExample === '') $missExample = $sym;
        }
        if (!$items) return '';
        $example = $missExample !== '' ? $missExample : $example;
        return '按次符号可重复填写：' . implode('、', $items)
            . "（如「{$example}{$example}」表示当天 2 次，按实际次数累计）";
    }

    /**
     * 符号库保存前的兼容性检查（9/27 符号错位事故防复发）：
     * 扫描历史考勤 rows.days 里实际出现过的符号字面，返回新符号集无法识别的冲突描述。
     * 核算端对识别不了的符号是静默跳过（attendanceStats L1000），一旦失配 → 出勤少算 → 工资错误，
     * 所以必须在保存时拦截，而不是核算时才发现。
     */
    public static function symbolConflicts(array $newItems): array
    {
        $map = [];
        foreach ($newItems as $it) {
            if (is_array($it) && isset($it['symbol'])) $map[trim((string) $it['symbol'])] = $it;
        }
        // 口径收窄（2026-12-05）：仅「未归档月份」的字面失配仍拦截——这些月份重算会按当前
        // 符号库数格子，失配会静默少算；已有核算结果且全部归档的月份工资冻结（快照保全 +
        // 应出勤/实际出勤存值锚定），字面失配不影响金额，降级为保存成功后的提示。
        $hasUnarchived = DB::table('payroll_results')->where('archived', false)
            ->distinct()->pluck('year_month')->flip()->all();
        $hasAny = DB::table('payroll_results')->distinct()->pluck('year_month')->flip()->all();
        $conflicts = []; // 字面 => [月份 => 使用人数]
        $rows = DB::table('payroll_attendance')->orderBy('year_month')->get(['year_month', 'record_key', 'rows']);
        foreach ($rows as $r) {
            $ym = (string) ($r->year_month ?: substr((string) $r->record_key, 0, 7));
            // 有核算结果且全部已归档 → 不再拦截
            if (isset($hasAny[$ym]) && !isset($hasUnarchived[$ym])) continue;
            $recs = json_decode((string) $r->rows, true) ?: [];
            $seenInRecord = []; // 同一条考勤块内按人去重，避免一个人重复计次
            foreach ($recs as $rec) {
                foreach (($rec['days'] ?? []) as $s) {
                    $s = trim((string) $s);
                    if ($s === '' || isset($seenInRecord[$s])) continue;
                    $seenInRecord[$s] = true;
                    if (!self::daySymbol($s, $map)) {
                        $conflicts[$s][$ym] = ($conflicts[$s][$ym] ?? 0) + 1;
                    }
                }
            }
        }
        $out = [];
        foreach ($conflicts as $sym => $months) {
            $parts = [];
            foreach ($months as $ym => $count) $parts[] = "{$ym}（{$count}人）";
            $out[] = "「{$sym}」仍在未归档月份的考勤中使用：" . implode('、', array_slice($parts, 0, 6))
                . (count($parts) > 6 ? ' 等' . count($parts) . '个月' : '');
        }
        return $out;
    }

    /**
     * 已归档月份的字面使用提示（保存成功后返回，不拦截）。
     * 这些月份工资已冻结，但早期月份（如 8/9 月）可能无分类统计存值，
     * 导出/报表的统计兜底会按当前符号库数格子，字面失配时对应格子不再计入分类统计。
     */
    public static function symbolArchivedNotices(array $newItems): array
    {
        $map = [];
        foreach ($newItems as $it) {
            if (is_array($it) && isset($it['symbol'])) $map[trim((string) $it['symbol'])] = $it;
        }
        $hasUnarchived = DB::table('payroll_results')->where('archived', false)
            ->distinct()->pluck('year_month')->flip()->all();
        $hasAny = DB::table('payroll_results')->distinct()->pluck('year_month')->flip()->all();
        $use = []; // 字面 => [月份 => 使用人数]（仅全部已归档月份）
        $rows = DB::table('payroll_attendance')->orderBy('year_month')->get(['year_month', 'record_key', 'rows']);
        foreach ($rows as $r) {
            $ym = (string) ($r->year_month ?: substr((string) $r->record_key, 0, 7));
            if (!(isset($hasAny[$ym]) && !isset($hasUnarchived[$ym]))) continue; // 只看全部已归档月份
            $recs = json_decode((string) $r->rows, true) ?: [];
            $seenInRecord = [];
            foreach ($recs as $rec) {
                foreach (($rec['days'] ?? []) as $s) {
                    $s = trim((string) $s);
                    if ($s === '' || isset($seenInRecord[$s])) continue;
                    $seenInRecord[$s] = true;
                    if (!self::daySymbol($s, $map)) {
                        $use[$s][$ym] = ($use[$s][$ym] ?? 0) + 1;
                    }
                }
            }
        }
        $out = [];
        foreach ($use as $sym => $months) {
            $parts = [];
            foreach ($months as $ym => $count) $parts[] = "{$ym}（{$count}人）";
            $out[] = "「{$sym}」在已归档月份考勤中使用：" . implode('、', array_slice($parts, 0, 6))
                . '。这些月份工资已冻结不受影响，仅导出/报表的分类统计兜底不再计入该字面';
        }
        return $out;
    }

    private function taxConfig(): array
    {
        $snap = DB::table('legacy_json_snapshots')->where('file_name', 'calc_rules.json')->first();
        $payload = $snap ? (json_decode((string)$snap->payload, true) ?: []) : [];
        $tax = ($payload['rules']['tax'] ?? []) + [
            'basic_deduction' => 5000,
            'brackets' => self::DEFAULT_TAX_BRACKETS,
        ];
        // 若存储的级距缺失或非数组，回退标准 7 级，保证计算端永远有完整级距
        if (!is_array($tax['brackets'] ?? null) || $tax['brackets'] === []) {
            $tax['brackets'] = self::DEFAULT_TAX_BRACKETS;
        }
        return $tax;
    }

    /**
     * 累计预扣个税（核算与微调重算的唯一实现，防止两条路径口径漂移）。
     * 口径：本期应扣 = 累计应纳税额 − 累计已预扣税额，负值按 0
     * （税务总局公告 2018 年第 61 号：余额为负暂不退税，年度汇算多退少补）。
     * 累计减除费用：6 万扣除模式全年 60000；普通模式 = 每月减除额 × 起算月起至本月月数。
     *
     * @return array{tax:float,cum_deduction:float,cum_taxable:float,cum_tax:float,paid_before:float}
     */
    private function taxFromCumulative(
        float $incomeBefore, float $socialBefore, float $specBefore, float $taxBefore,
        float $gross, float $social, float $spec,
        int $monthNumber, int $taxMode, array $taxConfig, float $basicDeduction
    ): array {
        $cumIncome    = $incomeBefore + $gross;
        $cumSocial    = $socialBefore + $social;
        $cumSpec      = $specBefore + $spec;
        $cumDeduction = $taxMode === 1 ? 60000.0 : $basicDeduction * $monthNumber;
        $cumTaxable   = max(0, $cumIncome - $cumDeduction - $cumSocial - $cumSpec);
        $cumTax       = $this->taxAmount($cumTaxable, $taxConfig);
        return [
            'tax'           => max(0, round($cumTax - $taxBefore, 2)),
            'cum_deduction' => round($cumDeduction, 2),
            'cum_taxable'   => round($cumTaxable, 2),
            'cum_tax'       => round($cumTax, 2),
            'paid_before'   => round($taxBefore, 2),
        ];
    }

    /**
     * 个税累计起算月（核算路径与微调重算路径共用，保证同口径）。
     *   jan（默认，=现状）：起算月 = max(入职月, 当年1月)；无入职日期 = 当年1月。
     *   prev_dec（次月发薪口径）：纳税年度起算工资月 = 上年12月；但 12 月的工资在次年 1 月申报，
     *     属下一纳税年度首月 → 12 月核算窗口仅含自身。起算月 = max(入职月, 起算工资月)；
     *     无入职日期者取起算工资月（独立计税：不早于入职月）。
     */
    private function taxStartMonth(string $ym, ?string $hireMonth, string $mode): string
    {
        $year = (int)substr($ym, 0, 4);
        $month = (int)substr($ym, 5, 2);
        if ($mode === 'prev_dec') {
            $windowStart = $month === 12
                ? sprintf('%04d-12', $year)          // 当年12月：本核算月即新纳税年度首月
                : sprintf('%04d-12', $year - 1);     // 上年12月
            $start = $hireMonth !== null ? max($hireMonth, $windowStart) : $windowStart;
        } else {
            $yearStart = sprintf('%04d-01', $year);
            $start = $hireMonth !== null ? max($hireMonth, $yearStart) : $yearStart;
        }
        if ($start > $ym) $start = $ym;
        return $start;
    }

    private function taxAmount(float $taxable, array $config): float
    {
        $brackets = $config['brackets'] ?? [];
        if (!is_array($brackets) || $brackets === []) $brackets = self::DEFAULT_TAX_BRACKETS;
        $top = null;
        foreach ($brackets as $br) {
            $top = $br;
            if ($taxable <= (float)($br[0] ?? 0)) {
                return round(max(0, $taxable * (float)($br[1] ?? 0) - (float)($br[2] ?? 0)), 2);
            }
        }
        // 超过已配置的最高档：按最高档税率与速算扣除数计（避免级距不全时高收入者被算成 0）
        if ($top !== null) {
            return round(max(0, $taxable * (float)($top[1] ?? 0) - (float)($top[2] ?? 0)), 2);
        }
        return 0.0;
    }

    /**
     * 向薪资时间线追加一段薪资，并在需要时补全「变更前基线」。
     *
     * 背景：主表 fixed_monthly/base_salary 始终保存最新值，而 salarySegments 按日取
     * “截至当日最后生效的一段”，若时间线里只有“新值生效日”一条记录，则生效日之前的
     * 工作日会回退到主表最新值，导致月中调薪/转正当月前半段错按新基数。故在首次发生
     * 变更（时间线中没有严格更早的记录）时，补一条入职日生效、值为变更前旧薪的基线。
     *
     * @param array       $history      原 salary_history
     * @param string|null $hireDate     入职日期（基线生效日，缺失时退化为本次生效日）
     * @param float       $oldFixed     变更前固定月薪
     * @param float       $oldBase      变更前基本工资
     * @param string      $effective    本次新生效日 Y-m-d
     * @param float       $newFixed     变更后固定月薪
     * @param float       $newBase      变更后基本工资
     * @param array       $meta         新段附加字段（type/note 等）
     */
    public static function appendSalarySegment(array $history, ?string $hireDate,
        float $oldFixed, float $oldBase, string $effective,
        float $newFixed, float $newBase, array $meta = []): array
    {
        $eff = substr((string)$effective, 0, 10);
        // 首次录入薪酬（变更前固定月薪/基本工资均为 0）：不补 0 基线，直接把生效日提前到入职日。
        // 否则时间线会变成「入职日 0 元基线 + 同步当月 1 号真实值」，同步月之前的每个月都取到 0 段，
        // 核算出基本工资/绩效为 0（2026-12-14 日照蓝钻庄园 10 月案例）。
        if ($oldFixed <= 0 && $oldBase <= 0) {
            $hireFirst = substr((string)($hireDate ?? ''), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $hireFirst) && $hireFirst < $eff) {
                $eff = $hireFirst;
            }
        }
        $hasEarlier = false;
        foreach ($history as $h) {
            $ed = substr((string)($h['effective_date'] ?? ''), 0, 10);
            if ($ed !== '' && $ed < $eff) { $hasEarlier = true; break; }
        }
        if (!$hasEarlier) {
            $hire = substr((string)($hireDate ?? ''), 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hire)) $hire = $eff;
            if ($hire < $eff) {
                $history[] = ['effective_date' => $hire, 'fixed_monthly' => $oldFixed,
                    'base_salary' => $oldBase, 'type' => '入职定薪', 'note' => '系统补全薪资基线'];
            }
        }
        // 幂等：移除同一生效日的旧记录后再追加
        $history = array_values(array_filter($history,
            fn ($h) => substr((string)($h['effective_date'] ?? ''), 0, 10) !== $eff));
        $history[] = array_merge(['effective_date' => $eff, 'fixed_monthly' => $newFixed, 'base_salary' => $newBase], $meta);
        usort($history, fn ($a, $b) => strcmp((string)($a['effective_date'] ?? ''), (string)($b['effective_date'] ?? '')));
        return $history;
    }

    /**
     * 本月所有薪资分段均为 0，但档案主表已有薪酬。
     * 该情形下基本工资与绩效必然算出 0，属于「有档案却按 0 发」的静默风险，核算需显式提示。
     */
    private function salarySegmentsAllZero(object $person, string $ym): bool
    {
        if ((float)$person->fixed_monthly <= 0 && (float)$person->base_salary <= 0) return false;
        foreach ($this->salarySegments($person, $ym) as $seg) {
            if ((float)($seg['fixed'] ?? 0) > 0 || (float)($seg['base'] ?? 0) > 0) return false;
        }
        return true;
    }

    private function salarySegments(object $person, string $ym): array
    {
        $data = $this->jsonValue($person->data) ?: [];
        $history = $data['salary_history'] ?? [];
        if (!$history) {
            $history = [[
                'effective_date' => $person->hire_date,
                'fixed_monthly'  => $person->fixed_monthly,
                'base_salary'    => $person->base_salary,
            ]];
        }
        usort($history, fn($a, $b) => strcmp((string)($a['effective_date'] ?? ''), (string)($b['effective_date'] ?? '')));
        $days = (int)date('t', strtotime($ym . '-01'));
        $planned = $data['planned_regular_date'] ?? null;
        $regular = StaffStatus::effectiveRegularDate(
            isset($data['regular_date']) ? (string)$data['regular_date'] : (isset($person->regular_date) ? (string)$person->regular_date : null),
            isset($person->hire_date) ? (string)$person->hire_date : null,
            $planned !== null ? (string)$planned : null
        );
        $daily = [];
        for ($d = 1; $d <= $days; $d++) {
            $date = sprintf('%s-%02d', $ym, $d);
            $current = ['fixed' => (float)$person->fixed_monthly, 'base' => (float)$person->base_salary];
            foreach ($history as $e) {
                if (($e['effective_date'] ?? '') === '' || substr((string)$e['effective_date'], 0, 10) <= $date) {
                    $current = ['fixed' => (float)($e['fixed_monthly'] ?? 0), 'base' => (float)($e['base_salary'] ?? 0)];
                }
            }
            // 试用期两档优先：实际转正日 → 预计转正日（data.planned_regular_date，不看 status）
            // → 再按 status 兜底，见 StaffStatus::isProbationOnDate
            $current['probation'] = StaffStatus::isProbationOnDate(
                $regular,
                $planned !== null ? (string)$planned : null,
                (string)($person->status ?? ''),
                $date
            );
            $daily[] = $current;
        }
        $segments = [];
        foreach ($daily as $i => $v) {
            $day = $i + 1; $last = count($segments) - 1;
            if ($last >= 0 && $segments[$last]['fixed'] === $v['fixed']
                && $segments[$last]['base'] === $v['base']
                && $segments[$last]['probation'] === $v['probation']) {
                $segments[$last]['to'] = $day;
            } else {
                $segments[] = ['from' => $day, 'to' => $day] + $v;
            }
        }
        return $segments;
    }

    private function isProbationAllMonth(object $person, string $ym): bool
    {
        $data = $this->jsonValue($person->data) ?: [];
        $planned = $data['planned_regular_date'] ?? null;
        $regular = StaffStatus::effectiveRegularDate(
            isset($data['regular_date']) ? (string)$data['regular_date'] : (isset($person->regular_date) ? (string)$person->regular_date : null),
            isset($person->hire_date) ? (string)$person->hire_date : null,
            $planned !== null ? (string)$planned : null
        );
        $lastDay = date('Y-m-t', strtotime($ym . '-01'));
        return StaffStatus::isProbationOnDate(
            $regular,
            $planned !== null ? (string)$planned : null,
            (string)($person->status ?? ''),
            $lastDay
        );
    }

    /**
     * 从 dept_path（形如 "罗庄春暖花开/客服部"）解析末级部门名；末级等于项目名时回退上一级。
     * 考勤表导出与工资导出共用此方法，保证部门解析口径一致。
     */
    public static function deptName(?string $deptPath, string $project): string
    {
        $path = trim((string)$deptPath);
        if ($path === '') return '';
        $parts = array_values(array_filter(array_map('trim', preg_split('#[\\\/]#u', $path)), fn($s) => $s !== ''));
        if (!$parts) return '';
        $last = end($parts);
        if ($last === $project && count($parts) >= 2) $last = $parts[count($parts) - 2];
        return $last === $project ? '' : (string)$last;
    }

    /**
     * 结果行统一排序：项目 → 部门 → 岗位 → 姓名（列表展示与导出共用，保证顺序一致）。
     */
    public static function orderRows(array $rows): array
    {
        usort($rows, function ($a, $b) {
            foreach (['project', 'department', 'position', 'name'] as $k) {
                $cmp = strcmp((string)($a[$k] ?? ''), (string)($b[$k] ?? ''));
                if ($cmp !== 0) return $cmp;
            }
            return 0;
        });
        return $rows;
    }

    /**
     * 结果行人员状态：与 salarySegments 的试用期判定保持同一口径。
     * 无转正日但档案状态为「试用」的新员工，结果行也展示试用（否则会出现“状态正式却不发绩效”的矛盾）；
     * 离职仍优先（StaffStatus::derive 内离职日优先）。
     */
    private function rowStatus(object $person, array $data, string $ym): string
    {
        // status 列已明确为离职（钉钉离职名单为权威）时一律按离职处理，即使未取到离职日期
        if (trim((string)($person->status ?? '')) === '离职') return '离职';
        $planned = $data['planned_regular_date'] ?? null;
        $regular = StaffStatus::effectiveRegularDate(
            isset($data['regular_date']) ? (string)$data['regular_date'] : (isset($person->regular_date) ? (string)$person->regular_date : null),
            isset($person->hire_date) ? (string)$person->hire_date : null,
            $planned !== null ? (string)$planned : null
        );
        $status = StaffStatus::derive($person->resign_date ?? null, $regular, StaffStatus::monthEnd($ym), $planned !== null ? (string)$planned : null);
        if (!$regular && (string)($person->status ?? '') === '试用' && empty($person->resign_date)) {
            $status = '试用';
        }
        return $status;
    }

    /**
     * 考勤符号统计（应出勤/实际出勤/各类别次数）。与 PayrollController 共用同一口径。
     */
    public static function attendanceStats(array $days, array $symbols): array
    {
        $stats = ['required'=>0,'attend'=>0,'personal'=>0,'sick'=>0,'maternity'=>0,'paid'=>0,
            'miss'=>0,'absent'=>0,'late'=>0,'early'=>0];
        foreach ($days as $symbol) {
            // 按次符号重复填写（如「□□」）：当天仍算 1 天出勤/应出勤，分类次数按重复次数累计
            $parsed = self::daySymbol((string)$symbol, $symbols);
            if (!$parsed) continue;
            [$item, $count] = $parsed;
            if (!empty($item['in_required'])) $stats['required'] += 1;
            if (!empty($item['in_actual']))   $stats['attend'] += (float)($item['value'] ?? 1);
            $cat = self::CATEGORIES[$item['category'] ?? ''] ?? null;
            if ($cat) $stats[$cat] += $count;
        }
        return $stats;
    }

    /**
     * 缺卡阶梯扣款金额（attView 预览与 computeRow 核算共用，避免漂移）：
     * 前 3 次 × first_3 + 第 4 次起 × after_3
     */
    public static function missPunchAmount(int $missCount, float $first3 = 30.0, float $after3 = 50.0): float
    {
        // 负数按 0：考勤表若被填成负数，扣款不能变"加钱"
        $n = max(0, $missCount);
        return min($n, 3) * $first3 + max(0, $n - 3) * $after3;
    }

    private function jsonValue($v): ?array
    {
        if (is_array($v)) return $v;
        if (is_string($v) && $v !== '') { $d = json_decode($v, true); return is_array($d) ? $d : null; }
        return null;
    }

    // ---------------- 季度/半年度绩效 ----------------

    private function isQuarterEnd(int $month): bool
    {
        return in_array($month, [4, 7, 10, 1], true);
    }

    private function isHalfYearEnd(int $month): bool
    {
        return in_array($month, [7, 1], true);
    }

    /** 季度末月对应的"刚结束季度"：返回 [periodKey, [ym,...]]，1月归上年 Q4 */
    private function quarterPeriod(int $year, int $month): array
    {
        return match ($month) {
            4 => ["{$year}-Q1", ["{$year}-01", "{$year}-02", "{$year}-03"]],
            7 => ["{$year}-Q2", ["{$year}-04", "{$year}-05", "{$year}-06"]],
            10 => ["{$year}-Q3", ["{$year}-07", "{$year}-08", "{$year}-09"]],
            1 => [($year - 1) . '-Q4', [($year - 1) . '-10', ($year - 1) . '-11', ($year - 1) . '-12']],
        };
    }

    /** 半年度末月对应的"刚结束半年度"：返回 [periodKey, [ym,...]]，1月归上年 H2 */
    private function halfYearPeriod(int $year, int $month): array
    {
        return match ($month) {
            7 => ["{$year}-H1", ["{$year}-01", "{$year}-02", "{$year}-03", "{$year}-04", "{$year}-05", "{$year}-06"]],
            1 => [($year - 1) . '-H2', [($year - 1) . '-07', ($year - 1) . '-08', ($year - 1) . '-09', ($year - 1) . '-10', ($year - 1) . '-11', ($year - 1) . '-12']],
        };
    }

    /** 累计一个周期内各月绩效基数（fixed-base × 绩效出勤/应出勤）：返回 [合计基数, 逐月明细] */
    private function accumulatePeriodPerf(object $person, string $category, array $yms, $historyByStaff): array
    {
        $total = 0.0;
        $months = [];
        foreach ($yms as $m) {
            $histRow = $historyByStaff ? $historyByStaff->firstWhere('year_month', $m) : null;
            if (!$histRow) {
                $histRow = DB::table('payroll_results')
                    ->where('staff_legacy_id', $person->legacy_id)
                    ->where('year_month', $m)
                    ->where('is_manager_row', $category === 'manager')
                    ->where('is_case_row', false)
                    ->where('is_hq_row', $category === 'hq')
                    ->first();
            }
            if ($histRow) {
                $histData = $this->jsonValue($histRow->row_data) ?: [];
                $monthBase = max(0, (float)($histData['fixed'] ?? 0) - (float)($histData['base'] ?? 0));
                $monthAttend = (float)($histData['perf_att'] ?? 0);
                // 逐月基数先到分（与 months[].amount 展示口径一致），周期合计按"到分后"的月值累计——
                // 避免"台账各月金额之和"与实际计提基数出现尾差（问题1 方案A）
                $monthAmount = round($monthBase * $monthAttend / max(1, (float)($histData['req_att'] ?? 1)), 2);
                $total += $monthAmount;
                $months[] = [
                    'ym' => $m, 'perf_att' => $monthAttend,
                    'base' => $monthBase, 'amount' => $monthAmount,
                ];
            }
        }
        return [round($total, 2), $months];
    }

    /**
     * 新口径：累计一个季度内已落库的月度数据 → [季度满勤基数, Σ绩效出勤, Σ绩效应出勤, 逐月明细]。
     * 季内某月没有该员工的工资行（无考勤/无工资行）→ 直接跳过该月，既不进分子也不进分母；
     * 不阻断、不报错、不按 0 处理。读取键优先用新落库的 perf_base_month / perf_req；
     * 老月份缺这两个键时按档案转正日重算非试用部分（legacyMonthPerfParts），不得直接沿用整月 req_att。
     * 整月试用（perf_req=0）的月份整月跳过，不计入 Σ基数——试用期不产生任何绩效基数。
     */
    private function accumulateQuarterPerf(object $person, string $category, array $yms, $historyByStaff): array
    {
        $base = 0.0; $att = 0.0; $req = 0.0; $months = [];
        foreach ($yms as $m) {
            $histRow = $historyByStaff ? $historyByStaff->firstWhere('year_month', $m) : null;
            if (!$histRow) {
                $histRow = DB::table('payroll_results')
                    ->where('staff_legacy_id', $person->legacy_id)
                    ->where('year_month', $m)
                    ->where('is_manager_row', $category === 'manager')
                    ->where('is_case_row', false)
                    ->where('is_hq_row', $category === 'hq')
                    ->first();
            }
            if (!$histRow) continue; // 缺月跳过
            $histData = $this->jsonValue($histRow->row_data) ?: [];
            $hasBase = array_key_exists('perf_base_month', $histData) && is_numeric($histData['perf_base_month']);
            $hasReq = array_key_exists('perf_req', $histData) && is_numeric($histData['perf_req']);
            $legacyBase = 0.0; $legacyReq = 0.0;
            if (!$hasBase || !$hasReq) {
                // 旧月份缺新键：按档案转正日重算非试用部分，避免把试用月整体计入基数
                [$legacyBase, $legacyReq] = $this->legacyMonthPerfParts($person, $histData, $m);
            }
            $monthBase = $hasBase
                ? (float)$histData['perf_base_month']
                : $legacyBase;
            $monthReq = $hasReq
                ? (float)$histData['perf_req']
                : $legacyReq;
            $monthAtt = (float)($histData['perf_att'] ?? $histData['act_att'] ?? 0);
            $monthBase = round($monthBase, 2);
            $monthAtt = round($monthAtt, 2);
            $monthReq = round($monthReq, 2);
            // 整月试用（或整月无应出勤）：该月不产生绩效基数，也不进出勤分子/分母
            if ($monthReq <= 0) continue;
            $base += $monthBase; $att += $monthAtt; $req += $monthReq;
            // amount 存当月满勤基数：绩效专项表 Sheet2 用 Σ月基数 × 季度系数 × 季度出勤率 复核季度额
            $months[] = ['ym' => $m, 'base' => $monthBase, 'perf_att' => $monthAtt, 'perf_req' => $monthReq, 'amount' => $monthBase];
        }
        return [round($base, 2), round($att, 2), round($req, 2), $months];
    }

    /**
     * 当月绩效应出勤（剔除试用段）：按考勤格子中"应出勤"天数占比切分整月存值 req_attend，
     * 与 perf_att 的"存值锚定"口径一致。整月试用 → 0；无试用段 → 等于整月应出勤。
     */
    private function monthlyPerfReq(array $att, array $symbols, array $segments, float $h, bool $perfEnabled, bool $skipProbation): float
    {
        $total = 0; $perf = 0;
        foreach (($att['days'] ?? []) as $i => $symbol) {
            $parsed = self::daySymbol((string)$symbol, $symbols);
            $item = $parsed ? $parsed[0] : null;
            if (!$item || empty($item['in_required'])) continue;
            $total++;
            $day = $i + 1;
            foreach ($segments as $seg) {
                if ($day >= $seg['from'] && $day <= $seg['to']) {
                    if ($perfEnabled && !($skipProbation && !empty($seg['probation']))) $perf++;
                    break;
                }
            }
        }
        if ($total <= 0) return 0.0;
        return round($h * $perf / $total, 2);
    }

    /**
     * 当月满勤绩效基数 = Σ(段内 max(0,fixed−base) × 段天数 / 当月天数) × 在职日历天数占比。
     * 段加权覆盖季内调薪；在职占比覆盖入/离职当月（如 11/20 离职 → 20/30）。
     * $skipProbation=true 时跳过试用段（与月度模式「试用段不计绩效」口径一致），
     * 否则整月试用也会产生绩效基数。
     */
    private function monthlyPerfBase(object $person, array $segments, string $ym, bool $skipProbation = true): float
    {
        $days = (int)date('t', strtotime($ym . '-01'));
        if ($days <= 0) return 0.0;
        $full = 0.0;
        foreach ($segments as $seg) {
            if ($skipProbation && !empty($seg['probation'])) continue;
            $segDays = (float)($seg['to'] - $seg['from'] + 1);
            $full += max(0.0, (float)$seg['fixed'] - (float)$seg['base']) * $segDays / $days;
        }
        return round($full * $this->employmentRatio($person, $ym), 2);
    }

    /**
     * 旧月份（row_data 缺 perf_req / perf_base_month）兜底：按档案转正日重算「非试用部分」的
     * 月绩效基数与绩效应出勤，不得直接沿用整月 fixed−base / req_att。
     * 只在当月在职天数内按试用天数占比折算，不改变旧行原有的在职口径（避免连带调整历史近似值）。
     *
     * @return array{0:float,1:float} [月绩效基数, 绩效应出勤]
     */
    private function legacyMonthPerfParts(object $person, array $histData, string $ym): array
    {
        $days = (int)date('t', strtotime($ym . '-01'));
        if ($days <= 0) return [0.0, 0.0];
        $mStart = $ym . '-01';
        $mEnd = date('Y-m-t', strtotime($mStart));
        $hire = substr((string)($person->hire_date ?? ''), 0, 10);
        $resign = substr((string)($person->resign_date ?? ''), 0, 10);
        $from = ($hire !== '' && $hire > $mStart) ? strtotime($hire) : strtotime($mStart);
        $to = ($resign !== '' && $resign < $mEnd) ? strtotime($resign) : strtotime($mEnd);
        if ($to < $from) return [0.0, 0.0];
        $data = $this->jsonValue($person->data ?? null) ?: [];
        // 实际转正日取数顺序与 salarySegments 一致：先 data.regular_date，再数据库列；早于入职日的残留值按无效处理
        $planned = $data['planned_regular_date'] ?? null;
        $regular = StaffStatus::effectiveRegularDate(
            isset($data['regular_date']) ? (string)$data['regular_date'] : (isset($person->regular_date) ? (string)$person->regular_date : null),
            $hire !== '' ? $hire : null,
            $planned !== null ? (string)$planned : null
        );
        $status = (string)($person->status ?? '');
        $employed = 0;
        $probation = 0;
        for ($t = $from; $t <= $to; $t += 86400) {
            $employed++;
            if (StaffStatus::isProbationOnDate($regular, $planned, $status, date('Y-m-d', $t))) $probation++;
        }
        $perfDays = $employed - $probation;
        if ($perfDays <= 0) return [0.0, 0.0];
        $fullBase = max(0.0, (float)($histData['fixed'] ?? 0) - (float)($histData['base'] ?? 0));
        $reqAtt = (float)($histData['req_att'] ?? 0);
        return [
            round($fullBase * $perfDays / max(1, $employed), 2),
            round($reqAtt * $perfDays / max(1, $employed), 2),
        ];
    }

    /** 当月在职日历天数占比：入职/离职当月按实际在职天数折算，其余月份为 1.0。 */
    private function employmentRatio(object $person, string $ym): float
    {
        $days = (int)date('t', strtotime($ym . '-01'));
        $mStart = $ym . '-01';
        $mEnd = date('Y-m-t', strtotime($ym . '-01'));
        $hire = substr((string)($person->hire_date ?? ''), 0, 10);
        $resign = substr((string)($person->resign_date ?? ''), 0, 10);
        $from = ($hire !== '' && $hire > $mStart) ? $hire : $mStart;
        $to = ($resign !== '' && $resign < $mEnd) ? $resign : $mEnd;
        if ($to < $from) return 0.0;
        $worked = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
        return max(0.0, min(1.0, $worked / $days));
    }

    /** 查周期系数；未录入返回 null（quarterly 法专用，quarter_grade 法走主表 coef） */
    private function periodCoef(int $legacyId, string $type, string $key): ?float
    {
        $row = DB::table('payroll_period_coefs')
            ->where('staff_legacy_id', $legacyId)
            ->where('period_type', $type)
            ->where('period_key', $key)
            ->first();
        return $row ? (float)$row->coef : null;
    }
}
