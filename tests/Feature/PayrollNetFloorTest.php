<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 实发工资 0 下限保护（2026-12-16 口径）：
 *  - 核算时实发算出负数 → 一律落库 0，核算结果给「已按 0 处理」提示，行照常生成
 *  - 微调重算/个税补差把实发算成负数 → 同样落库 0，接口回传 net_floored_raw
 *  - 实发为正时不受影响，原有勾稽不变
 */
class PayrollNetFloorTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-07';
    private const PROJ = '测试项目';
    private const NORMAL = '正常人';
    private const NEGATIVE = '高社保人';

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9101, 'username' => 'hq_admin_floor', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('f', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));
        $this->seedBase();
    }

    private function seedBase(): void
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
            ['payload' => json_encode(['items' => [
                ['symbol' => '√', 'name' => '出勤', 'desc' => '', 'in_required' => true, 'in_actual' => true, 'value' => 1.0, 'category' => '正常'],
                ['symbol' => '休', 'name' => '休息日', 'desc' => '', 'in_required' => false, 'in_actual' => false, 'value' => 0.0, 'category' => '公休'],
            ]], JSON_UNESCAPED_UNICODE)]
        );
        DB::table('payroll_projects')->insert([
            ['name' => self::PROJ, 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 正常人：应发远大于社保，实发为正
        $this->seedStaff(2, self::NORMAL, 6000, 5000);
        // 高社保人：固定月薪很低但社保按高档扣，应发不足以覆盖社保 → 实发为负
        $this->seedStaff(3, self::NEGATIVE, 1000, 1000);
    }

    private function seedStaff(int $legacyId, string $name, float $fixed, float $base): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => $legacyId, 'name' => $name, 'project_name' => self::PROJ, 'position' => '测试岗',
            'status' => '正式', 'fixed_monthly' => $fixed, 'base_salary' => $base,
            'hire_date' => '2026-01-01', 'resign_date' => null,
            'deleted' => false, 'person_type' => 'staff',
            'data' => json_encode([
                'salary_history' => [['effective_date' => '2026-01-01', 'fixed_monthly' => $fixed, 'base_salary' => $base, 'type' => '初始', 'note' => '']],
                'special_deductions' => [], 'regular_date' => '', 'resign_date' => '',
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $d = array_fill(0, 31, '休');
        for ($i = 0; $i < 20; $i++) $d[$i] = '√';
        // 给高社保人挂一笔远超应发的养老保险，制造负数实发
        $isNegative = $legacyId === 3;
        $att = ['days' => $d, 'req_attend' => null, 'act_attend' => null,
            'reward' => 0.0, 'punish' => 0.0, 'meal_sub' => 0.0, 'night_sub' => 0.0, 'title_sub' => 0.0,
            'pen' => $isNegative ? 50000.0 : 0.0, 'med' => 0.0, 'une' => 0.0, 'house' => 0.0, 'big' => 0.0,
            'miss_deduct' => 0.0, 'late_deduct' => 0.0, 'other_deduct' => 0.0, 'uniform_deduct' => 0.0,
            'welfare' => 0.0, 'coef' => null, 'remark' => ''];

        $existing = DB::table('payroll_attendance')->where('record_key', self::YM . '|' . self::PROJ)->first();
        $rows = $existing ? (json_decode((string) $existing->rows, true) ?: []) : [];
        $rows[$name] = $att;
        DB::table('payroll_attendance')->updateOrInsert(
            ['record_key' => self::YM . '|' . self::PROJ],
            ['year_month' => self::YM, 'project_name' => self::PROJ,
             'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE), 'locked' => true,
             'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function rowFromDb(int $staffId): array
    {
        return json_decode((string) DB::table('payroll_results')
            ->where('year_month', self::YM)->where('staff_legacy_id', $staffId)->value('row_data'), true) ?: [];
    }

    public function test_calc_negative_net_is_floored_to_zero_with_notice(): void
    {
        $result = (new \App\Services\PayrollCalculator())->calculate(self::YM, [self::PROJ]);

        $row = $this->rowFromDb(3);
        $this->assertSame(0.0, (float) $row['net'], '负数实发必须按 0 落库');
        // 应发与社保保持原值，仅实发被兜底
        $this->assertGreaterThan(0.0, (float) $row['soc_total']);

        $hit = collect($result['warnings'] ?? [])->first(
            fn ($w) => ($w['name'] ?? '') === self::NEGATIVE && str_contains((string) ($w['reason'] ?? ''), '已按 0 处理')
        );
        $this->assertNotNull($hit, '核算结果需提示该员工实发负数已按 0 处理');
    }

    public function test_calc_positive_net_is_untouched(): void
    {
        (new \App\Services\PayrollCalculator())->calculate(self::YM, [self::PROJ]);
        $row = $this->rowFromDb(2);
        $this->assertGreaterThan(0.0, (float) $row['net']);
    }

    public function test_adjust_floored_negative_net_returns_raw_value(): void
    {
        (new \App\Services\PayrollCalculator())->calculate(self::YM, [self::PROJ]);

        $resp = $this->postJson('/api/payroll/adjust', [
            'ym' => self::YM, 'staff_id' => 2, 'fields' => ['tax_diff' => -99999], 'reason' => '测试负数兜底',
        ], ['X-Token' => $this->adminToken])->assertOk();

        $this->assertSame(0.0, (float) $resp->json('row')['net'], '微调后实发不得为负');
        $this->assertNotNull($resp->json('net_floored_raw'), '需回传被置 0 的原始负值');
        $this->assertLessThan(0.0, (float) $resp->json('net_floored_raw'));
        $this->assertSame(0.0, (float) $this->rowFromDb(2)['net']);
    }

    public function test_adjust_positive_net_returns_null_floor_raw(): void
    {
        (new \App\Services\PayrollCalculator())->calculate(self::YM, [self::PROJ]);

        $resp = $this->postJson('/api/payroll/adjust', [
            'ym' => self::YM, 'staff_id' => 2, 'fields' => ['tax_diff' => 100], 'reason' => '正常补差',
        ], ['X-Token' => $this->adminToken])->assertOk();

        $this->assertNull($resp->json('net_floored_raw'));
        $this->assertGreaterThan(0.0, (float) $resp->json('row')['net']);
    }
}
