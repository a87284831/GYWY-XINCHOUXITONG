<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 核算页「项目进度」：/api/attendance/status 需按项目返回本月工资是否已核算、是否已归档，
 * 供前端「核算项目」下拉直接标出待核算项目，避免漏算。
 */
class AttendanceStatusCalcFlagTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-10';
    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9701, 'username' => 'hq_admin_calc', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('z', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));

        DB::table('payroll_projects')->insert([
            ['name' => '甲项目', 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
            ['name' => '乙项目', 'status' => '启用', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /** 插入一条工资结果行；$manager 为真时视为管理人员行（不计入员工核算状态） */
    private function insertRow(string $project, bool $archived, bool $manager = false, string $ym = self::YM): void
    {
        static $sid = 800;
        DB::table('payroll_results')->insert([
            'year_month' => $ym, 'project_name' => $project, 'staff_legacy_id' => $sid++,
            'row_data' => json_encode(['project' => $project, 'name' => '员工', 'gross' => 1000], JSON_UNESCAPED_UNICODE),
            'archived' => $archived, 'is_manager_row' => $manager, 'is_case_row' => false, 'is_hq_row' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 取指定项目的状态节点 */
    private function projectStatus(string $project, string $ym = self::YM): array
    {
        $resp = $this->get('/api/attendance/status?ym=' . $ym, ['X-Token' => $this->adminToken]);
        $resp->assertOk();
        foreach ($resp->json('projects') as $item) {
            if ($item['project'] === $project) {
                return $item;
            }
        }
        $this->fail("项目 {$project} 未出现在 status 返回中");
    }

    public function test_project_without_payroll_rows_is_not_calculated(): void
    {
        $item = $this->projectStatus('甲项目');
        $this->assertFalse($item['calculated']);
        $this->assertSame(0, $item['calc_count']);
        $this->assertFalse($item['calc_archived']);
    }

    public function test_project_with_unarchived_rows_is_calculated_but_not_archived(): void
    {
        $this->insertRow('甲项目', false);
        $this->insertRow('甲项目', false);
        $item = $this->projectStatus('甲项目');
        $this->assertTrue($item['calculated']);
        $this->assertSame(2, $item['calc_count']);
        $this->assertFalse($item['calc_archived']);
    }

    public function test_project_is_archived_only_when_all_rows_archived(): void
    {
        $this->insertRow('甲项目', true);
        $this->assertTrue($this->projectStatus('甲项目')['calc_archived']);

        // 追加一条未归档行后不再算整体已归档
        $this->insertRow('甲项目', false);
        $this->assertFalse($this->projectStatus('甲项目')['calc_archived']);
    }

    public function test_manager_rows_do_not_count_as_staff_payroll(): void
    {
        $this->insertRow('乙项目', false, true);
        $item = $this->projectStatus('乙项目');
        $this->assertFalse($item['calculated']);
        $this->assertSame(0, $item['calc_count']);
    }

    public function test_other_month_rows_do_not_leak_into_current_month(): void
    {
        $this->insertRow('甲项目', false, false, '2026-09');
        $this->assertFalse($this->projectStatus('甲项目')['calculated']);
    }

    public function test_each_project_reports_its_own_progress(): void
    {
        $this->insertRow('甲项目', true);
        $this->assertTrue($this->projectStatus('甲项目')['calculated']);
        $this->assertFalse($this->projectStatus('乙项目')['calculated']);
    }
}
