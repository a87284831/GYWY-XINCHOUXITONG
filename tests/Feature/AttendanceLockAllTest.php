<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 超级管理员一键锁定/解锁所有项目考勤（POST /api/attendance/lock_all）。
 */
class AttendanceLockAllTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-11';
    private string $adminToken;
    private string $projectToken;

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9201, 'username' => 'hq_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('l', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));

        $projectId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9202, 'username' => 'proj_user', 'name' => '项目账号',
            'role' => 'project', 'project_name' => '甲项目', 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->projectToken = str_repeat('q', 64);
        Cache::put('payroll_api_token:' . $this->projectToken, $projectId, now()->addHours(8));
    }

    private function seedBlock(string $project, bool $locked, string $ym = self::YM): void
    {
        DB::table('payroll_attendance')->insert([
            'record_key' => $ym . '|' . $project, 'year_month' => $ym, 'project_name' => $project,
            'rows' => json_encode(['张三' => ['days' => array_fill(0, 31, '')]], JSON_UNESCAPED_UNICODE),
            'data' => json_encode(['order' => ['张三']], JSON_UNESCAPED_UNICODE),
            'locked' => $locked,
            'locked_at' => $locked ? now() : null,
            'locked_by' => $locked ? '旧操作人' : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedArchived(string $project, string $ym = self::YM): void
    {
        DB::table('payroll_results')->insert([
            'year_month' => $ym, 'project_name' => $project, 'staff_legacy_id' => 1,
            'row_data' => json_encode(['name' => '张三'], JSON_UNESCAPED_UNICODE), 'archived' => true,
            'is_manager_row' => false, 'is_case_row' => false, 'is_hq_row' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_admin_locks_all_projects_and_logs(): void
    {
        $this->seedBlock('甲项目', false);
        $this->seedBlock('乙项目', false);
        $this->seedBlock('丙项目', true); // 已锁定，不重复变更

        $resp = $this->postJson('/api/attendance/lock_all', ['ym' => self::YM, 'locked' => true], ['X-Token' => $this->adminToken]);
        $resp->assertOk()->assertJson(['ok' => true, 'locked' => true, 'total' => 3, 'changed' => 2]);

        $rows = DB::table('payroll_attendance')->where('year_month', self::YM)->get();
        foreach ($rows as $row) {
            $this->assertTrue((bool) $row->locked, $row->project_name . ' 应已锁定');
            $this->assertNotNull($row->locked_at);
            $this->assertNotNull($row->locked_by);
        }
        $log = DB::table('op_logs')->where('action', '考勤批量锁定')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString(self::YM, $log->detail);
    }

    public function test_admin_unlocks_all_except_archived(): void
    {
        $this->seedBlock('甲项目', true);
        $this->seedBlock('乙项目', true);
        $this->seedBlock('丙项目', true);
        $this->seedArchived('丙项目');

        $resp = $this->postJson('/api/attendance/lock_all', ['ym' => self::YM, 'locked' => false], ['X-Token' => $this->adminToken]);
        $resp->assertOk()->assertJson(['ok' => true, 'locked' => false, 'total' => 3, 'changed' => 2]);
        $this->assertSame(['丙项目'], $resp->json('archived_skipped'));

        $lockedMap = DB::table('payroll_attendance')->where('year_month', self::YM)->pluck('locked', 'project_name');
        $this->assertFalse((bool) $lockedMap['甲项目']);
        $this->assertFalse((bool) $lockedMap['乙项目']);
        $this->assertTrue((bool) $lockedMap['丙项目'], '已归档项目保持锁定');
        $this->assertNotNull(DB::table('op_logs')->where('action', '考勤批量解锁')->first());
    }

    public function test_non_admin_forbidden(): void
    {
        $this->seedBlock('甲项目', false);
        $this->postJson('/api/attendance/lock_all', ['ym' => self::YM, 'locked' => true], ['X-Token' => $this->projectToken])
            ->assertStatus(403)->assertJson(['ok' => false]);
        $this->assertFalse((bool) DB::table('payroll_attendance')->where('project_name', '甲项目')->value('locked'));
    }

    public function test_no_attendance_returns_error(): void
    {
        $this->postJson('/api/attendance/lock_all', ['ym' => self::YM, 'locked' => true], ['X-Token' => $this->adminToken])
            ->assertStatus(400)->assertJson(['ok' => false]);
    }

    public function test_invalid_month_returns_error(): void
    {
        $this->postJson('/api/attendance/lock_all', ['ym' => '2026-13', 'locked' => true], ['X-Token' => $this->adminToken])
            ->assertStatus(400)->assertJson(['ok' => false]);
    }
}
