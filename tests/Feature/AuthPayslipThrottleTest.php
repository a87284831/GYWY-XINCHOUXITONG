<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * 入口防刷：
 *  - 登录：连续 5 次失败锁 15 分钟，锁定期内正确密码也进不去
 *  - 工资条：路由级 throttle:5,1；失败计数锁 10 分钟（跨分钟持续枚举时生效）
 */
class AuthPayslipThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function seedAccount(): void
    {
        DB::table('payroll_accounts')->insert([
            'legacy_id' => 9001, 'username' => 'boss', 'name' => '管理员', 'role' => 'admin',
            'project_name' => null, 'password_hash' => Hash::make('correct-pwd'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedPayslipConfig(): void
    {
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'payslip_config.json',
            'payload' => json_encode(['enabled' => true, 'open_day_start' => 1, 'open_day_end' => 31, 'query_month' => 'prev']),
        ]);
    }

    public function test_login_locks_after_five_failures(): void
    {
        $this->seedAccount();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['username' => 'boss', 'password' => 'wrong-' . $i])
                ->assertStatus(400);
        }
        // 第 6 次：已锁定
        $this->postJson('/api/login', ['username' => 'boss', 'password' => 'wrong-6'])
            ->assertStatus(429)->assertJsonFragment(['error' => '失败次数过多，账号已临时锁定，请 15 分钟后再试']);
        // 锁定期内即使密码正确也进不去
        $this->postJson('/api/login', ['username' => 'boss', 'password' => 'correct-pwd'])
            ->assertStatus(429);
    }

    public function test_login_success_clears_failure_counter(): void
    {
        $this->seedAccount();
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', ['username' => 'boss', 'password' => 'wrong-' . $i])->assertStatus(400);
        }
        $this->postJson('/api/login', ['username' => 'boss', 'password' => 'correct-pwd'])->assertOk();
        $this->assertSame(0, (int) Cache::get('login_fail:boss', 0), '登录成功必须清零失败计数');
    }

    public function test_payslip_locks_when_failure_counter_reaches_five(): void
    {
        $this->seedPayslipConfig();
        Cache::put('payslip_fail:张三|127.0.0.1', 5, now()->addMinutes(10));
        $this->getJson('/api/payslip/query?name=张三&id_last6=123456')
            ->assertStatus(429)->assertJsonFragment(['error' => '尝试次数过多，请 10 分钟后再试']);
    }

    public function test_payslip_failures_are_counted(): void
    {
        $this->seedPayslipConfig();
        $this->getJson('/api/payslip/query?name=张三&id_last6=123456')->assertStatus(400);
        $this->assertSame(1, (int) Cache::get('payslip_fail:张三|127.0.0.1', 0), '验证失败必须累计计数');
    }
}
