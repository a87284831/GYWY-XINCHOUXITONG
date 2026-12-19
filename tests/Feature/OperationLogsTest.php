<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 系统设置 → 操作日志 /api/op_logs：
 *  - 数据源为 op_logs 表（真实日志写入方：登录/退出/改密、采购 log_action）
 *  - 按 id 倒序返回最新 200 条，字段映射 ts/user/action/detail 供前端表格展示
 *  - 仅管理员可访问
 */
class OperationLogsTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('op_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->nullable();
            $table->string('username', 50)->default('');
            $table->string('role', 20)->default('');
            $table->string('action', 50);
            $table->string('detail', 500)->default('');
            $table->dateTime('created_at')->nullable();
        });
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9002, 'username' => 'hq_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('o', 64);
        Cache::put('payroll_api_token:' . $this->token, $adminId, now()->addHours(8));
    }

    public function test_returns_latest_logs_from_op_logs_table(): void
    {
        DB::table('op_logs')->insert([
            ['user_id' => 1, 'username' => 'admin', 'role' => 'admin', 'action' => '登录', 'detail' => '登录成功', 'created_at' => '2026-12-18 09:00:00'],
            ['user_id' => 1, 'username' => 'admin', 'role' => 'admin', 'action' => '导出报价', 'detail' => '导出 3 条', 'created_at' => '2026-12-19 08:30:00'],
        ]);

        $resp = $this->getJson('/api/op_logs', ['X-Token' => $this->token]);

        $resp->assertOk()->assertJson(['ok' => true]);
        $logs = $resp->json('logs');
        $this->assertCount(2, $logs);
        $this->assertSame(['ts', 'user', 'action', 'detail'], array_keys($logs[0]));
        $this->assertSame('2026-12-19 08:30:00', $logs[0]['ts'], '最新一条在前');
        $this->assertSame('admin', $logs[0]['user']);
        $this->assertSame('导出报价', $logs[0]['action']);
        $this->assertSame('导出 3 条', $logs[0]['detail']);
        $this->assertSame('登录', $logs[1]['action']);
    }

    public function test_limits_to_latest_200(): void
    {
        $rows = [];
        for ($i = 1; $i <= 205; $i++) {
            $rows[] = ['user_id' => 1, 'username' => 'admin', 'role' => 'admin', 'action' => '登录', 'detail' => '#' . $i, 'created_at' => '2026-12-19 08:00:00'];
        }
        DB::table('op_logs')->insert($rows);

        $logs = $this->getJson('/api/op_logs', ['X-Token' => $this->token])->assertOk()->json('logs');

        $this->assertCount(200, $logs);
        $this->assertSame('#205', $logs[0]['detail']);
        $this->assertSame('#6', $logs[199]['detail']);
    }

    public function test_requires_admin(): void
    {
        $resp = $this->getJson('/api/op_logs');
        $resp->assertStatus(401);

        $staffId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9003, 'username' => 'staff', 'name' => '普通账号',
            'role' => 'project', 'project_name' => '测试项目', 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $staffToken = str_repeat('s', 64);
        Cache::put('payroll_api_token:' . $staffToken, $staffId, now()->addHours(8));
        $this->getJson('/api/op_logs', ['X-Token' => $staffToken])->assertStatus(403);
    }
}
