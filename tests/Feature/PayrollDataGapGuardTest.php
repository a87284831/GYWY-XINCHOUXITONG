<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 数据缺失护栏（2026-10-01，Task 1）：
 *   - 单项基数为 0（固定月薪/基本工资只缺一项）不属于缺失，正常核算；
 *   - 两项均为 0 且有实际出勤 → 跳过核算进 missing danger（与正常人员同项目互不影响）；
 *   - 两项均为 0 但考勤表中根本无此人 → 沿用原「无考勤记录」missing info 路径。
 */
class PayrollDataGapGuardTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-07';

    private function seedRules(): void
    {
        $rules = [
            'base_salary' => ['segment_by_date' => true, 'prorate_base' => 'required'],
            'performance' => ['enabled' => true, 'probation_excluded' => true],
            'sick_pay' => ['enabled' => true, 'params' => ['factor_a' => 0.7, 'factor_b' => 0.6, 'sick_base' => 'base']],
            'meal_subsidy' => ['mode' => 'full'],
            'allowances' => ['mode' => 'full'],
            'deduction_rules' => [
                'miss_punch' => ['enabled' => true, 'first_3' => 30, 'after_3' => 50],
                'absent' => ['enabled' => true, 'multiplier' => 3],
            ],
            'tax' => ['basic_deduction' => 5000, 'cum_start' => 'jan', 'brackets' => [
                [36000, 0.03, 0], [144000, 0.1, 2520], [300000, 0.2, 16920], [420000, 0.25, 31920],
                [660000, 0.3, 52920], [960000, 0.35, 85920], [99999999999, 0.45, 181920],
            ]],
        ];
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'calc_rules.json'],
            ['payload' => json_encode(['rules' => $rules], JSON_UNESCAPED_UNICODE)]
        );
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'symbols.json'],
            ['payload' => json_encode(['items' => $this->symbols()], JSON_UNESCAPED_UNICODE)]
        );
    }

    private function symbols(): array
    {
        $def = [
            '√' => ['出勤', true, true, 1.0, '正常'],
            '休' => ['休息日', false, false, 0.0, '公休'],
        ];
        $out = [];
        foreach ($def as $sym => [$name, $req, $act, $val, $cat]) {
            $out[] = ['symbol' => $sym, 'name' => $name, 'desc' => '', 'in_required' => $req,
                'in_actual' => $act, 'value' => $val, 'category' => $cat];
        }
        return $out;
    }

    private function seedStaff(int $id, string $name, float $fixed, float $base, string $status = '正式', $personType = 'staff', ?string $resignDate = null, ?string $hireDate = '2026-01-01'): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => $id, 'name' => $name, 'project_name' => '测试项目', 'position' => '测试岗',
            'status' => $status, 'fixed_monthly' => $fixed, 'base_salary' => $base,
            'hire_date' => $hireDate, 'regular_date' => $hireDate, 'resign_date' => $resignDate,
            'deleted' => false, 'person_type' => $personType,
            'data' => json_encode([
                'salary_history' => [['effective_date' => '2026-01-01', 'fixed_monthly' => $fixed, 'base_salary' => $base, 'type' => '初始', 'note' => '']],
                'special_deductions' => [],
                'regular_date' => $hireDate ?? '', 'resign_date' => $resignDate ?? '',
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makeAtt(array $days): array
    {
        return [
            'days' => $days, 'req_attend' => null, 'act_attend' => null,
            'reward' => 0.0, 'punish' => 0.0, 'meal_sub' => 0.0, 'night_sub' => 0.0, 'title_sub' => 0.0,
            'pen' => 0.0, 'med' => 0.0, 'une' => 0.0, 'house' => 0.0, 'big' => 0.0,
            'miss_deduct' => 0.0, 'late_deduct' => 0.0, 'other_deduct' => 0.0, 'uniform_deduct' => 0.0,
            'welfare' => 0.0, 'coef' => 1, 'remark' => '',
        ];
    }

    /** 7月31天：前20天出勤 */
    private function workedDays(): array
    {
        $d = array_fill(0, 31, '休');
        for ($i = 0; $i < 20; $i++) $d[$i] = '√';
        return $d;
    }

    private function calc(array $rows, string $ym = self::YM): array
    {
        DB::table('payroll_attendance')->insert([
            'record_key' => $ym . '|测试项目', 'year_month' => $ym, 'project_name' => '测试项目',
            'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE), 'locked' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $result = (new PayrollCalculator())->calculate($ym, ['测试项目']);
        $out = [];
        foreach (DB::table('payroll_results')->where('year_month', $ym)->get() as $r) {
            $out[$r->staff_legacy_id] = json_decode($r->row_data, true);
        }
        return ['rows' => $out, 'result' => $result];
    }

    public function test_single_zero_base_with_attendance_is_calculated_normally(): void
    {
        // 仅基本工资一项为 0（固定月薪 5000）：不属于基数缺失，正常出行
        $this->seedRules();
        $this->seedStaff(1, '钱七', 5000, 0);

        $r = $this->calc(['钱七' => $this->makeAtt($this->workedDays())]);

        $this->assertSame(1, $r['result']['count']);
        $this->assertSame([], $r['result']['missing']);
        $this->assertSame([], $r['result']['warnings']);
        $this->assertArrayHasKey(1, $r['rows']);
    }

    public function test_zero_base_staff_skipped_while_normal_staff_calculated(): void
    {
        // 0/0 人员与正常人员混在同一项目：仅正常人出行，缺失者进 danger 清单
        $this->seedRules();
        $this->seedStaff(1, '孙八', 0, 0);
        $this->seedStaff(2, '李四', 6000, 5000);

        $r = $this->calc([
            '孙八' => $this->makeAtt($this->workedDays()),
            '李四' => $this->makeAtt($this->workedDays()),
        ]);

        $this->assertSame(1, $r['result']['count']);
        $this->assertCount(1, $r['result']['missing']);
        $m = $r['result']['missing'][0];
        $this->assertSame('孙八', $m['name']);
        $this->assertSame('danger', $m['level']);
        $this->assertArrayNotHasKey(1, $r['rows']);
        $this->assertArrayHasKey(2, $r['rows']);
        $this->assertSame([], $r['result']['warnings']);
    }

    public function test_zero_base_staff_without_attendance_row_keeps_info_missing(): void
    {
        // 考勤表中根本无此人：沿用原「无考勤记录」info 路径，不是 danger，也不涉薪资缺失文案
        $this->seedRules();
        $this->seedStaff(1, '周九', 0, 0);

        $r = $this->calc([]);

        $this->assertSame(0, $r['result']['count']);
        $this->assertCount(1, $r['result']['missing']);
        $m = $r['result']['missing'][0];
        $this->assertSame('周九', $m['name']);
        $this->assertSame('info', $m['level']);
        $this->assertStringContainsString('考勤', $m['reason']);
        $this->assertStringNotContainsString('薪资数据缺失', $m['reason']);
        $this->assertArrayNotHasKey(1, $r['rows']);
    }

    // ---------- 离职人员提示口径（2026-10-19，口径A） ----------

    public function test_resigned_before_month_start_not_in_missing_list(): void
    {
        // 上月已离职（resign_date < 核算月初）：不再进「考勤缺人」info 清单
        $this->seedRules();
        $this->seedStaff(1, '早离甲', 6000, 5000, '离职', 'staff', '2026-06-30');

        $r = $this->calc([]);

        $this->assertSame(0, $r['result']['count']);
        $this->assertSame([], $r['result']['missing']);
        $this->assertSame([], $r['result']['warnings']);
    }

    public function test_resigned_within_month_without_attendance_still_prompted(): void
    {
        // 当月内离职且无考勤行：仍是当月核算相关异常，保留 info 提示
        $this->seedRules();
        $this->seedStaff(1, '月中离', 6000, 5000, '离职', 'staff', '2026-07-15');

        $r = $this->calc([]);

        $this->assertCount(1, $r['result']['missing']);
        $m = $r['result']['missing'][0];
        $this->assertSame('月中离', $m['name']);
        $this->assertSame('info', $m['level']);
        $this->assertStringContainsString('离职', $m['reason']);
    }

    public function test_resigned_empty_resign_date_still_prompted(): void
    {
        // status=离职 但 resign_date 为空（钉钉历史遗留）：口径A 下不排除，仍提示；
        // 方案B（2026-10-20）文案精确化：暴露「档案缺离职日期」数据缺口，引导补录
        $this->seedRules();
        $this->seedStaff(1, '无日期', 6000, 5000, '离职');

        $r = $this->calc([]);

        $this->assertCount(1, $r['result']['missing']);
        $m = $r['result']['missing'][0];
        $this->assertSame('无日期', $m['name']);
        $this->assertSame('info', $m['level']);
        $this->assertStringContainsString('离职', $m['reason']);
        $this->assertStringContainsString('档案缺离职日期', $m['reason']);
        $this->assertStringContainsString('请补录离职日期', $m['reason']);
    }

    // ---------- 方案B（2026-10-20）：钉钉占位档案去噪 + 聚合提示 ----------

    public function test_placeholder_staff_excluded_and_aggregated_as_single_info(): void
    {
        // name='待同步' 的占位档案不逐条进 missing，聚合为 1 条含数量的 info 提示
        $this->seedRules();
        $this->seedStaff(1, '待同步', 0, 0, '离职', 'staff');
        $this->seedStaff(2, '待同步', 0, 0, '离职', 'staff');
        $this->seedStaff(3, '正常有考勤', 6000, 5000);

        $r = $this->calc(['正常有考勤' => $this->makeAtt($this->workedDays())]);

        // 正常人员正常出行；占位行逐条不出现
        $this->assertSame(1, $r['result']['count']);
        $this->assertFalse(in_array('待同步', array_column($r['result']['missing'], 'name'), true));
        // 聚合为 1 条 info，数量为 2
        $agg = array_filter($r['result']['missing'], fn ($m) => $m['name'] === '占位档案汇总');
        $this->assertCount(1, $agg);
        $m = array_values($agg)[0];
        $this->assertSame('info', $m['level']);
        $this->assertStringContainsString('2 条', $m['reason']);
        $this->assertStringContainsString('待同步', $m['reason']);
    }

    public function test_only_placeholders_yields_aggregate_info_not_empty_missing(): void
    {
        // 全部人员都是占位档案（无真实出行）时，聚合提示仍出现（不静默）
        $this->seedRules();
        $this->seedStaff(1, '待同步', 0, 0, '离职', 'staff');

        $r = $this->calc([]);

        $this->assertSame(0, $r['result']['count']);
        $this->assertCount(1, $r['result']['missing']);
        $this->assertSame('占位档案汇总', $r['result']['missing'][0]['name']);
        $this->assertSame('info', $r['result']['missing'][0]['level']);
    }

    public function test_active_staff_without_attendance_still_prompted(): void
    {
        // 在职人员无考勤行：行为不变，仍进 info 清单（防回归）
        $this->seedRules();
        $this->seedStaff(1, '在职无考勤', 6000, 5000);

        $r = $this->calc([]);

        $this->assertCount(1, $r['result']['missing']);
        $m = $r['result']['missing'][0];
        $this->assertSame('在职无考勤', $m['name']);
        $this->assertSame('info', $m['level']);
        $this->assertStringContainsString('考勤表中无此人的记录', $m['reason']);
    }

    // ---------- Task 2: 行级 warnings ----------

    public function test_net_zero_legal_produces_single_info_warning(): void
    {
        // 正常基数（6000/5000）但整月全公休（actual=0）、无扣款 → 出行 net=0
        // → 1 条 info warning，reason 同时含「实发」与「出勤」
        $this->seedRules();
        $this->seedStaff(1, '陈十', 6000, 5000);

        $r = $this->calc(['陈十' => $this->makeAtt(array_fill(0, 31, '休'))]);

        $this->assertSame(1, $r['result']['count']);
        $row = $r['rows'][1];
        $this->assertEquals(0.0, (float) $row['net']);
        $warnings = $r['result']['warnings'];
        $this->assertCount(1, $warnings);
        $w = $warnings[0];
        $this->assertSame('info', $w['level']);
        $this->assertSame('陈十', $w['name']);
        $this->assertStringContainsString('实发', $w['reason']);
        $this->assertStringContainsString('出勤', $w['reason']);
    }

    public function test_net_negative_produces_info_warning_with_negative_amount(): void
    {
        // 整月全公休 + 社保扣款 > gross → net<0；info warning reason 含负金额
        $this->seedRules();
        $this->seedStaff(1, '吴十一', 6000, 5000);

        $att = $this->makeAtt(array_fill(0, 31, '休'));
        $att['pen'] = 200.0; $att['med'] = 200.0; $att['une'] = 200.0;
        $att['house'] = 200.0; $att['big'] = 200.0;

        $r = $this->calc(['吴十一' => $att]);

        $this->assertSame(1, $r['result']['count']);
        $row = $r['rows'][1];
        $net = (float) $row['net'];
        $this->assertLessThan(0, $net, '社保扣款合计大于应发时 net 应为负');
        $warnings = $r['result']['warnings'];
        $this->assertCount(1, $warnings);
        $w = $warnings[0];
        $this->assertSame('info', $w['level']);
        $this->assertSame('吴十一', $w['name']);
        $this->assertStringContainsString('实发', $w['reason']);
        // reason 中应能解析到负号（-）；最稳妥断言含 (string)net 值前缀，如 -1000
        $negativePrefix = (string) $net;
        $this->assertStringContainsString($negativePrefix, $w['reason']);
    }

    private function seedManagerRules(): void
    {
        // 经理级季度型：季度末月缺系数 → perf_detail.error = missing_coef
        $rules = [
            'base_salary' => ['segment_by_date' => true, 'prorate_base' => 'required'],
            'performance' => ['enabled' => true, 'probation_excluded' => true],
            'pay_rules' => [
                'manager' => ['cycle' => 'quarter_grade', 'levels' => [
                    '经理级' => ['mode' => 'quarter'],
                    '主管级' => ['mode' => 'monthly'],
                    '专员级' => ['mode' => 'monthly'],
                ]],
                'hq' => ['cycle' => 'monthly', 'ratio' => 1.0],
                'staff' => ['cycle' => 'monthly', 'ratio' => 1.0],
                'case' => ['cycle' => 'monthly', 'ratio' => 1.0],
            ],
            'tax' => ['basic_deduction' => 5000, 'cum_start' => 'jan', 'brackets' => [
                [36000, 0.03, 0], [144000, 0.1, 2520], [300000, 0.2, 16920], [420000, 0.25, 31920],
                [660000, 0.3, 52920], [960000, 0.35, 85920], [99999999999, 0.45, 181920],
            ]],
        ];
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'calc_rules.json'],
            ['payload' => json_encode(['rules' => $rules], JSON_UNESCAPED_UNICODE)]
        );
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'symbols.json'],
            ['payload' => json_encode(['items' => $this->symbols()], JSON_UNESCAPED_UNICODE)]
        );
    }

    private function seedManager(int $id, string $name): void
    {
        $data = [
            'salary_history' => [[
                'effective_date' => '2025-01-01', 'fixed_monthly' => 6000, 'base_salary' => 5000,
                'type' => '初始', 'note' => '',
            ]],
            'special_deductions' => [],
            'bank_card' => '',
            'regular_date' => '2025-02-01',
            'resign_date' => '',
            'pay_grade' => '经理级',
        ];
        DB::table('payroll_staff')->insert([
            'legacy_id' => $id, 'name' => $name, 'project_name' => '测试项目', 'position' => '经理',
            'status' => '正式', 'fixed_monthly' => 6000, 'base_salary' => 5000,
            'hire_date' => '2025-01-01', 'regular_date' => '2025-02-01',
            'resign_date' => null, 'deleted' => false, 'person_type' => 'manager',
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedManagerHistory(int $staffId, string $ym): void
    {
        DB::table('payroll_results')->insert([
            'year_month' => $ym, 'staff_legacy_id' => $staffId, 'project_name' => '测试项目',
            'row_data' => json_encode(['fixed' => 6000, 'base' => 5000, 'coef' => 1.0,
                'perf_att' => 22.0, 'req_att' => 22.0], JSON_UNESCAPED_UNICODE),
            'archived' => true, 'is_manager_row' => true, 'is_case_row' => false, 'is_hq_row' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** quarter_grade 法：系数写入 payroll_results 季度末月行的 row_data.coef */
    private function seedManagerCoef(int $staffId, string $key, float $coef): void
    {
        $month = match (true) {
            str_ends_with($key, '-Q1') => substr($key, 0, 4) . '-04',
            str_ends_with($key, '-Q2') => substr($key, 0, 4) . '-07',
            str_ends_with($key, '-Q3') => substr($key, 0, 4) . '-10',
            str_ends_with($key, '-Q4') => substr($key, 0, 4) . '7-01',
            default => substr($key, 0, 4) . '-04',
        };
        // Q4/H2 归次年 1 月
        if (str_ends_with($key, '-Q4') || str_ends_with($key, '-H2')) {
            $year = (int)substr($key, 0, 4);
            $month = ($year + 1) . '-01';
        }
        DB::table('payroll_results')->updateOrInsert(
            ['year_month' => $month, 'staff_legacy_id' => $staffId, 'is_manager_row' => true],
            [
                'project_name' => '测试项目',
                'row_data' => json_encode(['coef' => $coef, 'fixed' => 6000, 'base' => 5000,
                    'perf_att' => 22, 'req_att' => 22], JSON_UNESCAPED_UNICODE),
                'archived' => false, 'is_manager_row' => true, 'is_case_row' => false, 'is_hq_row' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]
        );
    }

    private function managerFullDays(): array
    {
        $d = array_fill(0, 31, '休');
        for ($i = 1; $i <= 22; $i++) $d[$i - 1] = '√';
        return $d;
    }

    private function calcManager(string $ym, string $name): array
    {
        $rows[$name] = [
            'days' => $this->managerFullDays(), 'req_attend' => null, 'act_attend' => null,
            'reward' => 0.0, 'punish' => 0.0, 'meal_sub' => 0.0, 'night_sub' => 0.0, 'title_sub' => 0.0,
            'pen' => 0.0, 'med' => 0.0, 'une' => 0.0, 'house' => 0.0, 'big' => 0.0,
            'miss_deduct' => 0.0, 'late_deduct' => 0.0, 'other_deduct' => 0.0, 'uniform_deduct' => 0.0,
            'welfare' => 0.0, 'coef' => 1, 'remark' => '',
        ];
        DB::table('payroll_attendance')->insert([
            'record_key' => $ym . '|测试项目', 'year_month' => $ym, 'project_name' => '测试项目',
            'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return (new PayrollCalculator())->calculateManagers($ym);
    }

    public function test_perf_error_danger_warning_when_coef_missing(): void
    {
        // 经理级季度型 + 季度末月（2026-04 发 Q1）+ 不录系数 → perf_detail.error=missing_coef
        // → 出行且 warnings 含 danger 条目，reason 含「系数」
        $this->seedManagerRules();
        $this->seedManager(1, '郑十二');
        foreach (['2026-01', '2026-02', '2026-03'] as $m) $this->seedManagerHistory(1, $m);

        $result = $this->calcManager('2026-04', '郑十二');

        $this->assertSame(1, $result['count']);
        $dangers = array_values(array_filter($result['warnings'], fn($w) => $w['level'] === 'danger'));
        $this->assertNotEmpty($dangers, '缺系数应产生 danger warning');
        $matched = false;
        foreach ($dangers as $w) {
            if ($w['name'] === '郑十二' && str_contains($w['reason'], '系数')) {
                $matched = true;
                break;
            }
        }
        $this->assertTrue($matched, 'danger warning 应属于郑十二且 reason 含「系数」');
    }

    public function test_normal_performance_no_danger_warning_when_coef_set(): void
    {
        // 同上但先 seedCoef 录入季度系数 → warnings 中无 danger 条目
        // 正常出勤 net>0 时 info 也应无
        $this->seedManagerRules();
        $this->seedManager(1, '郑十二');
        foreach (['2026-01', '2026-02', '2026-03'] as $m) $this->seedManagerHistory(1, $m);
        $this->seedManagerCoef(1, '2026-Q1', 0.9);

        $result = $this->calcManager('2026-04', '郑十二');

        $this->assertSame(1, $result['count']);
        $dangers = array_values(array_filter($result['warnings'], fn($w) => $w['level'] === 'danger'));
        $this->assertSame([], $dangers, '正常绩效不应产生 danger warning');
        $infos = array_values(array_filter($result['warnings'], fn($w) => $w['level'] === 'info'));
        $this->assertSame([], $infos, '正常出勤 net>0 不应产生 info warning');
    }

    // 入职日拦截：入职晚于核算月月末 → 当月不出行，并在 missing 中列明原因；月内入职/月末入职照常出行
    public function test_staff_hired_after_month_end_is_skipped_and_listed(): void
    {
        $this->seedRules();
        $this->seedStaff(1, '次月入职', 5000, 4000, '正式', 'staff', null, '2026-08-01');
        $this->seedStaff(2, '月内入职', 5000, 4000, '正式', 'staff', null, '2026-07-15');
        $this->seedStaff(3, '月末入职', 5000, 4000, '正式', 'staff', null, '2026-07-31');

        $r = $this->calc([
            '次月入职' => $this->makeAtt($this->workedDays()),
            '月内入职' => $this->makeAtt($this->workedDays()),
            '月末入职' => $this->makeAtt($this->workedDays()),
        ]);

        $this->assertArrayNotHasKey(1, $r['rows'], '入职日晚于 2026-07-31 不得生成 7 月工资行');
        $this->assertArrayHasKey(2, $r['rows'], '月内入职应照常出行（不做按天折算）');
        $this->assertArrayHasKey(3, $r['rows'], '月末当天入职应照常出行');
        $this->assertSame(2, $r['result']['count']);

        $skip = array_values(array_filter($r['result']['missing'],
            fn($m) => $m['name'] === '次月入职' && str_contains($m['reason'], '入职日期')));
        $this->assertCount(1, $skip);
        $this->assertStringContainsString('2026-08-01', $skip[0]['reason']);
        $this->assertStringContainsString('2026-07-31', $skip[0]['reason']);
        $this->assertSame('info', $skip[0]['level']);
    }

    // 入职日为空：保持原行为照常出行，同时以 info 汇总提示补录，避免静默
    public function test_staff_without_hire_date_still_calculated_and_reported(): void
    {
        $this->seedRules();
        $this->seedStaff(1, '无入职日', 5000, 4000, '正式', 'staff', null, null);

        $r = $this->calc(['无入职日' => $this->makeAtt($this->workedDays())]);

        $this->assertArrayHasKey(1, $r['rows'], '入职日缺失不得拦截，保持原行为');
        $agg = array_values(array_filter($r['result']['missing'],
            fn($m) => $m['name'] === '入职日期缺失汇总'));
        $this->assertCount(1, $agg);
        $this->assertStringContainsString('无入职日', $agg[0]['reason']);
        $this->assertStringContainsString('补录', $agg[0]['reason']);
        $this->assertSame('info', $agg[0]['level']);
    }
}
