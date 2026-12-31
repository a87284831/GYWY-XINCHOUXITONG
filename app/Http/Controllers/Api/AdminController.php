<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class AdminController extends ApiController
{
    public function logs(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request); if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        // 操作日志实际写入主库 op_logs 表（登录/采购/系统操作），旧 op_logs.json 快照已废弃且从未写入
        $logs = DB::table('op_logs')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn ($r) => [
                'ts' => $r->created_at,
                'user' => $r->username,
                'action' => $r->action,
                'detail' => $r->detail,
            ])
            ->all();
        return response()->json(['ok' => true, 'logs' => $logs]);
    }

    public function backup(Request $request)
    {
        $account = $this->requireAccount($request); if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $name = 'backup_' . now()->format('Ymd_His') . '.zip'; $relative = 'backups/' . $name;
        $path = Storage::disk('local')->path($relative); Storage::disk('local')->makeDirectory('backups');
        $zip = new ZipArchive(); $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        // 1. JSON 快照（配置）
        foreach (DB::table('legacy_json_snapshots')->get() as $snapshot) $zip->addFromString($snapshot->file_name, json_encode($this->jsonValue($snapshot->payload), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        // 2. MySQL 业务表（新增，修复"备份不覆盖业务表"缺口）
        foreach (['payroll_staff', 'payroll_projects', 'payroll_roles', 'payroll_accounts',
                     'payroll_attendance', 'payroll_attendance_attachments', 'payroll_results', 'payroll_budgets', 'payroll_salary_adjustments',
                     'maintenance_partners', 'maintenance_contracts', 'performance_plans',
                     'org_nodes', 'org_transfer_logs'] as $table) {
            try {
                $rows = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
                $zip->addFromString($table . '.json', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            } catch (\Throwable $e) {
                // 表可能不存在（如未迁移），跳过
            }
        }
        // 2.1 考勤证明附件图片文件（私有存储；与 payroll_attendance_attachments.json 一并留档）
        try {
            $base = \App\Services\AttendanceAttachmentService::baseDir();
            if (is_dir($base)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if (!$file->isFile()) continue;
                    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                    $zip->addFile($file->getPathname(), 'attendance_attachments/' . $rel);
                }
            }
        } catch (\Throwable $e) {
            // 附件目录读取失败不影响主备份
        }
        // 3. 采购系统业务表（采购库默认在主库 payroll，与一键清除范围一致）
        $procTables = [
            'purchase_items', 'archived_purchases', 'audit_records', 'budget_plan',
            'monthly_archive', 'notifications', 'op_logs', 'products', 'product_synonyms',
        ];
        try {
            $pdo = $this->procDb();
            foreach ($procTables as $t) {
                try {
                    $rows = $pdo->query("SELECT * FROM `{$t}`")->fetchAll(\PDO::FETCH_ASSOC);
                    $zip->addFromString('proc_' . $t . '.json', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                } catch (\Throwable $e) {
                    // 表不存在则跳过
                }
            }
        } catch (\Throwable $e) {
            // 采购库连接失败不影响平台备份
        }
        $zip->close();
        $this->logOp($request, '系统备份', "生成备份文件 {$name}");
        return response()->json(['ok' => true, 'file' => $name]);
    }

    /** 采购库 PDO 连接（与采购模块同一套配置，默认主库 payroll） */
    private function procDb(): \PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $d = config('procurement', []);
            $dbname = $d['dbname'] ?? null;
            if (!is_string($dbname) || $dbname === '') {
                throw new \RuntimeException('采购库配置缺失：procurement.dbname（请检查 config/procurement.php 的 dbname 与 .env 的 PROC_DB_NAME）');
            }
            $pdo = new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    $d['host'] ?? '127.0.0.1', (int) ($d['port'] ?? 3306), $dbname),
                $d['user'] ?? 'payroll', (string) ($d['pass'] ?? ''),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]
            );
        }
        return $pdo;
    }

    public function backups(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request); if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $files = collect(Storage::disk('local')->files('backups'))->filter(fn ($file) => str_ends_with($file, '.zip'))->map(fn ($file) => ['name' => basename($file), 'size' => Storage::disk('local')->size($file), 'ts' => date('Y-m-d H:i:s', Storage::disk('local')->lastModified($file))])->values();
        return response()->json(['ok' => true, 'backups' => $files]);
    }


    /** POST /api/admin/clear-data — 一键清除业务数据（保留账号/角色/系统配置/审批流设计/组织架构）
     *  body: { backup: true|false }  清除前是否先自动备份
     *  清除范围：人员档案、考勤、工资核算、工资调整、预算、绩效、审批单(含草稿/分享)、
     *            入职办理清单、维保合同/合作方、调动日志、系统消息、项目档案表；
     *            采购系统：填报明细、报价存档、清单外审核、采购预算、月度归档、采购通知、
     *            操作日志、标准商品库（含别名）；
     *            之后从组织架构启用项目自动重建项目档案（项目以组织架构为准）。
     */
    public function clearData(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);

        $backupFile = null;
        if ((bool)$request->input('backup', true)) {
            $resp = $this->backup($request);
            $data = $resp->getData();
            if (!empty($data->file)) $backupFile = $data->file;
        }

        $tables = [
            'payroll_staff', 'payroll_attendance', 'payroll_attendance_attachments', 'payroll_results', 'payroll_salary_adjustments',
            'payroll_budgets', 'payroll_projects', 'performance_plans',
            'maintenance_partners', 'maintenance_contracts',
            'org_transfer_logs', 'app_messages',
        ];
        $cleared = [];
        // 主库业务表整体一个事务：中途系统级异常（连接中断/超时/致命错误）则全部回滚，
        // 避免"人员删了、考勤还留着"的半残状态（2026-12-25）。单表不存在仍按原逻辑跳过。
        try {
            DB::transaction(function () use ($tables, &$cleared) {
                foreach ($tables as $t) {
                    try {
                        $n = DB::table($t)->count();
                        DB::table($t)->delete();
                        $cleared[$t] = $n;
                    } catch (\Throwable $e) {
                        $cleared[$t] = 'ERR: ' . $e->getMessage();
                    }
                }
                // 账号与人员解绑放在同一事务内：主库层面要么全清、要么全不动
                DB::table('payroll_accounts')->update(['staff_id' => null]);
            });
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['ok' => false, 'error' => '清除失败，已全部回滚，业务数据未发生变化：' . $e->getMessage()], 500);
        }
        // 采购系统业务数据（采购库默认在主库 payroll；保留项目/账号/填报窗口/系统设置等配置）
        $procTables = [
            'purchase_items', 'archived_purchases', 'audit_records', 'budget_plan',
            'monthly_archive', 'notifications', 'op_logs', 'products', 'product_synonyms',
        ];
        try {
            $pdo = $this->procDb();
            foreach ($procTables as $t) {
                try {
                    $n = (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
                    $pdo->exec("DELETE FROM `{$t}`");
                    $cleared['proc_' . $t] = $n;
                } catch (\Throwable $e) {
                    $cleared['proc_' . $t] = 'ERR: ' . $e->getMessage();
                }
            }
        } catch (\Throwable $e) {
            $cleared['proc_purchase'] = 'ERR: ' . $e->getMessage();
        }
        // 清理考勤证明附件图片文件（表记录已在上面随 $tables 清空）
        try {
            $base = \App\Services\AttendanceAttachmentService::baseDir();
            if (is_dir($base)) $this->deleteDirectory($base);
        } catch (\Throwable $e) {
            $cleared['attachment_files'] = 'ERR: ' . $e->getMessage();
        }
        // 账号与人员解绑已在上面事务内完成（payroll_accounts.staff_id = null）
        // 清空操作日志
        DB::table('legacy_json_snapshots')->where('file_name', 'op_logs.json')
            ->update(['payload' => json_encode([])]);
        // 从组织架构启用项目重建项目档案（保持全系统项目下拉可用，项目以组织架构为准）
        $now = now();
        foreach (DB::table('org_nodes')->where('type', 'project')->where('enabled', true)->get() as $pr) {
            if (DB::table('payroll_projects')->where('name', $pr->name)->exists()) continue;
            DB::table('payroll_projects')->insert([
                'name' => $pr->name, 'status' => '启用',
                'data' => json_encode([
                    'name' => $pr->name, 'note' => $pr->note, 'phone' => $pr->phone,
                    'status' => '启用', 'address' => $pr->address,
                    'aliases' => $this->jsonValue($pr->aliases) ?: [], 'contact' => $pr->contact,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->logOp($request, '清除数据', '一键清除业务数据' . ($backupFile ? "（清除前已备份 {$backupFile}）" : ''));
        return response()->json(['ok' => true, 'backup' => $backupFile, 'cleared' => $cleared]);
    }

    /** 递归删除目录（一键清除考勤证明附件文件用） */
    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) return;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            if ($file->isDir()) @rmdir($file->getPathname());
            else @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    public function downloadBackup(Request $request)
    {
        $account = $this->requireAccount($request); if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $name = basename((string) $request->input('f')); $path = 'backups/' . $name;
        if ($name === '' || !Storage::disk('local')->exists($path)) return response()->json(['ok' => false, 'error' => '文件不存在'], 404);
        return Storage::disk('local')->download($path, $name, ['Content-Type' => 'application/zip']);
    }

    public function users(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $rows = DB::table('payroll_accounts')->orderBy('legacy_id')->get();
        $staffMap = DB::table('payroll_staff')->select('legacy_id', 'name', 'project_name', 'dept_path', 'deleted')->get()
            ->keyBy('legacy_id');
        $users = $rows->map(function ($a) use ($staffMap) {
            $bound = isset($a->staff_id) ? ($staffMap[$a->staff_id] ?? null) : null;
            $data = json_decode((string) ($a->data ?? ''), true) ?: [];
            return [
                'id' => $a->legacy_id, 'username' => $a->username, 'name' => $a->name,
                'role' => $a->role, 'project' => $a->project_name,
                'lines' => is_array($data['lines'] ?? null) ? array_values($data['lines']) : [],
                'staff_id' => $a->staff_id, 'enabled' => (bool) $a->enabled,
                'staff_name' => $bound?->name, 'staff_dept' => $bound?->dept_path,
                'staff_deleted' => $bound ? (bool) $bound->deleted : null,
            ];
        });
        return response()->json(['ok' => true, 'users' => $users]);
    }

    public function roles(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $roles = DB::table('payroll_roles')->get()->map(function ($role) {
            $role->id = $role->role_key;
            // 只返回当前仍有效的权限点，剔除已下线模块残留的旧权限
            $role->perms = \App\Services\AppModules::filterPerms($this->jsonValue($role->permissions) ?: []);
            unset($role->role_key, $role->permissions);
            return $role;
        });
        return response()->json(['ok' => true, 'roles' => $roles, 'app_modules' => \App\Services\AppModules::tree()]);
    }

    public function saveUser(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $input = $request->input('user');
        if (!is_array($input) || trim((string) ($input['username'] ?? '')) === '') {
            return response()->json(['ok' => false, 'error' => '账号数据无效'], 400);
        }
        $role = DB::table('payroll_roles')->where('role_key', $input['role'] ?? 'viewer')->first();
        if (!$role) return response()->json(['ok' => false, 'error' => '账号类型不存在'], 400);
        $id = (int) ($input['id'] ?? 0);
        // 绑定人员（内置 admin 豁免，其余账号必须绑定人员）
        $staffIdProvided = array_key_exists('staff_id', $input);
        $staffId = $staffIdProvided && $input['staff_id'] !== '' && $input['staff_id'] !== null ? (int) $input['staff_id'] : null;
        if (!$staffIdProvided && $id) {
            $staffId = (int) (DB::table('payroll_accounts')->where('legacy_id', $id)->value('staff_id') ?? 0) ?: null;
        }
        $bound = null;
        if ($role->role_key !== 'admin') {
            if ($staffId) {
                $bound = DB::table('payroll_staff')->where('legacy_id', $staffId)->first();
                if (!$bound) return response()->json(['ok' => false, 'error' => '绑定人员不存在'], 400);
            } elseif (!$id) {
                return response()->json(['ok' => false, 'error' => '请先选择要绑定的人员（一人一号）'], 400);
            }
            // 一人一号唯一约束
            $dupQuery = DB::table('payroll_accounts')->where('staff_id', $staffId)->whereNotNull('staff_id');
            if ($id) $dupQuery->where('legacy_id', '!=', $id);
            if ($staffId && $dupQuery->exists()) {
                return response()->json(['ok' => false, 'error' => '该人员已开通账号，一人一号不可重复开通'], 409);
            }
        }
        // 项目由所绑人员自动带出（项目账号不再手选）
        if ($role->scope === 'project') {
            $project = $bound ? $bound->project_name : trim((string) ($input['project'] ?? ''));
            if ($project === '') return response()->json(['ok' => false, 'error' => '项目账号必须绑定项目（或选择已绑定人员自动带出）'], 400);
        } else {
            $project = $bound ? $bound->project_name : null;
            // 老账号（未绑定人员）切到只读/员工自助等类型时保留原项目，避免丢失后无法改回项目账号
            if ($id && $project === null) {
                $oldProject = DB::table('payroll_accounts')->where('legacy_id', $id)->value('project_name');
                if ($oldProject) $project = $oldProject;
            }
        }
        $data = ['name' => $bound ? $bound->name : trim((string) ($input['name'] ?? '')), 'role' => $role->role_key, 'project' => $project];
        // 采购可填报条线：仅项目范围账号生效；空数组 = 全部条线（兼容老账号）
        $validLines = ['环境', '绿化', '工程', '秩序', '行政'];
        $lines = [];
        $linesProvided = array_key_exists('lines', $input);
        if ($role->scope === 'project' && $linesProvided && is_array($input['lines'])) {
            $lines = array_values(array_intersect($validLines, array_map('strval', $input['lines'])));
        }
        $data['lines'] = $lines;
        $password = (string) ($input['password'] ?? '');
        $enabled = array_key_exists('enabled', $input) ? (bool) $input['enabled'] : true;
        if ($id) {
            $old = DB::table('payroll_accounts')->where('legacy_id', $id)->first();
            if (!$old) return response()->json(['ok' => false, 'error' => '账号不存在'], 404);
            // 行内快速改类型等部分更新场景未传 enabled 时，保留原启用状态，避免把已停用账号意外启用
            if (!array_key_exists('enabled', $input)) $enabled = (bool) $old->enabled;
            $oldData = json_decode((string) ($old->data ?? ''), true) ?: [];
            if (!$linesProvided && $role->scope === 'project') {
                $lines = is_array($oldData['lines'] ?? null) ? array_values($oldData['lines']) : [];
            }
            $oldData['lines'] = $lines;
            $update = ['name' => $data['name'], 'role' => $data['role'], 'project_name' => $project,
                'staff_id' => $staffId, 'enabled' => $enabled, 'data' => json_encode($oldData, JSON_UNESCAPED_UNICODE),
                'updated_at' => now()];
            if ($password !== '') {
                if (strlen($password) < 8) return response()->json(['ok' => false, 'error' => '密码至少8位'], 400);
                $update['password_hash'] = Hash::make($password); // 新密码一律 bcrypt，不再写无盐 SHA-256
                // 管理员重置密码后，下次登录须修改密码
                $oldData['must_change_password'] = true;
                $update['data'] = json_encode($oldData, JSON_UNESCAPED_UNICODE);
            }
            DB::table('payroll_accounts')->where('legacy_id', $id)->update($update);
            $this->logOp($request, '账号管理', "修改账号 {$old->username}（角色 {$role->role_key}）");
            return response()->json(['ok' => true]);
        }
        if (strlen($password) < 8) return response()->json(['ok' => false, 'error' => '密码至少8位'], 400);
        if (DB::table('payroll_accounts')->where('username', $input['username'])->exists()) {
            return response()->json(['ok' => false, 'error' => '用户名已存在'], 409);
        }
        $newId = (int) (DB::table('payroll_accounts')->max('legacy_id') ?? 0) + 1;
        // 落库 data 前剔除明文密码，避免密码被持久化到 JSON 扩展字段
        $dataInput = $input; unset($dataInput['password']);
        $dataInput['lines'] = $lines;
        $dataInput['must_change_password'] = true; // 新账号首次登录须修改初始密码
        DB::table('payroll_accounts')->insert(['legacy_id' => $newId, 'username' => $input['username'],
            'name' => $data['name'], 'role' => $data['role'], 'project_name' => $project,
            'staff_id' => $staffId, 'enabled' => $enabled,
            'password_hash' => Hash::make($password), 'data' => json_encode($dataInput, JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now()]);
        $this->logOp($request, '账号管理', "新增账号 {$input['username']}（角色 {$role->role_key}）");
        return response()->json(['ok' => true, 'id' => $newId]);
    }

    /** POST /api/users/status — 账号启用/停用 */
    public function setUserStatus(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $id = (int) $request->input('id');
        if (DB::table('payroll_accounts')->where('legacy_id', $id)->doesntExist()) {
            return response()->json(['ok' => false, 'error' => '账号不存在'], 404);
        }
        $enabled = (bool) $request->input('enabled', true);
        $username = (string) (DB::table('payroll_accounts')->where('legacy_id', $id)->value('username') ?? ('#' . $id));
        DB::table('payroll_accounts')->where('legacy_id', $id)->update([
            'enabled' => $enabled, 'updated_at' => now(),
        ]);
        $this->logOp($request, '账号管理', "账号 {$username} " . ($enabled ? '启用' : '停用'));
        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/users/delete — 删除账号（不可恢复）
     * 约束：不能删当前登录账号、不能删 admin 内置账号（管理员请用停用）；
     * 账号记录删除后其已发放的令牌立即失效（ApiController::account 每次按 id 查库）。
     */
    public function deleteUser(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        $id = (int) $request->input('id');
        $row = DB::table('payroll_accounts')->where('legacy_id', $id)->first();
        if (!$row) return response()->json(['ok' => false, 'error' => '账号不存在'], 404);
        if ((int) $row->id === (int) $account->id) {
            return response()->json(['ok' => false, 'error' => '不能删除当前登录的账号'], 400);
        }
        if ((string) $row->role === 'admin' || (string) $row->username === 'admin') {
            return response()->json(['ok' => false, 'error' => '管理员账号不能删除，如需禁止登录请用「停用」'], 400);
        }
        DB::table('payroll_accounts')->where('legacy_id', $id)->delete();
        $this->logOp($request, '账号管理', "删除账号 {$row->username}（角色 {$row->role}）");
        return response()->json(['ok' => true]);
    }

    public function saveRoles(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') return response()->json(['ok' => false, 'error' => '无权'], 403);
        foreach ((array) $request->input('roles', []) as $role) {
            $id = trim((string) ($role['id'] ?? ''));
            $name = trim((string) ($role['name'] ?? ''));
            if ($id === '' || $name === '') continue;
            // 保存时剔除已下线模块的旧权限点，避免后台残留无效数据
            $perms = \App\Services\AppModules::filterPerms((array) ($role['perms'] ?? []));
            DB::table('payroll_roles')->updateOrInsert(['role_key' => $id], [
                'name' => $name, 'scope' => in_array($role['scope'] ?? 'all', ['all', 'project'], true) ? $role['scope'] : 'all',
                'permissions' => json_encode($perms, JSON_UNESCAPED_UNICODE),
                'data' => json_encode($role, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now(),
            ]);
        }
        $this->logOp($request, '角色权限', '保存角色与权限配置');
        return response()->json(['ok' => true]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        $old = (string) $request->input('old'); $new = (string) $request->input('new');
        if (strlen($new) < 8) return response()->json(['ok' => false, 'error' => '新密码至少8位'], 400);
        // 只认 bcrypt（与登录口径一致；无盐 SHA-256 兼容已随终检移除）
        $storedHash = (string) $account->password_hash;
        $oldValid = Hash::check($old, $storedHash);
        if (!$oldValid) {
            return response()->json(['ok' => false, 'error' => '原密码错误'], 400);
        }
        if ($new === $old) {
            return response()->json(['ok' => false, 'error' => '新密码不能与原密码相同'], 400);
        }
        $accData = json_decode((string) ($account->data ?? ''), true) ?: [];
        unset($accData['must_change_password']);
        DB::table('payroll_accounts')->where('id', $account->id)->update([
            'password_hash' => Hash::make($new),
            'data' => json_encode($accData, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
        $this->logOp($request, '修改密码', '修改登录密码');
        return response()->json(['ok' => true]);
    }
}
