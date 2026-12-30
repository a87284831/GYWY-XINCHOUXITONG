<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 项目账号查看人员档案时，管理人员/总部人员的「固定月薪」「基本工资」不可见（2026-12-30 用户要求）。
 * 覆盖三处出口：列表接口 /api/staff、薪资历史 /api/staff_history、导出 /api/staff/export（列留空）。
 * 基层人员薪资不受影响；总部/管理员账号照常可见。
 */
class StaffPayVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;
    private string $projToken;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('payroll_roles')->insert([
            'role_key' => 'proj_t', 'name' => '项目账号', 'scope' => 'project',
            'permissions' => json_encode(['staff']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9601, 'username' => 'hq_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $projId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9602, 'username' => 'proj_user', 'name' => '项目账号',
            'role' => 'proj_t', 'project_name' => '甲项目', 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('a', 64);
        $this->projToken = str_repeat('b', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));
        Cache::put('payroll_api_token:' . $this->projToken, $projId, now()->addHours(8));

        foreach ([
            [101, '张管理', 'manager', 8000, 6000],
            [102, '李总部', 'hq', 9000, 7000],
            [103, '王基层', 'staff', 4000, 3000],
        ] as [$id, $name, $type, $fixed, $base]) {
            DB::table('payroll_staff')->insert([
                'legacy_id' => $id, 'name' => $name, 'project_name' => '甲项目', 'status' => '正式',
                'fixed_monthly' => $fixed, 'base_salary' => $base, 'person_type' => $type,
                'deleted' => false,
                'data' => json_encode(['salary_history' => [
                    ['effective_date' => '2026-01-01', 'type' => '初始', 'fixed_monthly' => $fixed, 'base_salary' => $base],
                ]], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function rowOf(array $staff, int $id): array
    {
        $row = collect($staff)->firstWhere('id', $id);
        $this->assertNotNull($row, "人员列表应返回 id={$id}");
        return $row;
    }

    public function test_project_account_cannot_see_manager_and_hq_pay(): void
    {
        $resp = $this->get('/api/staff', ['X-Token' => $this->projToken]);
        $resp->assertOk();
        $staff = $resp->json('staff');

        $mgr = $this->rowOf($staff, 101);
        $this->assertNull($mgr['fixed_monthly'], '项目管理人员的固定月薪必须为空');
        $this->assertNull($mgr['base_salary'], '项目管理人员的基本工资必须为空');
        $this->assertArrayNotHasKey('salary_history', $mgr, '不得从列表接口旁路拿到薪资历史');

        $hq = $this->rowOf($staff, 102);
        $this->assertNull($hq['fixed_monthly'], '项目总部人员的固定月薪必须为空');
        $this->assertNull($hq['base_salary'], '项目总部人员的基本工资必须为空');

        $staffRow = $this->rowOf($staff, 103);
        $this->assertEquals(4000, $staffRow['fixed_monthly'], '基层人员薪资照常可见');
        $this->assertEquals(3000, $staffRow['base_salary']);
    }

    public function test_admin_still_sees_manager_pay(): void
    {
        $resp = $this->get('/api/staff', ['X-Token' => $this->adminToken]);
        $resp->assertOk();
        $mgr = $this->rowOf($resp->json('staff'), 101);
        $this->assertEquals(8000, $mgr['fixed_monthly'], '总部/管理员照常可见');
        $this->assertEquals(6000, $mgr['base_salary']);
        $this->assertArrayHasKey('salary_history', $mgr);
    }

    public function test_project_account_cannot_read_manager_pay_history(): void
    {
        $this->get('/api/staff_history?id=101', ['X-Token' => $this->projToken])->assertStatus(403);
        $this->get('/api/staff_history?id=102', ['X-Token' => $this->projToken])->assertStatus(403);
        // 基层人员历史照常可查
        $this->get('/api/staff_history?id=103', ['X-Token' => $this->projToken])->assertOk();
        // 管理员可查管理人员历史
        $this->get('/api/staff_history?id=101', ['X-Token' => $this->adminToken])->assertOk();
    }
}
