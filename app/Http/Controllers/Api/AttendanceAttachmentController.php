<?php

namespace App\Http\Controllers\Api;

use App\Services\AttendanceAttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 考勤证明附件：按「项目 + 月份」统一图片包。
 * - 仅支持 JPG / PNG / WEBP 图片，单张≤10MB，每项目月最多 50 张；
 * - 跟随考勤锁定：考勤已锁定或工资已归档时不能上传/删除；
 * - 项目账号仅能查看/操作本项目，总部管理员可查看全部项目。
 */
class AttendanceAttachmentController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ctx = $this->resolveContext($request, $account);
        if ($ctx instanceof JsonResponse) return $ctx;

        $rows = DB::table(AttendanceAttachmentService::TABLE)
            ->where('year_month', $ctx['ym'])
            ->where('project_name', $ctx['project'])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'ok' => true,
            'ym' => $ctx['ym'],
            'project' => $ctx['project'],
            'locked' => $ctx['locked'],
            'archived' => $ctx['archived'],
            'can_edit' => $ctx['can_edit'],
            'max_per_month' => AttendanceAttachmentService::MAX_PER_MONTH,
            'attachments' => $rows->map(fn ($r) => $this->formatRow($r))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $ctx = $this->resolveContext($request, $account);
        if ($ctx instanceof JsonResponse) return $ctx;
        if (($reason = $this->editBlockReason($ctx)) !== null) {
            return response()->json(['ok' => false, 'error' => $reason], 400);
        }

        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            return response()->json(['ok' => false, 'error' => '未收到图片或上传失败'], 400);
        }
        if ((int) $file->getSize() <= 0 || (int) $file->getSize() > AttendanceAttachmentService::MAX_FILE_SIZE) {
            return response()->json(['ok' => false, 'error' => '单张图片不能超过 10MB'], 400);
        }
        $info = @getimagesize($file->getRealPath());
        $typeMap = [
            IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
            IMAGETYPE_PNG => ['png', 'image/png'],
            IMAGETYPE_WEBP => ['webp', 'image/webp'],
        ];
        if (!$info || !isset($typeMap[$info[2]])) {
            return response()->json(['ok' => false, 'error' => '仅支持 JPG / PNG / WEBP 图片'], 400);
        }
        [$ext, $mime] = $typeMap[$info[2]];

        $note = trim((string) $request->input('note', ''));
        if (mb_strlen($note) > 200) {
            return response()->json(['ok' => false, 'error' => '附件说明最多 200 个字'], 400);
        }
        $existing = DB::table(AttendanceAttachmentService::TABLE)
            ->where('year_month', $ctx['ym'])->where('project_name', $ctx['project'])->count();
        if ($existing >= AttendanceAttachmentService::MAX_PER_MONTH) {
            return response()->json(['ok' => false, 'error' => '每个项目每月最多上传 ' . AttendanceAttachmentService::MAX_PER_MONTH . ' 张附件图片，请先删除不需要的图片'], 400);
        }

        $dir = AttendanceAttachmentService::dir($ctx['project'], $ctx['ym']);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return response()->json(['ok' => false, 'error' => '附件目录创建失败，请检查存储权限'], 500);
        }
        $base = 'att_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
        $fileName = $base . '.' . $ext;
        $thumbName = 'thumb_' . $base . '.jpg';
        $size = (int) $file->getSize();
        try {
            $file->move($dir, $fileName);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => '图片保存失败：' . $e->getMessage()], 500);
        }
        $thumbOk = AttendanceAttachmentService::makeThumb($dir . '/' . $fileName, $dir . '/' . $thumbName);
        if (!$thumbOk) $thumbName = null;

        $originalName = mb_substr((string) ($file->getClientOriginalName() ?: $fileName), 0, 200);
        $now = now();
        $id = DB::table(AttendanceAttachmentService::TABLE)->insertGetId([
            'project_name' => $ctx['project'],
            'year_month' => $ctx['ym'],
            'original_name' => $originalName,
            'file_name' => $fileName,
            'thumb_name' => $thumbName,
            'mime' => $mime,
            'size' => $size,
            'note' => $note,
            'uploaded_by' => (int) ($account->id ?? 0) ?: null,
            'uploader_name' => (string) ($account->name ?? $account->username ?? ''),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $row = DB::table(AttendanceAttachmentService::TABLE)->where('id', $id)->first();
        $label = $note !== '' ? "（{$note}）" : '';
        $this->logOp($request, '考勤附件', "{$ctx['ym']} {$ctx['project']} 上传附件图片{$label}：{$originalName}");

        return response()->json(['ok' => true, 'attachment' => $this->formatRow($row), 'message' => '图片已上传']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $row = DB::table(AttendanceAttachmentService::TABLE)->where('id', $id)->first();
        if (!$row) return response()->json(['ok' => false, 'error' => '附件不存在'], 404);
        if ($this->isProjectScope($account) && (string) $account->project_name !== (string) $row->project_name) {
            return response()->json(['ok' => false, 'error' => '只能操作本项目的考勤附件'], 403);
        }
        $ctx = $this->stateFor((string) $row->year_month, (string) $row->project_name);
        if (($reason = $this->editBlockReason($ctx)) !== null) {
            return response()->json(['ok' => false, 'error' => $reason], 400);
        }
        $dir = AttendanceAttachmentService::dir((string) $row->project_name, (string) $row->year_month);
        foreach (array_filter([(string) ($row->file_name ?? ''), (string) ($row->thumb_name ?? '')]) as $name) {
            if (str_contains($name, '/') || str_contains($name, '\\')) continue;
            $path = $dir . '/' . $name;
            if (is_file($path)) @unlink($path);
        }
        DB::table(AttendanceAttachmentService::TABLE)->where('id', $id)->delete();
        $label = trim((string) ($row->note ?? '')) !== '' ? "（{$row->note}）" : '';
        $this->logOp($request, '考勤附件', "{$row->year_month} {$row->project_name} 删除附件图片{$label}：{$row->original_name}");
        return response()->json(['ok' => true]);
    }

    /** GET /api/attendance/attachments/{id}/file?thumb=1&download=1 */
    public function file(Request $request, int $id)
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $row = DB::table(AttendanceAttachmentService::TABLE)->where('id', $id)->first();
        if (!$row) return response()->json(['ok' => false, 'error' => '附件不存在'], 404);
        if ($this->isProjectScope($account) && (string) $account->project_name !== (string) $row->project_name) {
            return response()->json(['ok' => false, 'error' => '只能查看本项目的考勤附件'], 403);
        }
        $thumb = $request->boolean('thumb');
        $path = AttendanceAttachmentService::filePath($row, $thumb);
        if ($path === null) return response()->json(['ok' => false, 'error' => '附件文件不存在'], 404);
        $isThumb = $thumb && !empty($row->thumb_name) && $path === AttendanceAttachmentService::dir((string) $row->project_name, (string) $row->year_month) . '/' . $row->thumb_name;
        $mime = $isThumb ? 'image/jpeg' : ((string) ($row->mime ?: 'application/octet-stream'));
        $name = (string) (($row->original_name ?: $row->file_name) ?: 'attachment');
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=300'];
        if ($request->boolean('download')) {
            return response()->download($path, $name, $headers);
        }
        return response()->file($path, $headers);
    }

    /** @return array{ym:string,project:string}|JsonResponse */
    private function resolveContext(Request $request, object $account): array|JsonResponse
    {
        $ym = trim((string) $request->input('ym', ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            return response()->json(['ok' => false, 'error' => '月份格式错误'], 400);
        }
        $project = $this->isProjectScope($account)
            ? (string) $account->project_name
            : trim((string) $request->input('project', ''));
        if ($project === '') return response()->json(['ok' => false, 'error' => '请选择项目'], 400);
        if (isset(\App\Services\PayrollCalculator::ATT_VIRTUAL_GROUPS[$project])) {
            return response()->json(['ok' => false, 'error' => '请选择具体项目后再操作考勤附件'], 400);
        }
        if (!DB::table('payroll_projects')->where('name', $project)->exists()) {
            return response()->json(['ok' => false, 'error' => '项目不存在'], 404);
        }
        return $this->stateFor($ym, $project);
    }

    /** @return array{ym:string,project:string,locked:bool,archived:bool,can_edit:bool} */
    private function stateFor(string $ym, string $project): array
    {
        $block = DB::table('payroll_attendance')->where('record_key', $ym . '|' . $project)->first();
        $locked = $block ? (bool) $block->locked : false;
        $archived = DB::table('payroll_results')->where('year_month', $ym)
            ->where('project_name', $project)->where('archived', true)->exists();
        return [
            'ym' => $ym,
            'project' => $project,
            'locked' => $locked,
            'archived' => $archived,
            'can_edit' => !$locked && !$archived,
        ];
    }

    private function editBlockReason(array $ctx): ?string
    {
        if ($ctx['archived']) return '工资已归档，不能修改考勤附件';
        if ($ctx['locked']) return '本项目本月考勤已锁定，需先解锁考勤后再修改附件';
        return null;
    }

    private function formatRow(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'project' => (string) $r->project_name,
            'ym' => (string) $r->year_month,
            'original_name' => (string) $r->original_name,
            'mime' => (string) $r->mime,
            'size' => (int) $r->size,
            'note' => (string) $r->note,
            'uploader_name' => (string) $r->uploader_name,
            'created_at' => (string) $r->created_at,
        ];
    }
}
