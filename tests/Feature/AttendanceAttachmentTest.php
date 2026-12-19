<?php

namespace Tests\Feature;

use App\Services\AttendanceAttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * 考勤证明附件（按项目+月份统一图片包）：
 * 上传/列表/在线预览下载/删除、考勤锁定联动、项目权限隔离、工资导出「考勤证明附件」Sheet 嵌图。
 */
class AttendanceAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private const YM = '2026-11';
    private string $adminToken;
    private string $projectToken;
    private int $projectAccountId;

    protected function setUp(): void
    {
        parent::setUp();
        File::deleteDirectory(AttendanceAttachmentService::dir('甲项目', self::YM));
        File::deleteDirectory(AttendanceAttachmentService::dir('乙项目', self::YM));

        foreach (['甲项目', '乙项目'] as $p) {
            DB::table('payroll_projects')->insert([
                'name' => $p, 'status' => '启用', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('payroll_roles')->insert([
            'role_key' => 'project', 'name' => '项目账号', 'scope' => 'project',
            'permissions' => json_encode([]), 'data' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9201, 'username' => 'att_admin', 'name' => '总部管理员',
            'role' => 'admin', 'project_name' => null, 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->projectAccountId = DB::table('payroll_accounts')->insertGetId([
            'legacy_id' => 9202, 'username' => 'att_proj', 'name' => '项目人力',
            'role' => 'project', 'project_name' => '甲项目', 'password_hash' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->adminToken = str_repeat('a', 64);
        $this->projectToken = str_repeat('b', 64);
        Cache::put('payroll_api_token:' . $this->adminToken, $adminId, now()->addHours(8));
        Cache::put('payroll_api_token:' . $this->projectToken, $this->projectAccountId, now()->addHours(8));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(AttendanceAttachmentService::dir('甲项目', self::YM));
        File::deleteDirectory(AttendanceAttachmentService::dir('乙项目', self::YM));
        parent::tearDown();
    }

    private function seedAttendance(string $project, bool $locked = false): void
    {
        DB::table('payroll_attendance')->insert([
            'record_key' => self::YM . '|' . $project,
            'year_month' => self::YM,
            'project_name' => $project,
            'rows' => json_encode([], JSON_UNESCAPED_UNICODE),
            'data' => json_encode(['ym' => self::YM, 'project' => $project, 'rows' => [], 'order' => []]),
            'locked' => $locked,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function upload(string $token, string $project = '甲项目', string $note = '张三 11-23 外勤打卡证明')
    {
        return $this->post('/api/attendance/attachments', [
            'ym' => self::YM,
            'project' => $project,
            'note' => $note,
            'file' => UploadedFile::fake()->image('proof.jpg', 320, 200),
        ], ['X-Token' => $token, 'Accept' => 'application/json']);
    }

    public function test_upload_list_download_and_delete_with_lock_guard(): void
    {
        $this->seedAttendance('甲项目', false);
        $resp = $this->upload($this->adminToken);
        $resp->assertOk()->assertJsonPath('ok', true);
        $id = (int) $resp->json('attachment.id');
        $this->assertSame('张三 11-23 外勤打卡证明', $resp->json('attachment.note'));

        $row = DB::table('payroll_attendance_attachments')->where('id', $id)->first();
        $this->assertSame('甲项目', $row->project_name);
        $this->assertSame(self::YM, $row->year_month);
        $this->assertFileExists(AttendanceAttachmentService::dir('甲项目', self::YM) . '/' . $row->file_name);
        $this->assertFileExists(AttendanceAttachmentService::dir('甲项目', self::YM) . '/' . $row->thumb_name);

        $list = $this->getJson('/api/attendance/attachments?ym=' . self::YM . '&project=' . urlencode('甲项目'),
            ['X-Token' => $this->adminToken]);
        $list->assertOk()->assertJsonPath('ok', true)->assertJsonPath('can_edit', true)
            ->assertJsonCount(1, 'attachments');
        $this->assertSame('张三 11-23 外勤打卡证明', $list->json('attachments.0.note'));

        // 缩略图/原图均可读取（需带 X-Token）
        $file = $this->get('/api/attendance/attachments/' . $id . '/file', ['X-Token' => $this->adminToken]);
        $file->assertOk();
        $this->assertStringContainsString('image/jpeg', (string) $file->headers->get('Content-Type'));
        $thumb = $this->get('/api/attendance/attachments/' . $id . '/file?thumb=1', ['X-Token' => $this->projectToken]);
        $thumb->assertOk();
        $this->assertStringContainsString('image/jpeg', (string) $thumb->headers->get('Content-Type'));

        // 未登录不可访问
        $this->getJson('/api/attendance/attachments?ym=' . self::YM . '&project=' . urlencode('甲项目'))->assertStatus(401);

        // 考勤锁定后：列表只读，上传/删除均被拒绝（跟随考勤锁定）
        DB::table('payroll_attendance')->where('record_key', self::YM . '|甲项目')->update(['locked' => true]);
        $lockedList = $this->getJson('/api/attendance/attachments?ym=' . self::YM . '&project=' . urlencode('甲项目'),
            ['X-Token' => $this->adminToken]);
        $lockedList->assertOk()->assertJsonPath('locked', true)->assertJsonPath('can_edit', false);
        $this->upload($this->adminToken)->assertStatus(400)->assertJsonPath('ok', false);
        $this->postJson('/api/attendance/attachments/' . $id . '/delete', [], ['X-Token' => $this->adminToken])
            ->assertStatus(400)->assertJsonPath('error', '本项目本月考勤已锁定，需先解锁考勤后再修改附件');

        // 解锁后可删除，同时清理磁盘文件
        DB::table('payroll_attendance')->where('record_key', self::YM . '|甲项目')->update(['locked' => false]);
        $this->postJson('/api/attendance/attachments/' . $id . '/delete', [], ['X-Token' => $this->adminToken])
            ->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(0, DB::table('payroll_attendance_attachments')->where('id', $id)->count());
        $this->assertFileDoesNotExist(AttendanceAttachmentService::dir('甲项目', self::YM) . '/' . $row->file_name);
    }

    public function test_rejects_non_image_and_oversize_file(): void
    {
        $this->seedAttendance('甲项目', false);
        $resp = $this->post('/api/attendance/attachments', [
            'ym' => self::YM, 'project' => '甲项目', 'note' => '',
            'file' => UploadedFile::fake()->create('note.pdf', 10, 'application/pdf'),
        ], ['X-Token' => $this->adminToken, 'Accept' => 'application/json']);
        $resp->assertStatus(400)->assertJsonPath('error', '仅支持 JPG / PNG / WEBP 图片');

        $resp2 = $this->post('/api/attendance/attachments', [
            'ym' => self::YM, 'project' => '甲项目', 'note' => '',
            'file' => UploadedFile::fake()->image('big.jpg', 100, 100)->size(11000),
        ], ['X-Token' => $this->adminToken, 'Accept' => 'application/json']);
        $resp2->assertStatus(400)->assertJsonPath('error', '单张图片不能超过 10MB');
    }

    public function test_project_account_only_sees_and_uploads_own_project(): void
    {
        $this->seedAttendance('甲项目', false);
        $this->seedAttendance('乙项目', false);
        // 管理员给乙项目上传一张
        $r = $this->upload($this->adminToken, '乙项目', '乙项目证明');
        $r->assertOk();
        $yiId = (int) $r->json('attachment.id');

        // 项目账号查乙项目被强制回本项目（甲项目）→ 看不到乙项目附件
        $list = $this->getJson('/api/attendance/attachments?ym=' . self::YM . '&project=' . urlencode('乙项目'),
            ['X-Token' => $this->projectToken]);
        $list->assertOk()->assertJsonPath('project', '甲项目')->assertJsonCount(0, 'attachments');

        // 项目账号不能读取/删除乙项目附件
        $this->get('/api/attendance/attachments/' . $yiId . '/file', ['X-Token' => $this->projectToken])
            ->assertStatus(403);
        $this->postJson('/api/attendance/attachments/' . $yiId . '/delete', [], ['X-Token' => $this->projectToken])
            ->assertStatus(403);

        // 项目账号带 project=乙项目上传，实际落到自己项目甲项目
        $own = $this->upload($this->projectToken, '乙项目', '本项目证明');
        $own->assertOk();
        $this->assertSame('甲项目', $own->json('attachment.project'));
    }

    public function test_payroll_export_appends_attachments_sheet_with_embedded_image(): void
    {
        $this->seedAttendance('甲项目', false);
        $up = $this->upload($this->adminToken, '甲项目', '李四病假证明');
        $up->assertOk();

        $row = [
            'project' => '甲项目', 'department' => '客服部', 'position' => '专员', 'name' => '张三',
            'status' => '正式', 'hire_date' => '2026-01-01',
            'fixed' => 5000, 'base' => 4000, 'req_att' => 22, 'act_att' => 22, 'coef' => 1,
            'base_pay' => 4000, 'perf_pay' => 1000, 'sick_pay' => 0, 'night' => 0, 'meal' => 0,
            'title_sub' => 0, 'reward' => 0, 'backpay' => 0, 'welfare' => 0,
            'punish' => 0, 'late_d' => 0, 'miss_d' => 0, 'other_d' => 0, 'uniform_d' => 0,
            'gross' => 5000, 'pen' => 500, 'med' => 200, 'une' => 100, 'house' => 400, 'big' => 50,
            'soc_total' => 1250, 'spec_total' => 0, 'actual_tax' => 0, 'tax_diff' => 0,
            'net' => 3750, 'remark' => '', 'perf_detail' => null,
        ];
        DB::table('payroll_results')->insert([
            'year_month' => self::YM, 'project_name' => '甲项目', 'staff_legacy_id' => 9301,
            'row_data' => json_encode($row, JSON_UNESCAPED_UNICODE), 'archived' => true,
            'is_manager_row' => false, 'is_case_row' => false, 'is_hq_row' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $resp = $this->getJson('/api/export/project?ym=' . self::YM . '&project=' . urlencode('甲项目') . '&mode=plain',
            ['X-Token' => $this->adminToken]);
        $resp->assertOk();
        $content = $resp->streamedContent();
        $tmp = tempnam(sys_get_temp_dir(), 'att_exp_') . '.xlsx';
        file_put_contents($tmp, $content);
        $book = IOFactory::load($tmp);
        @unlink($tmp);

        $sheet = $book->getSheetByName('考勤证明附件');
        $this->assertNotNull($sheet, '工资导出应追加考勤证明附件 Sheet');
        $this->assertStringContainsString('2026-11 考勤证明附件', (string) $sheet->getCell('A1')->getValue());
        $this->assertSame('甲项目', (string) $sheet->getCell('B3')->getValue());
        $this->assertSame('李四病假证明', (string) $sheet->getCell('C3')->getValue());
        $this->assertSame('proof.jpg', (string) $sheet->getCell('D3')->getValue());
        $this->assertCount(1, $sheet->getDrawingCollection(), '附件图片应嵌入到 Sheet 中');
        $this->assertSame(0, $book->getActiveSheetIndex(), '导出后仍停留在首张工资表');
    }

    public function test_payroll_export_without_attachments_does_not_add_extra_sheet(): void
    {
        $row = [
            'project' => '甲项目', 'department' => '客服部', 'position' => '专员', 'name' => '张三',
            'status' => '正式', 'hire_date' => '2026-01-01',
            'fixed' => 5000, 'base' => 4000, 'req_att' => 22, 'act_att' => 22, 'coef' => 1,
            'base_pay' => 4000, 'perf_pay' => 1000, 'sick_pay' => 0, 'night' => 0, 'meal' => 0,
            'title_sub' => 0, 'reward' => 0, 'backpay' => 0, 'welfare' => 0,
            'punish' => 0, 'late_d' => 0, 'miss_d' => 0, 'other_d' => 0, 'uniform_d' => 0,
            'gross' => 5000, 'pen' => 500, 'med' => 200, 'une' => 100, 'house' => 400, 'big' => 50,
            'soc_total' => 1250, 'spec_total' => 0, 'actual_tax' => 0, 'tax_diff' => 0,
            'net' => 3750, 'remark' => '', 'perf_detail' => null,
        ];
        DB::table('payroll_results')->insert([
            'year_month' => self::YM, 'project_name' => '甲项目', 'staff_legacy_id' => 9302,
            'row_data' => json_encode($row, JSON_UNESCAPED_UNICODE), 'archived' => true,
            'is_manager_row' => false, 'is_case_row' => false, 'is_hq_row' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $resp = $this->getJson('/api/export/project?ym=' . self::YM . '&project=' . urlencode('甲项目') . '&mode=plain',
            ['X-Token' => $this->adminToken]);
        $resp->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'att_exp_') . '.xlsx';
        file_put_contents($tmp, $resp->streamedContent());
        $book = IOFactory::load($tmp);
        @unlink($tmp);
        $this->assertNull($book->getSheetByName('考勤证明附件'));
        $this->assertSame(1, $book->getSheetCount());
    }
}
