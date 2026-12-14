<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 薪资历史 0 基线导致基本工资/绩效静默为 0 的回归保护（2026-12-14 日照蓝钻庄园 10 月案例）。
 *
 * 1. 首次录入薪酬（变更前 fixed/base 均为 0）不得再补 0 基线，生效日提前到入职日；
 *    否则「入职日 0 元段 + 同步当月 1 号真实值」会让同步月之前每月都算 0。
 * 2. 历史脏数据（0 基线段仍存在）核算时必须给出 danger 提示，不得静默出 0。
 */
class PayrollSalaryHistoryZeroTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-10';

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
        $def = [
            '√' => ['出勤', true, true, 1.0, '正常'],
            '休' => ['休息日', false, false, 0.0, '公休'],
        ];
        $items = [];
        foreach ($def as $sym => [$name, $req, $act, $val, $cat]) {
            $items[] = ['symbol' => $sym, 'name' => $name, 'desc' => '', 'in_required' => $req,
                'in_actual' => $act, 'value' => $val, 'category' => $cat];
        }
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'symbols.json'],
            ['payload' => json_encode(['items' => $items], JSON_UNESCAPED_UNICODE)]
        );
    }

    public function test_first_salary_entry_does_not_create_zero_baseline(): void
    {
        // 首次录入薪酬：旧值 0/0，同步发生在 11 月（生效日 2026-11-01）
        $history = PayrollCalculator::appendSalarySegment(
            [], '2026-06-02', 0.0, 0.0, '2026-11-01', 2200.0, 1980.0,
            ['type' => '调薪', 'note' => '钉钉花名册同步']
        );

        $this->assertCount(1, $history, '首次录入不应再补 0 基线');
        $this->assertSame('2026-06-02', substr((string)$history[0]['effective_date'], 0, 10), '生效日应提前到入职日');
        $this->assertEqualsWithDelta(2200.0, (float)$history[0]['fixed_monthly'], 0.001);
        $this->assertEqualsWithDelta(1980.0, (float)$history[0]['base_salary'], 0.001);
    }

    public function test_existing_salary_change_still_appends_baseline(): void
    {
        // 已有真实旧值时保持原行为：补入职日基线 + 新生效段
        $history = PayrollCalculator::appendSalarySegment(
            [], '2026-01-05', 3000.0, 2400.0, '2026-03-01', 3500.0, 2800.0,
            ['type' => '调薪', 'note' => '钉钉花名册同步']
        );

        $this->assertCount(2, $history);
        $this->assertSame('2026-01-05', substr((string)$history[0]['effective_date'], 0, 10));
        $this->assertEqualsWithDelta(2400.0, (float)$history[0]['base_salary'], 0.001);
        $this->assertSame('2026-03-01', substr((string)$history[1]['effective_date'], 0, 10));
        $this->assertEqualsWithDelta(2800.0, (float)$history[1]['base_salary'], 0.001);
    }

    public function test_zero_segment_calc_raises_danger_warning(): void
    {
        $this->seedRules();

        $days = array_fill(0, 31, '休');
        for ($i = 0; $i < 24; $i++) { $days[$i] = '√'; }

        DB::table('payroll_staff')->insert([
            'legacy_id' => 9001, 'name' => '零基线员工', 'project_name' => '测试项目', 'position' => '保洁',
            'status' => '正式', 'fixed_monthly' => 2200, 'base_salary' => 1980,
            'hire_date' => '2026-06-02', 'regular_date' => '2026-07-01', 'resign_date' => null,
            'dept_path' => '测试项目/客服部', 'deleted' => false, 'person_type' => 'staff',
            'data' => json_encode([
                'salary_history' => [
                    ['effective_date' => '2026-06-01', 'fixed_monthly' => 0, 'base_salary' => 0,
                        'type' => '入职定薪', 'note' => '系统补全薪资基线'],
                    ['effective_date' => '2026-11-01', 'fixed_monthly' => 2200, 'base_salary' => 1980,
                        'type' => '调薪', 'note' => '钉钉花名册同步'],
                ],
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|测试项目', 'year_month' => self::YM, 'project_name' => '测试项目',
            'rows' => json_encode(['零基线员工' => [
                'days' => $days, 'req_attend' => 24, 'act_attend' => 24,
                'reward' => 0.0, 'punish' => 0.0, 'meal_sub' => 0.0, 'night_sub' => 0.0, 'title_sub' => 0.0,
                'pen' => 0.0, 'med' => 0.0, 'une' => 0.0, 'house' => 0.0, 'big' => 0.0,
                'miss_deduct' => 0.0, 'late_deduct' => 0.0, 'other_deduct' => 0.0, 'uniform_deduct' => 0.0,
                'welfare' => 0.0, 'coef' => 1, 'remark' => '',
            ]], JSON_UNESCAPED_UNICODE),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = (new PayrollCalculator())->calculate(self::YM, ['测试项目']);

        $row = DB::table('payroll_results')->where('year_month', self::YM)
            ->where('staff_legacy_id', 9001)->first();
        $this->assertNotNull($row, '有出勤且档案有薪酬，必须生成工资行（不跳过）');
        $data = json_decode($row->row_data, true);
        $this->assertEqualsWithDelta(0.0, (float)$data['base_pay'], 0.001, '0 基线段导致基本工资为 0');
        $this->assertEqualsWithDelta(24.0, (float)$data['act_att'], 0.001);

        $hit = false;
        foreach ($result['warnings'] as $w) {
            if (str_contains((string)$w['reason'], '本月薪资生效分段为0') && $w['level'] === 'danger') {
                $hit = true;
                break;
            }
        }
        $this->assertTrue($hit, '0 基线段必须进 danger 提示，不得静默出 0');
    }
}
