<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 接口权限点校验（requirePerm）：
 *  1. 无权限点的角色：导出/工资接口一律 403
 *  2. 有对应权限点的角色：正常放行
 *  3. admin 不受权限点限制
 *  4. 观察模式（PAYROLL_PERM_ENFORCE=false）：只记日志不拦截
 *  5. 项目账号角色带权限点时照常可用（对齐生产真实配置）
 */
class PermEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;
    private string $viewerToken;
    private string $exporterToken;
    private string $projToken;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('payroll_roles')->insert([
            ['role_key' => 'viewer', 'name' => '考勤报表员', 'scope' => 'all',
             'permissions' => json_encode(['attendance_report']), 'data' => null, 'created_at' => now(), 'updated_at' => now()],
            ['role_key' => 'exporter', 'name' => '导出专员', 'scope' => 'all',
             'permissions' => json_encode(['export']), 'data' => null, 'created_at' => now(), 'updated_at' => now()],
            ['role_key' => 'proj', 'name' => '薪酬项目账号', 'scope' => 'project',
             'permissions' => json_encode(['export', 'payroll', 'attendance']), 'data' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->adminToken    = $this->makeAccount(9101, 'perm_admin', 'admin', null);
        $this->viewerToken   = $this->makeAccount(9102, 'viewer', 'viewer', null);
        $this->exporterToken = $this->makeAccount(9103, 'exporter', 'exporter', null);
        $this->projToken     = $this->makeAccount(9104, 'proj', 'proj', '甲项目');
    }

    private function makeAccount(int $legacyId, string $username, string $role, ?string $project): string
    {
        $id = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => $legacyId, 'username' => $username, 'name' => $username,
            'role' => $role, 'project_name' => $project, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = substr(hash('sha256', 'perm_' . $username), 0, 64);
        Cache::put('payroll_api_token:' . $token, $id, now()->addHours(8));
        return $token;
    }

    public function test_low_privilege_role_is_blocked(): void
    {
        $this->get('/api/export/mode', ['X-Token' => $this->viewerToken])
            ->assertStatus(403)->assertJson(['ok' => false, 'error' => '无权限执行该操作']);
        $this->get('/api/payroll?ym=2026-10', ['X-Token' => $this->viewerToken])
            ->assertStatus(403)->assertJson(['ok' => false, 'error' => '无权限执行该操作']);
        $this->get('/api/summary?ym=2026-10', ['X-Token' => $this->viewerToken])
            ->assertStatus(403);
        $this->get('/api/payroll/annual?year=2026', ['X-Token' => $this->viewerToken])
            ->assertStatus(403);
    }

    public function test_role_with_matching_perm_is_allowed(): void
    {
        $this->get('/api/export/mode', ['X-Token' => $this->exporterToken])->assertOk();
    }

    public function test_admin_passes_without_perm_entries(): void
    {
        $this->get('/api/export/mode', ['X-Token' => $this->adminToken])->assertOk();
        $this->get('/api/payroll?ym=2026-10', ['X-Token' => $this->adminToken])->assertOk();
    }

    public function test_project_account_with_perms_keeps_working(): void
    {
        // 生产真实配置：薪酬项目账号角色带 export/payroll，权限校验不得影响其正常使用
        $this->get('/api/export/mode', ['X-Token' => $this->projToken])->assertOk();
    }

    public function test_observe_mode_logs_instead_of_blocking(): void
    {
        putenv('PAYROLL_PERM_ENFORCE=false');
        $_ENV['PAYROLL_PERM_ENFORCE'] = 'false';
        $_SERVER['PAYROLL_PERM_ENFORCE'] = 'false';
        try {
            $this->get('/api/export/mode', ['X-Token' => $this->viewerToken])->assertOk();
        } finally {
            putenv('PAYROLL_PERM_ENFORCE');
            unset($_ENV['PAYROLL_PERM_ENFORCE'], $_SERVER['PAYROLL_PERM_ENFORCE']);
        }
    }
}
