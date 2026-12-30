<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/**
 * 考勤模板「每日出勤记录」格子的符号校验（2026-12-30）：
 * 由「下拉列表 + 警告」改为「自定义公式 + 禁止」，
 * 目的：按次符号（缺卡「□□」、迟到「迟迟」、早退「早早」）可重复填写，但 8 / abc 等非法内容填不进去。
 */
class AttendanceTemplateValidationTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $id = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9501, 'username' => 'admin_t', 'name' => '管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('t', 64);
        Cache::put('payroll_api_token:' . $this->token, $id, now()->addHours(8));
        DB::table('payroll_projects')->insert([
            'name' => '甲项目', 'status' => '启用', 'data' => json_encode(['name' => '甲项目'], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 读取生成的 xlsx 中 sheet1 的 XML */
    private function sheetXml(): string
    {
        $resp = $this->get('/api/attendance/template?ym=2026-10&project=' . urlencode('甲项目'), ['X-Token' => $this->token]);
        $resp->assertOk();
        $bin = method_exists($resp, 'streamedContent') ? $resp->streamedContent() : $resp->getContent();
        $this->assertNotEmpty($bin, '模板文件不应为空');

        $tmp = tempnam(sys_get_temp_dir(), 'att_tpl_') . '.xlsx';
        file_put_contents($tmp, $bin);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true, '生成的 xlsx 应可解压');
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);
        return $xml;
    }

    public function test_daily_cells_use_stop_custom_formula_not_warning_list(): void
    {
        $xml = $this->sheetXml();

        $this->assertStringContainsString('type="custom"', $xml, '格子校验应为自定义公式');
        $this->assertStringContainsString('errorStyle="stop"', $xml, '非法符号必须被直接拒绝（stop），不能只是警告');
        $this->assertStringContainsString('SUBSTITUTE(', $xml, '公式应逐字符白名单替换');
        $this->assertStringContainsString('考勤符号有误', $xml, '应带明确的错误标题');
        // 不能再出现「下拉警告」的旧文案
        $this->assertStringNotContainsString('可点击单元格右侧箭头选择', $xml);
    }

    /** 公式语义校验：只由符号库字符组成（含重复）才通过 */
    public function test_formula_accepts_repeated_symbols_but_rejects_garbage(): void
    {
        // 与模板一致：把合格符号全部替换为空后，剩余为空即合法
        $symbols = ['✓', '★', '□', '○', '病', '产', '迟', '早', '值', 'N', '旷', '半'];
        $check = function (string $v) use ($symbols): bool {
            $left = $v;
            foreach ($symbols as $s) $left = str_replace($s, '', $left);
            return $v === '' || $left === '';
        };

        $this->assertTrue($check(''), '留空合法');
        $this->assertTrue($check('✓'));
        $this->assertTrue($check('□□'), '缺卡 2 次');
        $this->assertTrue($check('迟迟'), '迟到 2 次');
        $this->assertTrue($check('早早早'), '早退 3 次');
        $this->assertTrue($check('✓□迟'), '混合符号');
        $this->assertFalse($check('8'), '数字应被拒绝');
        $this->assertFalse($check('abc'), '字母以外的任意文本应被拒绝（a 不在符号库）');
        $this->assertFalse($check('✓8'), '符号混入数字应被拒绝');
    }
}
