<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 新增账号/管理员重置密码后，首次登录必须提醒修改密码：
 * - 新账号 data.must_change_password=true；
 * - 管理员给已有账号重置密码也置 true；
 * - 登录与 /api/init 返回该标记；
 * - 修改密码成功（兼容 bcrypt 与旧 SHA-256）后清除标记。
 */
class FirstLoginPasswordTest extends TestCase
{
    use RefreshDatabase;

    private int $adminId;
    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('payroll_roles')->insert([
            'role_key' => 'admin', 'name' => '管理员', 'scope' => 'all',
            'permissions' => json_encode(['*']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 1, 'username' => 'admin', 'name' => '管理员', 'role' => 'admin',
            'password_hash' => \Illuminate\Support\Facades\Hash::make('Admin12345'), 'data' => '{}',
            'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('a', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $this->adminId, now()->addHours(2));
    }

    private function accountData(string $username): array
    {
        $raw = (string) DB::table('payroll_accounts')->where('username', $username)->value('data');
        return json_decode($raw, true) ?: [];
    }

    public function test_new_account_forces_password_change_on_first_login_and_clears_after_change(): void
    {
        $this->postJson('/api/users/save', [
            'user' => ['username' => 'newbie', 'name' => '新员工', 'role' => 'admin', 'password' => 'Init12345'],
        ], ['X-Token' => $this->adminToken])->assertOk();
        $this->assertTrue($this->accountData('newbie')['must_change_password'] ?? false, '新账号应标记首次登录改密');

        // 首次登录：登录响应与 init 均返回 must_change_password=true
        $login = $this->postJson('/api/login', ['username' => 'newbie', 'password' => 'Init12345']);
        $login->assertOk()->assertJsonPath('must_change_password', true);
        $token = (string) $login->json('token');
        $this->getJson('/api/init', ['X-Token' => $token])
            ->assertOk()->assertJsonPath('user.must_change_password', true);

        // 登录后密码哈希已迁移为 bcrypt，改密接口仍须校验通过并清除标记
        $this->postJson('/api/change_password', ['old' => 'Init12345', 'new' => 'Init12345'], ['X-Token' => $token])
            ->assertStatus(400);
        $this->postJson('/api/change_password', ['old' => 'Init12345', 'new' => 'NewPass12345'], ['X-Token' => $token])
            ->assertOk();
        $this->assertFalse(!empty($this->accountData('newbie')['must_change_password']), '改密后应清除首次登录标记');
        $this->getJson('/api/init', ['X-Token' => $token])
            ->assertOk()->assertJsonPath('user.must_change_password', false);

        // 新密码可登录，旧密码失效
        $this->postJson('/api/login', ['username' => 'newbie', 'password' => 'Init12345'])->assertStatus(400);
        $this->postJson('/api/login', ['username' => 'newbie', 'password' => 'NewPass12345'])
            ->assertOk()->assertJsonPath('must_change_password', false);
    }

    public function test_admin_reset_password_marks_account_for_change(): void
    {
        $this->postJson('/api/users/save', [
            'user' => ['username' => 'resetme', 'name' => '重置测试', 'role' => 'admin', 'password' => 'Init12345'],
        ], ['X-Token' => $this->adminToken])->assertOk();
        $row = DB::table('payroll_accounts')->where('username', 'resetme')->first();

        // 模拟已改过密码（无标记），管理员再次重置密码应重新置标记
        $data = $this->accountData('resetme');
        unset($data['must_change_password']);
        DB::table('payroll_accounts')->where('id', $row->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);

        $this->postJson('/api/users/save', [
            'user' => ['id' => $row->legacy_id, 'username' => 'resetme', 'name' => '重置测试', 'role' => 'admin', 'password' => 'Reset12345'],
        ], ['X-Token' => $this->adminToken])->assertOk();
        $this->assertTrue($this->accountData('resetme')['must_change_password'] ?? false, '管理员重置密码后应标记首次登录改密');
        $this->postJson('/api/login', ['username' => 'resetme', 'password' => 'Reset12345'])
            ->assertOk()->assertJsonPath('must_change_password', true);
    }

    public function test_existing_account_without_flag_keeps_flag_clear_when_editing_profile(): void
    {
        $this->postJson('/api/users/save', [
            'user' => ['username' => 'plainuser', 'name' => '普通', 'role' => 'admin', 'password' => 'Init12345'],
        ], ['X-Token' => $this->adminToken])->assertOk();
        $row = DB::table('payroll_accounts')->where('username', 'plainuser')->first();
        $data = $this->accountData('plainuser');
        unset($data['must_change_password']);
        DB::table('payroll_accounts')->where('id', $row->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);

        $this->postJson('/api/users/save', [
            'user' => ['id' => $row->legacy_id, 'username' => 'plainuser', 'name' => '改名', 'role' => 'admin'],
        ], ['X-Token' => $this->adminToken])->assertOk();
        $this->assertFalse(!empty($this->accountData('plainuser')['must_change_password']), '仅改资料不重置密码不应触发首次改密');
    }
}
