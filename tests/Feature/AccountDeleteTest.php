<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 账号管理「删除账号」（2026-12-31）：
 * - 管理员可删除项目账号，记录消失、旧令牌立即失效；
 * - 不能删除当前登录账号、不能删除 admin 内置账号；
 * - 非管理员无权删除。
 */
class AccountDeleteTest extends TestCase
{
    use RefreshDatabase;

    private int $adminId;
    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('payroll_roles')->insert([
            ['role_key' => 'admin', 'name' => '管理员', 'scope' => 'all',
                'permissions' => json_encode(['*']), 'created_at' => now(), 'updated_at' => now()],
            ['role_key' => 'custom_proj', 'name' => '薪酬项目账号', 'scope' => 'project',
                'permissions' => json_encode(['staff_view']), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 1, 'username' => 'admin', 'name' => '管理员', 'role' => 'admin',
            'password_hash' => 'x', 'data' => '{}', 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('a', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $this->adminId, now()->addHours(2));
    }

    private function seedAccount(int $legacyId, string $username, string $role): void
    {
        DB::table('payroll_accounts')->insert([
            'legacy_id' => $legacyId, 'username' => $username, 'name' => $username,
            'role' => $role, 'project_name' => $role === 'admin' ? null : '罗庄祥云大院',
            'password_hash' => 'x', 'data' => '{}', 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_admin_can_delete_project_account_and_its_token_dies(): void
    {
        $this->seedAccount(4, 'lixijuan', 'custom_proj');
        $victimToken = str_repeat('v', 64);
        $victimId = (int) DB::table('payroll_accounts')->where('username', 'lixijuan')->value('id');
        Cache::put('payroll_api_token:' . $victimToken, $victimId, now()->addHours(2));
        $this->getJson('/api/init', ['X-Token' => $victimToken])->assertOk();

        $this->postJson('/api/users/delete', ['id' => 4], ['X-Token' => $this->adminToken])->assertOk();

        $this->assertSame(0, DB::table('payroll_accounts')->where('legacy_id', 4)->count(), '账号记录应被删除');
        // 已发放的令牌立即失效（每次请求按 id 查库）
        $this->getJson('/api/init', ['X-Token' => $victimToken])->assertStatus(401);
        $list = $this->getJson('/api/users', ['X-Token' => $this->adminToken])->assertOk()->json('users');
        $this->assertNotContains('lixijuan', array_column($list, 'username'));
    }

    public function test_cannot_delete_self(): void
    {
        $this->postJson('/api/users/delete', ['id' => 1], ['X-Token' => $this->adminToken])
            ->assertStatus(400);
        $this->assertSame(1, DB::table('payroll_accounts')->where('legacy_id', 1)->count());
    }

    public function test_cannot_delete_admin_account(): void
    {
        $this->seedAccount(9, 'admin2', 'admin');
        $resp = $this->postJson('/api/users/delete', ['id' => 9], ['X-Token' => $this->adminToken])
            ->assertStatus(400);
        $this->assertStringContainsString('管理员账号不能删除', (string) $resp->json('error'));
        $this->assertSame(1, DB::table('payroll_accounts')->where('legacy_id', 9)->count());
    }

    public function test_missing_account_returns_404_and_non_admin_forbidden(): void
    {
        $this->postJson('/api/users/delete', ['id' => 999], ['X-Token' => $this->adminToken])
            ->assertStatus(404);

        $this->seedAccount(4, 'lixijuan', 'custom_proj');
        $projToken = str_repeat('p', 64);
        $projId = (int) DB::table('payroll_accounts')->where('username', 'lixijuan')->value('id');
        Cache::put('payroll_api_token:' . $projToken, $projId, now()->addHours(2));
        $this->postJson('/api/users/delete', ['id' => 1], ['X-Token' => $projToken])->assertStatus(403);
        $this->assertSame(1, DB::table('payroll_accounts')->where('legacy_id', 1)->count());
    }
}
