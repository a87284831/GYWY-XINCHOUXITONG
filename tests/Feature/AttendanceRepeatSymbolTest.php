<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * 按次统计符号（缺卡/迟到/早退）允许同一天格子重复填写：
 * 「□□」= 当天缺卡 2 次（当天仍算 1 天出勤），模板公式、上传解析、预览、核算、导出均按实际次数累计。
 */
class AttendanceRepeatSymbolTest extends TestCase
{
    use RefreshDatabase;

    private string $token;
    private const YM = '2026-09';
    private const PROJ = '甲项目';

    protected function setUp(): void
    {
        parent::setUp();
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9301, 'username' => 'hq_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->token = str_repeat('r', 64);
        Cache::put('payroll_api_token:' . $this->token, $adminId, now()->addHours(8));

        DB::table('payroll_projects')->insert([
            'name' => self::PROJ, 'status' => '启用', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payroll_staff')->insert([
            'legacy_id' => 1, 'name' => '张三', 'project_name' => self::PROJ, 'position' => '测试岗',
            'status' => '正式', 'person_type' => 'staff', 'deleted' => false,
            'hire_date' => '2025-01-01', 'fixed_monthly' => 6000, 'base_salary' => 5000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'symbols.json',
            'payload' => json_encode(['items' => [
                ['symbol' => '√', 'name' => '出勤', 'value' => 1, 'category' => '正常', 'in_required' => true, 'in_actual' => true],
                ['symbol' => '休', 'name' => '休息日', 'value' => 0, 'category' => '公休', 'in_required' => false, 'in_actual' => false],
                ['symbol' => '□', 'name' => '缺卡', 'value' => 1, 'category' => '缺卡', 'in_required' => true, 'in_actual' => true],
                ['symbol' => '迟', 'name' => '迟到', 'value' => 1, 'category' => '迟到', 'in_required' => true, 'in_actual' => true],
                ['symbol' => '早', 'name' => '早退', 'value' => 1, 'category' => '早退', 'in_required' => true, 'in_actual' => true],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('legacy_json_snapshots')->insert([
            'file_name' => 'calc_rules.json',
            'payload' => json_encode(['rules' => [
                'deduction_rules' => [
                    'miss_punch' => ['enabled' => true, 'first_3' => 30, 'after_3' => 50],
                    'late_early' => ['enabled' => true, 'per_time' => 30],
                ],
            ]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function symbols(): array
    {
        return PayrollCalculator::symbols();
    }

    public function test_day_symbol_and_stats_count_repeated_times_but_one_day(): void
    {
        $symbols = $this->symbols();
        $parsed = PayrollCalculator::daySymbol('□□', $symbols);
        $this->assertNotNull($parsed);
        $this->assertSame(2, $parsed[1]);
        $this->assertSame('缺卡', $parsed[0]['name']);

        // 混合写法 / 非按次符号重复 → 无效
        $this->assertNull(PayrollCalculator::daySymbol('□√', $symbols));
        $this->assertNull(PayrollCalculator::daySymbol('√√', $symbols));
        $this->assertNull(PayrollCalculator::daySymbol('休休', $symbols));

        $days = array_pad(['□□', '□', '迟', '早早'], 31, '');
        $stats = PayrollCalculator::attendanceStats($days, $symbols);
        $this->assertEqualsWithDelta(4, $stats['required'], 0.001, '4 天仍按 4 天应出勤');
        $this->assertEqualsWithDelta(4, $stats['attend'], 0.001, '4 天仍按 4 天实际出勤');
        $this->assertSame(3, $stats['miss'], '□□=2 + □=1');
        $this->assertSame(1, $stats['late'], '迟=1');
        $this->assertSame(2, $stats['early'], '早早=2');

        $this->assertSame([], PayrollCalculator::unknownSymbols($days, $symbols));
        $unknown = PayrollCalculator::unknownSymbols(['□√', '√√'], $symbols);
        $this->assertSame([1 => '□√', 2 => '√√'], $unknown);
    }

    public function test_template_legend_formula_and_upload_support_repeated_symbols(): void
    {
        // 1. 下载模板：上方说明含重复填写提示，缺卡公式按出现总次数统计、实际出勤按天计
        $resp = $this->get('/api/attendance/template?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'tpl') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $book = IOFactory::load($tmp);
        $sheet = $book->getActiveSheet();
        $legend = (string) $sheet->getCell('A2')->getValue();
        $this->assertStringContainsString('可重复填写', $legend);
        $this->assertStringContainsString('□□', $legend);

        $cols = [];
        for ($c = 1; $c <= Coordinate::columnIndexFromString($sheet->getHighestColumn()); $c++) {
            $h = trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($c) . '4')->getValue());
            if ($h !== '') $cols[$h] = Coordinate::stringFromColumnIndex($c);
        }
        $this->assertArrayHasKey('姓名', $cols);
        $this->assertArrayHasKey('应出勤(手填)', $cols);
        $this->assertArrayHasKey('实际出勤(天)', $cols);
        $this->assertArrayHasKey('缺卡(次)', $cols);
        $this->assertArrayHasKey('迟到(次)', $cols);

        // 2. 填表：1 日「□□」(缺卡2次)、2 日「迟」、3-22 日「√」；应出勤填 22
        $row = 6;
        $sheet->setCellValue($cols['姓名'] . $row, '张三');
        $sheet->setCellValue($cols['应出勤(手填)'] . $row, 22);
        $sheet->setCellValue($cols['1'] . $row, '□□');
        $sheet->setCellValue($cols['2'] . $row, '迟');
        for ($d = 3; $d <= 22; $d++) $sheet->setCellValue($cols[(string) $d] . $row, '√');
        // 模板公式计算结果：缺卡 2 次、迟到 1 次、实际出勤 22 天
        $this->assertEqualsWithDelta(2, $sheet->getCell($cols['缺卡(次)'] . $row)->getCalculatedValue(), 0.001);
        $this->assertEqualsWithDelta(1, $sheet->getCell($cols['迟到(次)'] . $row)->getCalculatedValue(), 0.001);
        $this->assertEqualsWithDelta(22, $sheet->getCell($cols['实际出勤(天)'] . $row)->getCalculatedValue(), 0.001);

        $up = tempnam(sys_get_temp_dir(), 'up') . '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($up);

        // 3. 上传：不触发统计列不一致拦截，存值 stat_miss=2
        $this->post('/api/attendance/upload', [
            'ym' => self::YM, 'project' => self::PROJ,
            'file' => new UploadedFile($up, 'att.xlsx', null, null, true),
        ], ['X-Token' => $this->token])->assertOk()->assertJson(['ok' => true, 'count' => 1]);

        $att = DB::table('payroll_attendance')->where('record_key', self::YM . '|' . self::PROJ)->first();
        $rows = json_decode((string) $att->rows, true);
        $this->assertSame('□□', $rows['张三']['days'][0]);
        $this->assertEqualsWithDelta(2, $rows['张三']['stat_miss'], 0.001);

        // 4. 预览：缺卡 2 次→60 元、迟到 1 次→30 元（均按系统设置金额）
        $view = $this->getJson('/api/attendance?ym=' . self::YM . '&project=' . self::PROJ, ['X-Token' => $this->token]);
        $view->assertOk();
        $st = $view->json('stats.张三');
        $this->assertSame(2, $st['miss'] ?? null);
        $this->assertSame(1, $st['late'] ?? null);
        $this->assertEqualsWithDelta(60.0, $st['miss_deduct'] ?? null, 0.01);
        $this->assertEqualsWithDelta(30.0, $st['late_deduct'] ?? null, 0.01);
        $this->assertEqualsWithDelta(22, $st['required_value'] ?? null, 0.001);

        @unlink($tmp); @unlink($up);
    }

    public function test_symbol_formulas_endpoint_uses_repeat_aware_formulas(): void
    {
        $resp = $this->getJson('/api/symbols/formulas', ['X-Token' => $this->token]);
        $resp->assertOk();
        $cats = $resp->json('formulas.categories');
        $this->assertStringContainsString('SUMPRODUCT', $cats['miss']);
        $this->assertStringContainsString('SUBSTITUTE', $cats['miss']);
        $this->assertStringContainsString('SUMPRODUCT', $cats['late']);
        $this->assertStringContainsString('SUMPRODUCT', $cats['early']);
        // 非按次类别仍是 COUNTIF 精确匹配
        $this->assertStringContainsString('COUNTIF', $resp->json('formulas.required'));
    }

    public function test_symbol_conflicts_recognizes_repeated_cells(): void
    {
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|' . self::PROJ, 'year_month' => self::YM, 'project_name' => self::PROJ,
            'rows' => json_encode(['张三' => ['days' => array_pad(['□□', '迟'], 31, '')]], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $items = json_decode((string) DB::table('legacy_json_snapshots')->where('file_name', 'symbols.json')->value('payload'), true)['items'];
        $this->assertSame([], PayrollCalculator::symbolConflicts($items), '重复按次符号不应被当成未识别字面');
    }
}
