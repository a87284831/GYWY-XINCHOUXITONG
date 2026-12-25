<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 月度绩效系数未录入提示（2026-12-25）：
 *  - 系数列为空：绩效按 0 计（不阻断），但必须进 warnings 提示，避免漏填无人察觉
 *  - 系数填 0：视为"有意为 0"，不提示
 *  - 系数填 1：正常发绩效，不提示
 */
class PerfCoefWarningTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-10';

    protected function setUp(): void
    {
        parent::setUp();
        $rules = [
            'base_salary' => ['segment_by_date' => true, 'prorate_base' => 'required'],
            'performance' => ['enabled' => true, 'probation_excluded' => true],
            'meal_subsidy' => ['mode' => 'full'],
            'allowances' => ['mode' => 'full'],
            'deduction_rules' => [
                'miss_punch' => ['enabled' => true, 'first_3' => 30, 'after_3' => 50],
                'late_early' => ['enabled' => true, 'per_time' => 30],
                'absent' => ['enabled' => true, 'multiplier' => 3],
            ],
            'tax' => ['basic_deduction' => 5000, 'cum_start' => 'jan', 'brackets' => [
                [36000, 0.03, 0], [144000, 0.1, 2520], [300000, 0.2, 16920],
            ]],
        ];
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'calc_rules.json'],
            ['payload' => json_encode(['rules' => $rules], JSON_UNESCAPED_UNICODE)]
        );
        $symbols = [
            ['symbol' => '√', 'name' => '出勤', 'desc' => '', 'in_required' => true, 'in_actual' => true, 'value' => 1.0, 'category' => '正常'],
            ['symbol' => '休', 'name' => '休息日', 'desc' => '', 'in_required' => false, 'in_actual' => false, 'value' => 0.0, 'category' => '公休'],
        ];
        DB::table('legacy_json_snapshots')->updateOrInsert(
            ['file_name' => 'symbols.json'],
            ['payload' => json_encode(['items' => $symbols], JSON_UNESCAPED_UNICODE)]
        );
        DB::table('payroll_staff')->insert([
            'legacy_id' => 1, 'name' => '张三', 'project_name' => '测试项目', 'position' => '测试岗',
            'status' => '正式', 'fixed_monthly' => 6000, 'base_salary' => 5000,
            'hire_date' => '2026-07-01', 'regular_date' => '2026-07-01', 'resign_date' => null,
            'deleted' => false, 'person_type' => 'staff',
            'data' => json_encode([
                'salary_history' => [['effective_date' => '2026-07-01', 'fixed_monthly' => 6000, 'base_salary' => 5000, 'type' => '初始', 'note' => '']],
                'special_deductions' => [], 'regular_date' => '2026-07-01', 'resign_date' => '',
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array|null $coef null = 列缺失（未录入） */
    private function seedAttendance(?float $coef): void
    {
        $days = array_fill(0, 31, '休');
        for ($i = 1; $i <= 22; $i++) $days[$i - 1] = '√';
        $row = [
            'staff_id' => 1, 'days' => $days, 'req_attend' => 22, 'act_attend' => 22,
            'reward' => 0.0, 'punish' => 0.0, 'meal_sub' => 0.0, 'night_sub' => 0.0, 'title_sub' => 0.0,
            'pen' => 0.0, 'med' => 0.0, 'une' => 0.0, 'house' => 0.0, 'big' => 0.0,
            'miss_deduct' => 0.0, 'late_deduct' => 0.0, 'other_deduct' => 0.0, 'uniform_deduct' => 0.0,
            'welfare' => 0.0, 'remark' => '',
        ];
        if ($coef !== null) $row['coef'] = $coef;
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|测试项目', 'year_month' => self::YM, 'project_name' => '测试项目',
            'rows' => json_encode(['张三' => $row], JSON_UNESCAPED_UNICODE),
            'data' => json_encode(['order' => ['张三']], JSON_UNESCAPED_UNICODE),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function calc(): array
    {
        return (new PayrollCalculator())->calculate(self::YM, ['测试项目']);
    }

    private function coefWarnings(array $result): array
    {
        return array_values(array_filter($result['warnings'], fn ($w) => str_contains($w['reason'], '绩效系数未录入')));
    }

    public function test_missing_coef_warns_but_still_generates_row(): void
    {
        $this->seedAttendance(null);
        $result = $this->calc();

        $this->assertSame(1, $result['count'], '缺系数不阻断核算，行照常生成');
        $warnings = $this->coefWarnings($result);
        $this->assertCount(1, $warnings);
        $this->assertSame('张三', $warnings[0]['name']);
        $this->assertSame('info', $warnings[0]['level']);

        $row = json_decode((string) DB::table('payroll_results')->where('year_month', self::YM)->value('row_data'), true);
        $this->assertEquals(0, (float) $row['perf_pay'], '缺系数绩效仍按 0 计');
    }

    public function test_explicit_zero_coef_does_not_warn(): void
    {
        $this->seedAttendance(0.0);
        $result = $this->calc();
        $this->assertCount(0, $this->coefWarnings($result), '填 0 属于有意为 0，不应提示');
    }

    public function test_normal_coef_does_not_warn(): void
    {
        $this->seedAttendance(1.0);
        $result = $this->calc();
        $this->assertCount(0, $this->coefWarnings($result));
        $row = json_decode((string) DB::table('payroll_results')->where('year_month', self::YM)->value('row_data'), true);
        $this->assertEquals(1000, (float) $row['perf_pay'], '系数 1 时绩效 = 满勤基数 1000');
    }
}
