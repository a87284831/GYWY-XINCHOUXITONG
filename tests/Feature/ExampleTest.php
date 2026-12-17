<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * 根路径重定向到新 SPA（旧 v3 首页已于 2026-09-30 下线）。
     */
    public function test_root_redirects_to_spa(): void
    {
        $response = $this->get('/');

        $response->assertStatus(302);
        $response->assertRedirect('/app/');
    }

    /**
     * 工资条自助查询页保持直出（员工免登录入口）。
     */
    public function test_payslip_page_is_served(): void
    {
        $response = $this->get('/payslip.html');

        $response->assertStatus(200);
    }

    /**
     * SPA 深链 fallback 的 index.html 必须禁缓存，防止前端发布后浏览器仍用旧 index/旧 JS。
     */
    public function test_spa_fallback_html_is_not_cached(): void
    {
        $index = public_path('app/index.html');
        $existed = is_file($index);
        if (!$existed) {
            @mkdir(dirname($index), 0777, true);
            file_put_contents($index, '<!DOCTYPE html><html><body>spa</body></html>');
        }
        try {
            $response = $this->get('/app/payroll');

            $response->assertStatus(200);
            $cache = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-cache', $cache);
            $this->assertStringContainsString('no-store', $cache);
            $this->assertStringContainsString('must-revalidate', $cache);
        } finally {
            if (!$existed) {
                @unlink($index);
            }
        }
    }
}
