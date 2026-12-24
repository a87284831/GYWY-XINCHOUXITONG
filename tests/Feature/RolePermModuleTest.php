<?php

namespace Tests\Feature;

use App\Services\AppModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 权限配置只保留实际实现的模块：
 *  1. 权限树不再包含已下线的 6 个模块（合同/行政/房产/安保/保洁绿化/公告通知）
 *  2. 角色接口读出的权限点会剔除旧模块残留
 *  3. 保存角色时同样剔除，不再写回无效权限
 */
class RolePermModuleTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $id = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9101, 'username' => 'perm_admin', 'name' => '权限管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('b', 64);
        Cache::put('payroll_api_token:' . $this->token, $id, now()->addHours(8));
    }

    public function test_tree_keeps_only_implemented_modules(): void
    {
        $keys = array_column(AppModules::tree(), 'key');
        $this->assertSame(['hr', 'maintain', 'parking', 'purchase', 'finance', 'report', 'setting'], $keys);
        foreach (['contract', 'admin', 'property', 'security', 'cleaning', 'notice'] as $gone) {
            $this->assertNotContains($gone, $keys, "已下线模块不应出现在权限树：{$gone}");
        }
    }

    public function test_roles_api_filters_stale_perms(): void
    {
        DB::table('payroll_roles')->insert([
            'role_key' => 'proj_mgr', 'name' => '项目经理', 'scope' => 'project',
            'permissions' => json_encode(['purchase_view', 'security_view', 'notice_manage', 'attendance'], JSON_UNESCAPED_UNICODE),
            'data' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $resp = $this->getJson('/api/roles', ['X-Token' => $this->token]);
        $resp->assertOk();
        $this->assertCount(7, $resp->json('app_modules'));
        $role = null;
        foreach ($resp->json('roles') as $r) {
            if (($r['id'] ?? '') === 'proj_mgr') { $role = $r; break; }
        }
        $this->assertNotNull($role, '应返回新增的角色');
        $perms = $role['perms'];
        sort($perms);
        $this->assertSame(['attendance', 'purchase_view'], $perms, '旧模块权限应被剔除');
    }

    public function test_save_roles_drops_stale_perms(): void
    {
        $resp = $this->postJson('/api/roles/save', [
            'roles' => [[
                'id' => 'proj_mgr', 'name' => '项目经理', 'scope' => 'project',
                'perms' => ['purchase_view', 'cleaning_manage', 'invoice_review', 'cleaning_manage'],
            ]],
        ], ['X-Token' => $this->token]);
        $resp->assertOk();

        $row = DB::table('payroll_roles')->where('role_key', 'proj_mgr')->first();
        $saved = json_decode($row->permissions, true);
        sort($saved);
        $this->assertSame(['invoice_review', 'purchase_view'], $saved, '保存时应剔除旧模块权限并去重');
    }
}
