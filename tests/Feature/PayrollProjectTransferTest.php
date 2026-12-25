<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * 同月人员跨项目调动后的重算保护：
 *  1. 调到新项目后重算：先清原项目残留行，不再撞 (year_month, staff_legacy_id) 唯一键，全月仅一行
 *  2. 调出后重算原项目：被移除的人进 removed 提示，不再静默丢行
 *  3. 原项目行已归档锁定：抛中文业务错误，不裸 SQL、不动归档行
 */
class PayrollProjectTransferTest extends TestCase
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
                'late_early' => ['enabled' => true, 'per_time' => 30],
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
            '缺' => ['缺卡', true, true, 1.0, '缺卡'],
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

    private function seedStaff(int $id, string $name, string $project): void
    {
        DB::table('payroll_staff')->insert([
            'legacy_id' => $id, 'name' => $name, 'project_name' => $project, 'position' => '测试岗',
            'status' => '正式', 'fixed_monthly' => 6000, 'base_salary' => 5000,
            'hire_date' => '2026-07-01', 'regular_date' => '2026-07-01',
            'resign_date' => null, 'deleted' => false, 'person_type' => 'staff',
            'data' => json_encode([
                'salary_history' => [['effective_date' => '2026-07-01', 'fixed_monthly' => 6000, 'base_salary' => 5000, 'type' => '初始', 'note' => '']],
                'special_deductions' => [], 'bank_card' => '', 'regular_date' => '2026-07-01', 'resign_date' => '',
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function makeAtt(int $staffId): array
    {
        $days = array_fill(0, 31, '休');
        for ($i = 1; $i <= 22; $i++) $days[$i - 1] = '√';
        return [
            'staff_id' => $staffId, 'days' => $days, 'req_attend' => 22, 'act_attend' => 22, 'coef' => 1,
            'reward' => 0.0, 'punish' => 0.0, 'meal_sub' => 0.0, 'night_sub' => 0.0, 'title_sub' => 0.0,
            'pen' => 0.0, 'med' => 0.0, 'une' => 0.0, 'house' => 0.0, 'big' => 0.0,
            'miss_deduct' => 0.0, 'late_deduct' => 0.0, 'other_deduct' => 0.0, 'uniform_deduct' => 0.0,
            'welfare' => 0.0, 'remark' => '',
        ];
    }

    private function seedAttendance(string $project, array $rows): void
    {
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|' . $project, 'year_month' => self::YM, 'project_name' => $project,
            'rows' => json_encode($rows, JSON_UNESCAPED_UNICODE),
            'data' => json_encode(['order' => array_keys($rows)], JSON_UNESCAPED_UNICODE),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_recalc_new_project_after_transfer_keeps_single_row(): void
    {
        $this->seedRules();
        $this->seedStaff(1, '张三', '甲项目');
        $this->seedAttendance('甲项目', ['张三' => $this->makeAtt(1)]);
        (new PayrollCalculator())->calculate(self::YM, ['甲项目']);
        $this->assertSame(1, DB::table('payroll_results')->where('year_month', self::YM)->count());

        // 调到乙项目后重算乙项目：原甲项目残留行应被清理，不再撞唯一键
        DB::table('payroll_staff')->where('legacy_id', 1)->update(['project_name' => '乙项目']);
        $this->seedAttendance('乙项目', ['张三' => $this->makeAtt(1)]);
        $result = (new PayrollCalculator())->calculate(self::YM, ['乙项目']);

        $rows = DB::table('payroll_results')->where('year_month', self::YM)->get();
        $this->assertSame(1, $result['count']);
        $this->assertSame(1, $rows->count(), '全月只能有一行，且不能抛唯一键冲突');
        $this->assertSame('乙项目', $rows->first()->project_name);
    }

    public function test_recalc_old_project_reports_removed_people(): void
    {
        $this->seedRules();
        $this->seedStaff(1, '张三', '甲项目');
        $this->seedStaff(2, '李四', '甲项目');
        $this->seedAttendance('甲项目', ['张三' => $this->makeAtt(1), '李四' => $this->makeAtt(2)]);
        (new PayrollCalculator())->calculate(self::YM, ['甲项目']);
        $this->assertSame(2, DB::table('payroll_results')->where('year_month', self::YM)->count());

        // 张三调出后重算甲项目：李四正常算，张三的行被移除且必须出现在 removed 提示里
        DB::table('payroll_staff')->where('legacy_id', 1)->update(['project_name' => '乙项目']);
        $result = (new PayrollCalculator())->calculate(self::YM, ['甲项目']);

        $names = array_column($result['removed'], 'name');
        $this->assertContains('张三', $names, '被移除的人必须给出提示，避免漏发');
        $this->assertSame(1, $result['count']);
        $remaining = DB::table('payroll_results')->where('year_month', self::YM)->get();
        $this->assertSame(1, $remaining->count());
        $this->assertSame('李四', json_decode($remaining->first()->row_data, true)['name']);
    }

    public function test_recalc_with_archived_residual_throws_friendly_error(): void
    {
        $this->seedRules();
        $this->seedStaff(1, '张三', '甲项目');
        $this->seedAttendance('甲项目', ['张三' => $this->makeAtt(1)]);
        (new PayrollCalculator())->calculate(self::YM, ['甲项目']);
        DB::table('payroll_results')->where('year_month', self::YM)->update(['archived' => true]);

        DB::table('payroll_staff')->where('legacy_id', 1)->update(['project_name' => '乙项目']);
        $this->seedAttendance('乙项目', ['张三' => $this->makeAtt(1)]);

        try {
            (new PayrollCalculator())->calculate(self::YM, ['乙项目']);
            $this->fail('原项目已归档时必须抛业务异常，而不是裸 SQL 或静默覆盖');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('已归档锁定', $e->getMessage());
            $this->assertStringContainsString('张三', $e->getMessage());
        }
        // 归档行原样保留，未被覆盖
        $row = DB::table('payroll_results')->where('year_month', self::YM)->first();
        $this->assertSame('甲项目', $row->project_name);
        $this->assertTrue((bool) $row->archived);
    }
}
