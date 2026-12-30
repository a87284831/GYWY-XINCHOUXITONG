<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/**
 * 考勤模板「每日出勤记录」格子的符号录入方式（2026-12-30 二次调整）：
 * 只允许从下拉列表选择，禁止手填；下拉项 = 符号库全部符号 + 按次符号（缺卡/迟到/早退）的 2 次/3 次组合。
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
        // 符号库：含缺卡/迟到/早退三个按次符号
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'symbols.json',
            'payload' => json_encode(['items' => [
                ['symbol' => '√', 'name' => '正常出勤', 'category' => '正常', 'in_actual' => true, 'value' => 1],
                ['symbol' => '休', 'name' => '公休', 'category' => '公休', 'value' => 0],
                ['symbol' => '事', 'name' => '事假', 'category' => '事假', 'value' => 0],
                ['symbol' => '病', 'name' => '病假', 'category' => '病假', 'value' => 0],
                ['symbol' => '旷', 'name' => '旷工', 'category' => '旷工', 'value' => 0],
                ['symbol' => '□', 'name' => '缺卡', 'category' => '缺卡', 'value' => 0],
                ['symbol' => '迟', 'name' => '迟到', 'category' => '迟到', 'value' => 0],
                ['symbol' => '早', 'name' => '早退', 'category' => '早退', 'value' => 0],
            ]], JSON_UNESCAPED_UNICODE),
            'imported_at' => now(), 'created_at' => now(), 'updated_at' => now(),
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

    /** 从 dataValidations 中取出每日出勤那段的下拉源（formula1 内联列表） */
    private function listOptions(string $xml): array
    {
        $this->assertMatchesRegularExpression('/<formula1>(.*?)<\/formula1>/s', $xml, '应存在下拉数据源');
        preg_match('/<formula1>(.*?)<\/formula1>/s', $xml, $m);
        $raw = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $raw = trim($raw, '"');
        return explode(',', $raw);
    }

    public function test_daily_cells_use_dropdown_list_that_stops_manual_input(): void
    {
        $xml = $this->sheetXml();

        $this->assertStringContainsString('type="list"', $xml, '格子应为下拉列表校验');
        $this->assertStringContainsString('errorStyle="stop"', $xml, '手填非法内容必须被直接拒绝（stop），不能只是警告');
        $this->assertStringContainsString('考勤符号有误', $xml, '应带明确的错误标题');
        // showDropDown="0" 才是"显示下拉箭头"（该属性在 Excel 里语义取反）
        $this->assertStringContainsString('showDropDown="0"', $xml, '单元格右侧应显示下拉箭头');
        $this->assertStringNotContainsString('type="custom"', $xml, '不应再使用公式校验（用户要求全部下拉选择）');
    }

    public function test_dropdown_contains_symbols_and_repeat_combinations(): void
    {
        $opts = $this->listOptions($this->sheetXml());

        foreach (['√', '休', '事', '病', '旷'] as $sym) {
            $this->assertContains($sym, $opts, "下拉应含符号 {$sym}");
        }
        // 按次符号：1 次 + 2 次 + 3 次
        foreach ([
            '□' => '缺卡', '迟' => '迟到', '早' => '早退',
        ] as $sym => $label) {
            $this->assertContains($sym, $opts, "下拉应含{$label} 1 次");
            $this->assertContains($sym . $sym, $opts, "下拉应含{$label} 2 次");
            $this->assertContains(str_repeat($sym, 3), $opts, "下拉应含{$label} 3 次");
        }
        // Excel 内联下拉源长度上限 255
        $this->assertLessThanOrEqual(255, mb_strlen('"' . implode(',', $opts) . '"'));
    }
}
