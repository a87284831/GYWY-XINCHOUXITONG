<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\DingtalkCrypto;
use App\Services\DingtalkCryptoException;
use App\Services\DingtalkService;

class DingtalkCallbackController extends ApiController
{
    public function __construct(private readonly DingtalkService $dt) {}

    public function status(): JsonResponse
    {
        $account = $this->requireAccount(request());
        if ($account instanceof JsonResponse) return $account;

        return response()->json(['ok' => true, 'data' => $this->dt->getSyncStatus()]);
    }

    public function getConfig(): JsonResponse
    {
        $account = $this->requireAccount(request());
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅管理员可操作'], 403);
        }

        $cfg = $this->dt->getConfig();
        if (!empty($cfg['app_secret'])) {
            $cfg['app_secret_masked'] = substr($cfg['app_secret'], 0, 6) . '****' . substr($cfg['app_secret'], -4);
            unset($cfg['app_secret']);
        }
        if (!empty($cfg['callback_aes_key'])) {
            // 43 字符 AES 密钥只展示首尾，避免完整泄露
            $cfg['callback_aes_key_masked'] = substr($cfg['callback_aes_key'], 0, 6) . '****' . substr($cfg['callback_aes_key'], -4);
            unset($cfg['callback_aes_key']);
        }
        return response()->json(['ok' => true, 'config' => $cfg]);
    }

    public function saveConfig(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅管理员可操作'], 403);
        }

        $allowed = ['app_key', 'app_secret', 'agent_id', 'callback_token', 'callback_aes_key'];
        $config = [];
        foreach ($allowed as $key) {
            $val = $request->input($key);
            if ($val !== null && $val !== '') {
                $config[$key] = (string) $val;
            }
        }
        if (empty($config)) {
            return response()->json(['ok' => false, 'error' => '没有可保存的配置项'], 400);
        }

        $this->dt->saveConfig($config);
        return response()->json(['ok' => true, 'message' => '配置已保存']);
    }

    public function syncNow(Request $request): JsonResponse
    {
        $account = $this->requireAccount($request);
        if ($account instanceof JsonResponse) return $account;
        if ($account->role !== 'admin') {
            return response()->json(['ok' => false, 'error' => '仅管理员可操作'], 403);
        }

        if (!$this->dt->configured()) {
            return response()->json(['ok' => false, 'error' => '钉钉尚未配置 AppKey/AppSecret'], 400);
        }

        $lock = Cache::lock('dingtalk-sync', 600);
        if (!$lock->get()) {
            return response()->json(['ok' => false, 'error' => '同步任务正在执行中，请稍后再试'], 409);
        }

        try {
            $start = microtime(true);
            $report = $this->runFullSync();
            $elapsed = round(microtime(true) - $start, 1);

            $this->dt->saveConfig([
                'sync_status' => 'success',
                'last_sync_at' => date('Y-m-d H:i:s'),
                'last_sync_count' => (string) $report['dingtalk_users'],
            ]);

            return response()->json([
                'ok' => true,
                'message' => "同步完成，耗时 {$elapsed}s",
                'report' => $report,
                'elapsed' => $elapsed,
            ]);
        } catch (\Throwable $e) {
            $this->dt->saveConfig(['sync_status' => 'failed']);
            Log::error('钉钉同步失败: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json([
                'ok' => false,
                'error' => '同步失败: ' . $e->getMessage(),
            ], 500);
        } finally {
            $lock->release();
        }
    }

    /**
     * 钉钉回调入口（P0 安全修复 2026-09-30）。
     * 钉钉推送为 AES 加密报文（{"encrypt":...}），请求 query 携带签名；
     * 必须验签+解密后才分发事件，并以加密 success 应答（钉钉 1500ms 内校验）。
     * 验签失败/解密失败 → 403 拒绝并记日志；未配置回调密钥 → 503。
     */
    public function handle(Request $request): JsonResponse
    {
        $cfg = $this->dt->getConfig();
        $token = (string) ($cfg['callback_token'] ?? '');
        $aesKey = (string) ($cfg['callback_aes_key'] ?? '');
        $appKey = (string) ($cfg['app_key'] ?? '');
        if ($token === '' || $aesKey === '' || $appKey === '') {
            Log::warning('钉钉回调被拒绝: 回调配置不完整（需 callback_token/callback_aes_key/app_key）', ['ip' => $request->ip()]);
            return response()->json(['ok' => false, 'error' => 'callback not configured'], 503);
        }

        $signature = (string) ($request->query('msg_signature') ?? $request->query('signature') ?? '');
        $timestamp = (string) ($request->query('timestamp') ?? $request->query('timeStamp') ?? '');
        $nonce = (string) $request->query('nonce', '');
        $encrypt = (string) (json_decode($request->getContent(), true)['encrypt'] ?? '');
        if ($signature === '' || $timestamp === '' || $nonce === '' || $encrypt === '') {
            Log::warning('钉钉回调被拒绝: 缺少回调参数', ['ip' => $request->ip()]);
            return response()->json(['ok' => false, 'error' => 'missing callback params'], 400);
        }

        try {
            $crypto = new DingtalkCrypto($token, $aesKey, $appKey);
            $plain = $crypto->decryptMsg($signature, $timestamp, $nonce, $encrypt);
        } catch (DingtalkCryptoException $e) {
            Log::warning('钉钉回调被拒绝: ' . $e->getMessage(), ['code' => $e->getCode(), 'ip' => $request->ip()]);
            return response()->json(['ok' => false, 'error' => 'invalid callback'], 403);
        }

        $body = json_decode($plain, true) ?: [];
        $eventType = (string) ($body['EventType'] ?? '');

        try {
            switch ($eventType) {
                case 'check_url':
                    break; // URL 有效性验证，仅需加密 success 应答
                case 'user_add_org':
                case 'user_modify_org':
                    $this->handleUserChange($body);
                    break;
                case 'user_leave_org':
                    $this->handleUserLeave($body);
                    break;
                case 'org_dept_create':
                case 'org_dept_modify':
                case 'org_dept_remove':
                    Cache::forget('dingtalk_depts_tree'); // P1-4: 使部门树缓存失效
                    $this->handleDeptChange($body);
                    break;
                default:
                    Log::info('钉钉回调: 未订阅的事件类型', ['event' => $eventType]);
            }
        } catch (\Throwable $e) {
            // 业务处理失败不影响加密 success 应答；钉钉侧超时会重试，处理逻辑幂等
            Log::error('钉钉回调处理异常: ' . $e->getMessage(), ['event' => $eventType, 'trace' => $e->getTraceAsString()]);
        }

        return response()->json(json_decode($crypto->encryptMsg('success'), true));
    }

    // ─── 全量同步 ────────────────────────────────────────────

    public function runFullSync(): array
    {
        // P1-2: 先完成全部钉钉 API 拉取，再开事务写库；中途失败整体回滚，避免半同步状态。
        $stats = ['new' => 0, 'updated' => 0, 'skip' => 0, 'offboard' => 0, 'offboard_new' => 0, 'roster' => 0,
                  // 花名册字段级问题（如钉钉薪资栏返回 true 等非数值）：跳过坏字段保留本地原值，不阻断同步
                  'roster_field_errors' => 0, 'roster_field_error_items' => []];
        $maxId = (int) DB::table('payroll_staff')->max('legacy_id');

        $depts = $this->dt->getAllDepartments();
        $users = $this->dt->getAllUsers($depts);
        $dismissed = $this->dt->getDismissedUsers();
        // dimInfos: uid => ['name','last_work_date','main_dept_id'] (real resignation data)
        $dimInfos = $this->dt->getDismissedUserInfos(array_keys($dismissed));
        // 员工离职记录：dimissionInfos 实测对多数离职人员不返回 lastWorkDay/整人缺失，
        // 真实离职日期以通讯录 empLeaveRecords 的 leaveTime 为准（兜底并回填档案 resign_date）
        $leaveRecords = [];
        try {
            $leaveRecords = (array) $this->dt->getLeaveRecords(now()->subDays(360)->format('Y-m-d\TH:i:s\Z'));
        } catch (\Throwable $e) {
            Log::warning('钉钉离职记录 empLeaveRecords 拉取失败，本次不回填离职日期: ' . $e->getMessage());
        }

        DB::beginTransaction();
        try {
            $this->syncFullSyncInTransaction($stats, $maxId, $depts, $users, $dismissed, $dimInfos, $leaveRecords);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $stats;
    }

    private function syncFullSyncInTransaction(array &$stats, int $maxId, array $depts, array $users, array $dismissed, array $dimInfos, array $leaveRecords = []): void
    {
        $changedUserIds = [];
        $newOffboardUids = [];

        $this->syncOrgTree($depts);

        // 预先批量拉取在职人员花名册：项目归属优先取花名册「主部门id」；
        // 结果同时作为后续花名册字段同步的缓存复用，不增加额外接口调用。
        $preRoster = [];
        foreach (array_chunk(array_keys($users), 50) as $batch) {
            $batchRoster = $this->dt->getRosterData($batch);
            foreach ($batchRoster as $ruid => $fields) $preRoster[(string) $ruid] = $fields;
            usleep(100000);
        }

        foreach ($users as $uid => $u) {
            $result = $this->syncOneUser($uid, $u, $depts, $maxId, $preRoster[(string) $uid] ?? []);
            $stats[$result]++;
            if ($result !== 'skip') {
                $changedUserIds[$uid] = true;
            }
        }

        $today = date('Y-m-d');
        $resolveDimDept = function ($uid) use ($dimInfos, $depts) {
            $mdid = $dimInfos[$uid]['main_dept_id'] ?? null;
            if (!$mdid) return ['未分配项目', '', 0];
            $pathNames = $this->dt->getDeptPath($mdid, $depts);
            $orgLocalId = (int) (DB::table('org_nodes')->where('dingtalk_dept_id', (string) $mdid)->value('id') ?? 0);
            return [$pathNames[1] ?? '未分配项目', implode('/', $pathNames), $orgLocalId];
        };

        $existing = DB::table('payroll_staff')
            ->where('deleted', false)
            ->whereNotNull('dingtalk_userid')
            ->get(['id', 'name', 'dingtalk_userid', 'status']);

        $dtUserMap = array_flip(array_keys($users));

        $offboardUids = [];
        foreach ($existing as $row) {
            $uid = $row->dingtalk_userid;
            if (!isset($dtUserMap[$uid]) && isset($dismissed[$uid]) && $row->status !== '离职') {
                $realDate = ($dimInfos[$uid]['last_work_date'] ?? null)
                    ?: ($leaveRecords[(string) $uid]['leave_time'] ?? null);
                $upd = [
                    'status' => '离职',
                    'resign_date' => $realDate,
                    'updated_at' => now(),
                ];
                $rname = $dimInfos[$uid]['name'] ?? '';
                if ($rname !== '' && $row->name === '待同步') $upd['name'] = $rname;
                [$proj, $deptPath, $orgLocalId] = $resolveDimDept($uid);
                if ($proj !== '未分配项目') {
                    $upd['project_name'] = $proj;
                    if ($deptPath) $upd['dept_path'] = $deptPath;
                    if ($orgLocalId) $upd['org_id'] = $orgLocalId;
                }
                DB::table('payroll_staff')->where('id', $row->id)->update($upd);
                $stats['offboard']++;
                $offboardUids[] = $uid;
            }
        }

        $existingUids = [];
        foreach ($existing as $row) {
            $existingUids[$row->dingtalk_userid] = true;
        }
        foreach ($dismissed as $uid => $_) {
            if (isset($existingUids[$uid]) || isset($dtUserMap[$uid])) continue;
            $maxId++;
            $info = $dimInfos[$uid] ?? [];
            $realName = ($info['name'] ?? '') ?: ($leaveRecords[(string) $uid]['name'] ?? '');
            $realDate = ($info['last_work_date'] ?? null)
                ?: ($leaveRecords[(string) $uid]['leave_time'] ?? null);
            [$proj, $deptPath, $orgLocalId] = $resolveDimDept($uid);
            DB::table('payroll_staff')->insert([
                'legacy_id' => $maxId,
                'dingtalk_userid' => $uid,
                'name' => $realName !== '' ? $realName : '待同步',
                'project_name' => $proj,
                'dept_path' => $deptPath,
                'org_id' => $orgLocalId ?: null,
                'status' => '离职',
                'resign_date' => $realDate,
                'fixed_monthly' => 0,
                'base_salary' => 0,
                'deleted' => false,
                'is_manager' => false,
                'is_case_field' => false,
                // 岗位职级未知（离职花名册无此字段），不得伪造为 'staff'，前端显示「—」
                'person_type' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $stats['offboard_new']++;
            $newOffboardUids[] = $uid;
        }

        // 自愈修复：历史上因详情接口报错落成「待同步」占位的离职行，
        // 详情接口恢复正常后，重跑同步即补全姓名/离职日期/项目归属
        foreach ($existing as $row) {
            $uid = (string) $row->dingtalk_userid;
            $info = $dimInfos[$uid] ?? null;
            $rec = $leaveRecords[$uid] ?? null;
            if ($row->name !== '待同步' || (!$info && !$rec)) continue;
            $upd = ['updated_at' => now()];
            $nm = ($info['name'] ?? '') ?: ($rec['name'] ?? '');
            if ($nm !== '') $upd['name'] = $nm;
            $realDate = ($info['last_work_date'] ?? null) ?: ($rec['leave_time'] ?? null);
            if ($realDate) $upd['resign_date'] = $realDate;
            if (!empty($rec['mobile'])) {
                $dataRow = DB::table('payroll_staff')->where('id', $row->id)->first(['data']);
                $dataArr = json_decode($dataRow->data ?? '{}', true) ?: [];
                $dataArr['phone'] = $rec['mobile'];
                $upd['data'] = json_encode($dataArr, JSON_UNESCAPED_UNICODE);
            }
            if ($info) {
                [$proj, $deptPath, $orgLocalId] = $resolveDimDept($uid);
                if ($proj !== '未分配项目') {
                    $upd['project_name'] = $proj;
                    if ($deptPath) $upd['dept_path'] = $deptPath;
                    if ($orgLocalId) $upd['org_id'] = $orgLocalId;
                }
            }
            DB::table('payroll_staff')->where('id', $row->id)->update($upd);
            $stats['repair'] = ($stats['repair'] ?? 0) + 1;
        }

        // 离职日期回填：所有「离职但缺离职日期」的档案（不限于“待同步”占位行），
        // 用 empLeaveRecords（近 360 天，钉钉接口限制）补全；dimissionInfos 的 lastWorkDay 优先
        $missingResign = DB::table('payroll_staff')
            ->where('deleted', false)->where('status', '离职')
            ->where(function ($q) {
                $q->whereNull('resign_date')->orWhere('resign_date', '');
            })
            ->whereNotNull('dingtalk_userid')->where('dingtalk_userid', '!=', '')
            ->get(['id', 'dingtalk_userid', 'name']);
        foreach ($missingResign as $row) {
            $uid = (string) $row->dingtalk_userid;
            $rec = $leaveRecords[$uid] ?? null;
            $date = ($dimInfos[$uid]['last_work_date'] ?? null) ?: ($rec['leave_time'] ?? null);
            if (!$date) continue;
            $upd = ['resign_date' => $date, 'updated_at' => now()];
            if ((string) $row->name === '待同步' && !empty($rec['name'])) $upd['name'] = $rec['name'];
            DB::table('payroll_staff')->where('id', $row->id)->update($upd);
            $stats['leave_repair'] = ($stats['leave_repair'] ?? 0) + 1;
        }
        // 同步结果可观测：仍缺离职日期的人数（多为超出钉钉离职记录 360 天查询窗口的历史离职）
        $stats['resigned_missing_date'] = DB::table('payroll_staff')
            ->where('deleted', false)->where('status', '离职')
            ->where(function ($q) {
                $q->whereNull('resign_date')->orWhere('resign_date', '');
            })
            ->count();

        // 花名册批次覆盖全体（含离职）：钉钉花名册对离职早期人员仍保留完整字段
        // （实测：离职次日仍返回计划转正日期/入职时间/薪资等），离职后这些字段不再刷新会导致
        // 计划转正日期等试用期兜底信号永久缺失；档案已删的历史离职人员接口空返回，无害且不计告警
        $allStaffUids = DB::table('payroll_staff')
            ->where('deleted', false)
            ->whereNotNull('dingtalk_userid')->where('dingtalk_userid', '!=', '')
            ->pluck('dingtalk_userid')->toArray();
        $rosterUids = array_values(array_unique(array_merge($allStaffUids, array_keys($changedUserIds), $newOffboardUids, $offboardUids)));
        if (!empty($rosterUids)) {
            $rosterStaff = DB::table('payroll_staff')
                ->whereIn('dingtalk_userid', $rosterUids)
                ->where('deleted', false)
                ->orderBy('id')
                ->get(['id', 'dingtalk_userid']);
            $idMap = array_column($rosterStaff->all(), 'id', 'dingtalk_userid');

            $rosterReturned = [];
            // dbId => [['field'=>中文名,'raw'=>展示值], ...] 或异常说明字符串
            $rosterPersonIssues = [];
            $rosterCache = $preRoster;
            foreach (array_chunk($rosterUids, 50) as $batch) {
                $needFetch = [];
                foreach ($batch as $uid) {
                    if (!isset($rosterCache[(string) $uid])) $needFetch[] = (string) $uid;
                }
                if ($needFetch) {
                    $fetched = $this->dt->getRosterData($needFetch);
                    foreach ($fetched as $uid => $fields) $rosterCache[(string) $uid] = $fields;
                    usleep(100000);
                }
                foreach ($batch as $uid) {
                    $uidKey = (string) $uid;
                    if (!isset($rosterCache[$uidKey])) continue;
                    $fields = $rosterCache[$uidKey];
                    $rosterReturned[$uidKey] = true;
                    $dbId = $idMap[$uid] ?? null;
                    if (!$dbId) continue;
                    try {
                        $skips = $this->applyRosterFields($dbId, $fields);
                        if ($skips) $rosterPersonIssues[$dbId] = array_merge($rosterPersonIssues[$dbId] ?? [], $skips);
                    } catch (\Throwable $e) {
                        // 单个人的坏数据不得炸掉全公司花名册同步（2026-10-04 SQL 1366 事故教训）
                        Log::warning('钉钉花名册逐人同步异常，已跳过该人本次花名册更新', [
                            'staff_db_id' => $dbId, 'error' => $e->getMessage(),
                        ]);
                        $rosterPersonIssues[$dbId][] = '同步异常：' . $e->getMessage();
                    }
                    $stats['roster']++;
                }
            }

            // 汇总字段级/人员级问题，带上姓名返回给前端弹窗（同步仍判为成功）
            if ($rosterPersonIssues) {
                $nameMap = DB::table('payroll_staff')
                    ->whereIn('id', array_keys($rosterPersonIssues))->pluck('name', 'id');
                foreach ($rosterPersonIssues as $dbId => $issues) {
                    $name = $nameMap[$dbId] ?? ('id:' . $dbId);
                    foreach ($issues as $issue) {
                        $detail = is_array($issue)
                            ? ($issue['field'] . ' = ' . $issue['raw'])
                            : $issue;
                        $stats['roster_field_error_items'][] = ['name' => $name, 'detail' => $detail];
                    }
                }
                $stats['roster_field_errors'] = count($stats['roster_field_error_items']);
            }

            // 可观测性（2026-10-01）：在职人员必须在花名册接口有返回，
            // 无返回多半是未在钉钉智能人事办理入职登记/花名册未启用，字段将静默缺失
            $stats['roster_total'] = count($rosterUids);
            $diffUids = array_diff($rosterUids, array_keys($rosterReturned));
            $missingUids = [];
            if (!empty($diffUids)) {
                $statusMap = DB::table('payroll_staff')
                    ->whereIn('dingtalk_userid', $diffUids)
                    ->pluck('status', 'dingtalk_userid');
                foreach ($diffUids as $uid) {
                    // 离职人员在花名册无返回是已知行为，不算缺失
                    if (($statusMap[$uid] ?? '') !== '离职') $missingUids[] = $uid;
                }
            }
            $stats['roster_missing'] = count($missingUids);
            if (!empty($missingUids)) {
                $missingNames = DB::table('payroll_staff')
                    ->whereIn('dingtalk_userid', $missingUids)
                    ->pluck('name')->all();
                Log::warning('钉钉花名册同步：以下在职人员在花名册接口无字段返回（多半未在钉钉智能人事办理入职登记），岗位职级/薪资/证件等花名册字段不会被同步', ['names' => $missingNames]);
            }
        }

        // (dimission info already applied at insert time via \$dimInfos above)

        // 人员状态统一按日期派生（2026-12-14 口径）：不取钉钉「员工状态」字段，
        // 有实际转正日→按实际；否则按预计转正日；两者都没有→试用。
        $stats['status_fixed'] = $this->syncDerivedStatus();

        $stats['dingtalk_users'] = count($users);
        $stats['dingtalk_depts'] = count($depts);
        $stats['dingtalk_dismissed'] = count($dismissed);
    }

    /**
     * 按日期重算全部在岗人员状态，返回实际变更人数。
     * 离职人员若离职日期为空则跳过（历史脏数据，避免被改回在职）。
     */
    private function syncDerivedStatus(): int
    {
        $today = date('Y-m-d');
        $fixed = 0;
        DB::table('payroll_staff')->where('deleted', false)->orderBy('id')
            ->chunkById(200, function ($rows) use ($today, &$fixed) {
                foreach ($rows as $r) {
                    if ((string) $r->status === '离职' && empty($r->resign_date)) continue;
                    $data = json_decode($r->data ?? '{}', true) ?: [];
                    $planned = $data['planned_regular_date'] ?? null;
                    $regular = \App\Services\StaffStatus::effectiveRegularDate(
                        $r->regular_date,
                        $r->hire_date ?? null,
                        $planned !== null ? (string)$planned : null
                    );
                    $derived = \App\Services\StaffStatus::derive(
                        $r->resign_date,
                        $regular,
                        $today,
                        $planned
                    );
                    if ((string) $r->status === $derived) continue;
                    DB::table('payroll_staff')->where('id', $r->id)->update([
                        'status' => $derived, 'updated_at' => now(),
                    ]);
                    $fixed++;
                }
            });
        return $fixed;
    }

    // ─── 组织树同步 ──────────────────────────────────────────

    private function syncOrgTree(array $depts): void
    {
        $dtNodeMap = [];
        foreach (DB::table('org_nodes')->whereNotNull('dingtalk_dept_id')->get() as $row) {
            $dtNodeMap[$row->dingtalk_dept_id] = ['id' => $row->id, 'name' => $row->name, 'parent_id' => $row->parent_id];
        }

        if (!isset($dtNodeMap[399655832])) {
            $id = DB::table('org_nodes')->insertGetId([
                'parent_id' => null,
                'type' => 'company',
                'name' => '万城服务',
                'dingtalk_dept_id' => '399655832',
                'sort_order' => 0,
                'enabled' => true,
                'hidden' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $dtNodeMap[399655832] = ['id' => $id, 'name' => '万城服务', 'parent_id' => null];
        }

        uasort($depts, fn($a, $b) => $a['level'] <=> $b['level']);
        foreach ($depts as $dtId => $d) {
            $parentDtId = $d['parent_id'];
            if (!isset($dtNodeMap[$parentDtId])) continue;

            $parentId = $dtNodeMap[$parentDtId]['id'];
            $type = match ($d['level']) {
                2 => 'project',
                default => 'department',
            };

            if (isset($dtNodeMap[$dtId])) {
                $node = $dtNodeMap[$dtId];
                $needsUpdate = $node['name'] !== $d['name'] || (int) $node['parent_id'] !== (int) $parentId;
                if ($needsUpdate) {
                    DB::table('org_nodes')->where('id', $node['id'])->update([
                        'name' => $d['name'],
                        'parent_id' => $parentId,
                        'updated_at' => now(),
                    ]);
                    $dtNodeMap[$dtId]['name'] = $d['name'];
                    $dtNodeMap[$dtId]['parent_id'] = $parentId;
                }
                continue;
            }

            $id = DB::table('org_nodes')->insertGetId([
                'parent_id' => $parentId,
                'type' => $type,
                'name' => $d['name'],
                'dingtalk_dept_id' => (string) $dtId,
                'sort_order' => 0,
                'enabled' => true,
                'hidden' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $dtNodeMap[$dtId] = ['id' => $id, 'name' => $d['name'], 'parent_id' => $parentId];
        }
    }

    // ─── 共享辅助方法 ────────────────────────────────────────

    private function parseHireDate(mixed $raw): ?string
    {
        $raw = (int) ($raw ?: 0);
        $ts = intdiv($raw, 1000);
        return ($raw > 0 && $ts > 946684800) ? date('Y-m-d', $ts) : null;
    }

    /**
     * 解析钉钉花名册「调薪生效日期」字段：兼容毫秒/秒时间戳、2026-12-01 / 2026/12/1 / 2026年12月1日、20260101。
     * 时间戳按 Asia/Shanghai 取日期（钉钉返回 UTC 毫秒，直接用 date() 会早一天）。
     * 解析不出来返回 null，调用方回退「同步当月 1 号」。
     */
    public static function parseRosterDate(mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === []) return null;
        if (is_array($raw)) {
            foreach (['value', 'date', 'text'] as $k) {
                if (isset($raw[$k])) return self::parseRosterDate($raw[$k]);
            }
            return null;
        }
        if (is_string($raw) && preg_match('/^(\d{4})(\d{2})(\d{2})$/', trim($raw), $m8)
            && checkdate((int)$m8[2], (int)$m8[3], (int)$m8[1])) {
            return sprintf('%04d-%02d-%02d', (int)$m8[1], (int)$m8[2], (int)$m8[3]);
        }
        if (is_numeric($raw)) {
            $num = (int) round((float)$raw);
            $sec = $num > 9999999999 ? intdiv($num, 1000) : $num;
            if ($sec > 946684800 && $sec < 4102444800) {
                $d = new \DateTime('@' . $sec);
                $d->setTimezone(new \DateTimeZone('Asia/Shanghai'));
                return $d->format('Y-m-d');
            }
            return null;
        }
        $s = trim((string)$raw);
        if (preg_match('/^(\d{4})\D?(\d{1,2})\D?(\d{1,2})/u', $s, $m)) {
            $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
            return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        }
        return null;
    }

    /**
     * 钉钉日期值统一按 Asia/Shanghai 转 Y-m-d（离职日期等系统字段共用）。
     * 坑：`new DateTime('@' . $ts, $tz)` 的时区参数会被忽略（@ 时间戳强制 UTC），
     * 必须建对象后再 setTimezone，否则北京时间 12-01 00:00（= 11-30 16:00 UTC）会被转成 11-30，日期整体早一天。
     */
    public static function toShanghaiDate(string $raw): ?string
    {
        $v = trim($raw);
        if ($v === '') return null;
        if (ctype_digit($v) && strlen($v) >= 10) {
            $sec = (int) ($v > 9999999999 ? $v / 1000 : $v);
            $d = new \DateTime('@' . $sec);
            $d->setTimezone(new \DateTimeZone('Asia/Shanghai'));
            return $d->format('Y-m-d');
        }
        // 非法值交给上层捕获并计入同步错误报告（保持既有「单人失败不阻断整批」语义）
        return (new \DateTime($v, new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d');
    }

    private function resolveDeptContext(int $mainDeptId, array $depts): array
    {
        $pathNames = $mainDeptId ? $this->dt->getDeptPath($mainDeptId, $depts) : [];
        $orgLocalId = $mainDeptId ? (int) (DB::table('org_nodes')
            ->where('dingtalk_dept_id', (string) $mainDeptId)
            ->value('id') ?? 0) : 0;
        $pathStr = implode('/', $pathNames);
        return [
            'pathNames' => $pathNames,
            'pathStr' => $pathStr,
            'projectName' => $pathNames[1] ?? '未分配项目',
            'orgLocalId' => $orgLocalId,
            'isCase' => strpos($pathStr, '案场') !== false,
        ];
    }

    /**
     * 解析人员项目部门上下文：优先取花名册「主部门id」（其次唯一同名「主部门」），
     * 花名册缺失/无效/部门已不存在时回退通讯录 dept_id_list 首个部门。
     */
    private function resolveDeptContextWithRoster(int $fallbackDeptId, array $depts, array $rosterFields = []): array
    {
        $candidateId = 0;
        $rawMain = $rosterFields['主部门id'] ?? null;
        if (is_numeric($rawMain) && (int) $rawMain > 0) {
            $candidateId = (int) $rawMain;
        } elseif (!empty($rosterFields['主部门']) && is_string($rosterFields['主部门'])) {
            $mainName = trim($rosterFields['主部门']);
            if ($mainName !== '') {
                $matches = [];
                foreach ($depts as $did => $d) {
                    if (trim((string) ($d['name'] ?? '')) === $mainName) $matches[] = (int) $did;
                }
                if (count($matches) === 1) $candidateId = $matches[0];
            }
        }
        if ($candidateId && isset($depts[$candidateId])) {
            $ctx = $this->resolveDeptContext($candidateId, $depts);
            if ($ctx['projectName'] !== '未分配项目') return $ctx;
        }
        return $this->resolveDeptContext($fallbackDeptId, $depts);
    }

    // ─── 单人员同步 ──────────────────────────────────────────

    private function syncOneUser(string $uid, array $u, array $depts, int &$maxId, array $rosterFields = []): string
    {
        $deptIds = $u['_dept_ids'] ?? [];
        if (empty($deptIds)) return 'skip';

        $ctx = $this->resolveDeptContextWithRoster((int) $deptIds[0], $depts, $rosterFields);
        $hireDate = $this->parseHireDate($u['hired_date'] ?? 0);
        $status = !empty($u['actual_confirm_date']) ? '正式' : '试用';
        $name = $u['name'] ?? '';
        $title = $u['title'] ?? '';
        $deptPath = $ctx['pathStr'];
        $now = now();

        // 仅匹配未删除档案：历史软删重复行不得拦截同步更新（董悦/徐振祥案例）
        $existing = DB::table('payroll_staff')
            ->where('dingtalk_userid', $uid)
            ->where('deleted', false)
            ->orderBy('id')
            ->first(['id', 'person_type', 'fixed_monthly', 'base_salary', 'regular_date',
                     'name', 'project_name', 'position', 'org_id', 'dept_path', 'hire_date', 'status']);

        if ($existing) {
            if ($existing->status === '离职') {
                DB::table('payroll_staff')->where('id', $existing->id)->update([
                    'status' => $status, 'resign_date' => null, 'updated_at' => $now,
                ]);
                return 'updated';
            }

            $changed = false;
            $updates = ['updated_at' => $now];
            $fields = [
                'name' => $name, 'project_name' => $ctx['projectName'], 'position' => $title,
                'org_id' => $ctx['orgLocalId'] ?: null, 'dept_path' => $deptPath,
                'status' => $status, 'resign_date' => null,
            ];
            if ($hireDate) $fields['hire_date'] = $hireDate;
            foreach ($fields as $k => $v) {
                if ((string) ($existing->$k ?? '') !== (string) $v) {
                    $changed = true;
                    $updates[$k] = $v;
                }
            }
            // phone 不在主表列，存 data JSON；getUserDetail 的 mobile 字段更新
            $phone = $u['mobile'] ?? '';
            if ($phone) {
                $row = DB::table('payroll_staff')->where('id', $existing->id)->first(['data']);
                $dataArr = json_decode($row->data ?? '{}', true) ?: [];
                if (($dataArr['phone'] ?? '') !== $phone) {
                    $dataArr['phone'] = $phone;
                    $updates['data'] = json_encode($dataArr, JSON_UNESCAPED_UNICODE);
                    $changed = true;
                }
            }
            if (!$changed) return 'skip';
            DB::table('payroll_staff')->where('id', $existing->id)->update($updates);
            return 'updated';
        }

        $sameName = DB::table('payroll_staff')
            ->where('name', $name)->where('project_name', $ctx['projectName'])
            ->where('deleted', false)->first(['id']);

        if ($sameName) {
            DB::table('payroll_staff')->where('id', $sameName->id)->update([
                'dingtalk_userid' => $uid, 'org_id' => $ctx['orgLocalId'] ?: null,
                'dept_path' => $deptPath, 'status' => $status,
                'resign_date' => null, 'updated_at' => $now,
            ]);
            return 'updated';
        }

        $maxId++;
        DB::table('payroll_staff')->insert([
            'legacy_id' => $maxId, 'dingtalk_userid' => $uid,
            'name' => $name, 'project_name' => $ctx['projectName'],
            'position' => $title, 'status' => $status,
            'fixed_monthly' => 0, 'base_salary' => 0, 'hire_date' => $hireDate,
            'org_id' => $ctx['orgLocalId'] ?: null, 'dept_path' => $deptPath,
            'is_manager' => false, 'is_case_field' => $ctx['isCase'],
            'person_type' => $ctx['isCase'] ? 'case' : 'staff',
            'deleted' => false,
            'data' => json_encode(['phone' => $u['mobile'] ?? ''], JSON_UNESCAPED_UNICODE),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return 'new';
    }

    // ─── 花名册字段映射 ──────────────────────────────────────

    private function applyRosterFields(int $dbId, array $fields): array
    {
        // 返回本次跳过的坏字段列表：['field' => 钉钉字段中文名, 'raw' => 原始值展示]
        $skipped = [];

        $dataMap = [
            '性别' => 'gender', '证件号码' => 'id_card', '学历' => 'education',
            '银行卡号' => 'bank_card', '开户行' => 'bank_name', '政治面貌' => 'politics',
            '所学专业' => 'major', '毕业院校' => 'school', '民族' => 'nation',
            '婚姻状况' => 'marital', '住址' => 'home_addr', '紧急联系人' => 'emergency_contact',
            '紧急联系人电话' => 'emergency_phone', '联系人电话' => 'emergency_phone_alt',
            '手机号' => 'phone', '招聘渠道' => 'recruit_channel', '籍贯' => 'hometown',
            // 薪酬档位：钉钉花名册单选（专员级/主管级/经理级），字段名需与钉钉逐字一致
            '薪酬档位' => 'pay_grade',
            // 补充花名册字段（2026-09-28）：人员档案所有字段均以钉钉同步为准，本地不再编辑
            '出生日期' => 'birth_date', '层级' => 'level',
            '劳动合同开始日期' => 'contract_start', '劳动合同结束日期' => 'contract_end',
            '毕业时间' => 'grad_date', '资格证书' => 'certificate',
            // 计划转正日期：员工离职后仍保留，是无实际转正日期离职人员绩效试用期判定的兜底信号
            '计划转正日期' => 'planned_regular_date',
        ];

        $systemMap = [
            '职位' => 'position', '入职时间' => 'hire_date',
            '离职日期' => 'resign_date',
        ];

        // 薪资列单独处理：钉钉侧可能返回布尔/文本等非数值（2026-10-04 线上 fixed_monthly='true' 事故），
        // 必须入口归一化——坏值跳过不写（保留本地原值），不能让 SQL 1366 炸掉整批同步。
        $dataUpdate = [];
        $staffRow = DB::table('payroll_staff')->where('id', $dbId)->first(['fixed_monthly', 'base_salary', 'hire_date', 'regular_date', 'data', 'name', 'status']);
        $isResigned = (string) ($staffRow->status ?? '') === '离职';
        $oldFixed = (float)($staffRow->fixed_monthly ?? 0);
        $oldBase = (float)($staffRow->base_salary ?? 0);
        $salaryChanged = false;
        $systemUpdate = [];
        foreach (['月度薪资标准' => 'fixed_monthly', '月度基本工资' => 'base_salary'] as $dtField => $dbField) {
            if (!array_key_exists($dtField, $fields)) continue;
            $raw = $fields[$dtField];
            if ($raw === null || $raw === '') continue;
            $num = $this->normalizeRosterMoney($raw);
            if ($num === null) {
                // 离职人员花名册薪资常残留 #N/A 等坏值：跳过且不告警，避免每次同步误报（石文涛案例）
                if (!$isResigned) {
                    $skipped[] = ['field' => $dtField, 'raw' => $this->displayRosterRaw($raw)];
                }
                continue;
            }
            $systemUpdate[$dbField] = $num;
            // 检测薪资变化（任一字段变动即触发 salary_history 追加）
            if ($dbField === 'fixed_monthly' && abs($num - $oldFixed) > 0.001) $salaryChanged = true;
            if ($dbField === 'base_salary' && abs($num - $oldBase) > 0.001) $salaryChanged = true;
        }

        // 调薪生效日期：钉钉花名册自定义字段（字段名须逐字为「调薪生效日期」）。
        // 有值则按它作为薪资段生效日；为空/无法解析则回退「同步当月 1 号」（历史口径）。
        $salaryEff = self::parseRosterDate($fields['调薪生效日期'] ?? null);

        // 调薪：钉钉无生效日期字段时按用户口径「整月生效」，以同步当月 1 号为生效日。
        // appendSalarySegment 会自动补全变更前基线，保证月中之前的天数不被新值覆盖。
        if ($salaryChanged) {
            $newFixed = $systemUpdate['fixed_monthly'] ?? $oldFixed;
            $newBase = $systemUpdate['base_salary'] ?? $oldBase;
            $eff = $salaryEff ?: now()->format('Y-m-01');
            $hireFirst = substr((string)($staffRow->hire_date ?? ''), 0, 10);
            if ($hireFirst !== '' && $eff < $hireFirst) $eff = $hireFirst;
            $data = json_decode($staffRow->data ?? '{}', true) ?: [];
            $data['salary_history'] = \App\Services\PayrollCalculator::appendSalarySegment(
                $data['salary_history'] ?? [],
                $staffRow->hire_date,
                $oldFixed, $oldBase,
                $eff,
                $newFixed, $newBase,
                ['type' => '调薪', 'note' => $salaryEff ? '钉钉花名册同步(指定生效日)' : '钉钉花名册同步']
            );
            // 合并到后续 dataUpdate，保证与其他花名册字段一起落库
            $dataUpdate = array_merge($dataUpdate, ['salary_history' => $data['salary_history']]);
            if ($salaryEff) $dataUpdate['salary_effective_date'] = $salaryEff;
        }

        foreach ($dataMap as $dtField => $dbField) {
            if (!empty($fields[$dtField])) {
                $dataUpdate[$dbField] = $fields[$dtField];
            }
        }

        if ($dataUpdate) {
            $row = DB::table('payroll_staff')->where('id', $dbId)->first(['data']);
            $existing = json_decode($row->data ?? '{}', true) ?: [];
            $merged = array_merge($existing, $dataUpdate);
            DB::table('payroll_staff')->where('id', $dbId)->update([
                'data' => json_encode($merged, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        }

        foreach ($systemMap as $dtField => $dbField) {
            if (!empty($fields[$dtField])) {
                $systemUpdate[$dbField] = $fields[$dtField];
            }
        }

        // 实际转正日期清洗：早于入职日期视为历史残留脏数据（再入职人员保留上一段任职转正日），
        // 有计划转正日则清掉实际转正日回落计划转正日；无计划转正日则按入职日兜底。
        $hireForRegular = self::parseRosterDate($fields['入职时间'] ?? null);
        if ($hireForRegular === null && !empty($staffRow->hire_date)) {
            $hireForRegular = substr((string) $staffRow->hire_date, 0, 10);
        }
        $existingDataForRegular = json_decode((string) ($staffRow->data ?? ''), true) ?: [];
        $plannedForRegular = !empty($fields['计划转正日期'])
            ? $fields['计划转正日期']
            : ($existingDataForRegular['planned_regular_date'] ?? null);
        $rawActualRegular = !empty($fields['实际转正日期'])
            ? (string) $fields['实际转正日期']
            : (string) ($staffRow->regular_date ?? '');
        $effectiveRegular = null;
        if ($rawActualRegular !== '') {
            $effectiveRegular = \App\Services\StaffStatus::effectiveRegularDate(
                $rawActualRegular,
                $hireForRegular,
                $plannedForRegular !== null ? (string) $plannedForRegular : null
            );
            $storedRegular = (string) ($staffRow->regular_date ?? '');
            if ($effectiveRegular === null) {
                if ($storedRegular !== '') $systemUpdate['regular_date'] = null;
            } elseif ($storedRegular !== $effectiveRegular) {
                $systemUpdate['regular_date'] = $effectiveRegular;
            }
        }

        // 历史“待同步”占位行：花名册返回了「姓名」但不在 systemMap 时也补全姓名，
        // 避免早期离职人员因 dimInfos/离职记录都查不到而永久显示待同步
        if (($staffRow->name ?? '') === '待同步' && !empty($fields['姓名'])) {
            $systemUpdate['name'] = trim((string) $fields['姓名']);
        }

        if (!empty($systemUpdate['resign_date'])) {
            $resign = self::toShanghaiDate((string)$systemUpdate['resign_date']);
            if ($resign === null) {
                unset($systemUpdate['resign_date']);
            } else {
                $systemUpdate['resign_date'] = $resign;
            }
        }

        // 人员状态一律由系统按日期派生（2026-12-14 口径），不再读取钉钉「员工状态」字段：
        // 有实际转正日→按实际；否则按预计转正日；两者都没有→试用。见 syncDerivedStatusAfterSync()。
        if (!empty($fields['实际转正日期']) && $effectiveRegular !== null) {
            // 仅作即时提示，最终以同步末尾的统一派生为准
            $systemUpdate['status'] = \App\Services\StaffStatus::derive(
                $systemUpdate['resign_date'] ?? null,
                $effectiveRegular,
                date('Y-m-d'),
                $fields['计划转正日期'] ?? null
            );
        }

        if (!empty($fields['岗位职级'])) {
            // trim 后精确匹配；未知值不得静默降级为 staff（防止管理/总部人员被错算为基层）
            $pt = trim((string) $fields['岗位职级']);
            $mapped = match ($pt) {
                '管理人员' => 'manager',
                '基层人员' => 'staff',
                '案场人员' => 'case',
                '总部人员' => 'hq',
                default => null,
            };
            if ($mapped !== null) {
                $systemUpdate['person_type'] = $mapped;
            } else {
                Log::warning('钉钉花名册「岗位职级」出现未知值，本次同步不更新 person_type', ['staff_id' => $dbId, 'value' => $pt]);
            }
        }

        if ($systemUpdate) {
            $currentStatus = DB::table('payroll_staff')->where('id', $dbId)->value('status');
            if ($currentStatus === '离职') {
                unset($systemUpdate['status']);
            }
            if (!empty($systemUpdate)) {
                $systemUpdate['updated_at'] = now();
                $oldStaff = DB::table('payroll_staff')->where('id', $dbId)
                    ->first(['legacy_id', 'name', 'person_type', 'project_name']);
                DB::transaction(function () use ($dbId, $systemUpdate, $oldStaff) {
                    DB::table('payroll_staff')->where('id', $dbId)->update($systemUpdate);
                    if (!$oldStaff) return;
                    $newType = $systemUpdate['person_type'] ?? $oldStaff->person_type;
                    $newProject = $systemUpdate['project_name'] ?? $oldStaff->project_name;
                    $oldKey = \App\Services\StaffCategoryMigration::keyFor($oldStaff->person_type, $oldStaff->project_name);
                    $newKey = \App\Services\StaffCategoryMigration::keyFor($newType, $newProject);
                    if ($oldKey !== $newKey) {
                        app(\App\Services\StaffCategoryMigration::class)->migrate(
                            (int) $oldStaff->legacy_id, (string) $oldStaff->name,
                            $oldStaff->person_type, $oldStaff->project_name,
                            (string) $newType, (string) $newProject,
                            // 钉钉无生效日期：全部未归档月份随分类迁移，已归档月份标记提示（不传生效日）
                            'dingtalk_sync', 'dingtalk_sync', '钉钉花名册岗位职级变更', null
                        );
                    }
                });
            }
        }

        return $skipped;
    }

    /**
     * 花名册薪资字段归一化：数字/数字字符串转 float；布尔、文字等非数值返回 null（调用方跳过并告警）。
     * 0 是有效薪资，不能因 empty/falsy 被吞掉。
     */
    private function normalizeRosterMoney($v): ?float
    {
        if (is_bool($v)) return null;
        if (is_int($v) || is_float($v)) return (float) $v;
        if (is_string($v)) {
            $s = trim($v);
            return is_numeric($s) ? (float) $s : null;
        }
        return null;
    }

    /** 钉钉原始值的可读展示（用于同步警告弹窗/日志），布尔显式转 true/false，长文本截断 */
    private function displayRosterRaw($v): string
    {
        if (is_bool($v)) return $v ? 'true' : 'false';
        if ($v === null) return 'null';
        $s = trim((string) $v);
        return mb_strlen($s) > 30 ? mb_substr($s, 0, 30) . '…' : $s;
    }

    // ─── 回调事件处理 ────────────────────────────────────────

    private function handleUserChange(array $body): void
    {
        // 官方协议 user_add_org/user_modify_org 的 UserId 为数组（单事件多人）
        $userIds = $body['UserId'] ?? $body['userid'] ?? [];
        $userIds = is_array($userIds) ? $userIds : [$userIds];
        foreach ($userIds as $userId) {
            if ((string) $userId === '') continue;
            $this->syncOneUserByCallback((string) $userId);
        }
    }

    private function syncOneUserByCallback(string $userId): void
    {
        $detail = $this->dt->getUserDetail($userId);
        if (!$detail) return;

        // P1-4: 部门树缓存 30 分钟；部门变更回调时已 forget，全量同步不走缓存
        $depts = Cache::remember('dingtalk_depts_tree', 1800, fn () => $this->dt->getAllDepartments());
        $hireDate = $this->parseHireDate($detail['hired_date'] ?? 0);
        // 通讯录 user/get 不返回「实际转正日期/员工状态」（属智能人事花名册字段），
        // 状态必须以花名册为准；两处都取不到时保留档案现值，禁止默认「试用」覆盖，
        // 否则每次改部门/手机号都会把已转正人员打回试用（2026-12-14 事故）。
        // 同时花名册的「主部门id」优先用于项目归属（多部门人员避免取错总部部门）。
        $rosterFields = [];
        try {
            $rosterFields = $this->dt->getRosterData([$userId])[$userId] ?? [];
        } catch (\Throwable $e) {
            Log::warning('钉钉回调读取花名册失败，本次保留档案原状态', ['userid' => $userId, 'err' => $e->getMessage()]);
        }
        $deptIds = $detail['dept_id_list'] ?? [];
        $ctx = $this->resolveDeptContextWithRoster((int) ($deptIds[0] ?? 0), $depts, $rosterFields);

        $existing = DB::table('payroll_staff')
            ->where('dingtalk_userid', $userId)->where('deleted', false)
            ->first(['id', 'status', 'regular_date', 'resign_date', 'hire_date', 'data']);

        // 状态一律由系统按日期派生（2026-12-14 口径），不取钉钉「员工状态」字段；
        // 花名册缺值时回退档案现值，避免字段缺失被误判成试用。
        $plannedRegular = $rosterFields['计划转正日期']
            ?? ((json_decode($existing->data ?? '{}', true) ?: [])['planned_regular_date'] ?? null);
        $hireForRegular = self::parseRosterDate($rosterFields['入职时间'] ?? null)
            ?? ($existing->hire_date ?? null);
        $actualRegular = \App\Services\StaffStatus::effectiveRegularDate(
            $rosterFields['实际转正日期'] ?? ($existing->regular_date ?? null),
            $hireForRegular,
            $plannedRegular !== null ? (string) $plannedRegular : null
        );
        $status = \App\Services\StaffStatus::derive(
            $rosterFields['离职日期'] ?? ($existing->resign_date ?? null),
            $actualRegular,
            date('Y-m-d'),
            $plannedRegular
        );
        $name = $detail['name'] ?? '';
        $title = $detail['title'] ?? '';
        $deptPath = $ctx['pathStr'];
        $now = now();

        $updateData = [
            'name' => $name, 'project_name' => $ctx['projectName'],
            'position' => $title, 'org_id' => $ctx['orgLocalId'] ?: null,
            'dept_path' => $deptPath,
            'resign_date' => null, 'is_case_field' => $ctx['isCase'],
            'updated_at' => $now,
        ];
        if ($status !== null) $updateData['status'] = $status;

        if ($existing) {
            if ($existing->status === '离职') {
                unset($updateData['status'], $updateData['resign_date']);
            }
            DB::table('payroll_staff')->where('id', $existing->id)->update($updateData);
        } else {
            $sameName = DB::table('payroll_staff')
                ->where('name', $name)->where('project_name', $ctx['projectName'])
                ->where('deleted', false)->first(['id']);

            if ($sameName) {
                $updateData['dingtalk_userid'] = $userId;
                DB::table('payroll_staff')->where('id', $sameName->id)->update($updateData);
            } else {
                $maxId = (int) DB::table('payroll_staff')->max('legacy_id');
                DB::table('payroll_staff')->insert(array_merge($updateData, [
                    'legacy_id' => $maxId + 1, 'dingtalk_userid' => $userId,
                    'status' => $status ?? '试用',
                    'fixed_monthly' => 0, 'base_salary' => 0, 'hire_date' => $hireDate,
                    'is_manager' => false,
                    'person_type' => $ctx['isCase'] ? 'case' : 'staff',
                    'deleted' => false,
                    'data' => json_encode(['phone' => $detail['mobile'] ?? ''], JSON_UNESCAPED_UNICODE),
                    'created_at' => $now,
                ]));
            }
        }

        $this->log("回调更新人员: {$name}", ['userid' => $userId]);
    }

    private function handleUserLeave(array $body): void
    {
        // 官方协议 user_leave_org 的 UserId 为数组
        $userIds = $body['UserId'] ?? $body['userid'] ?? [];
        $userIds = is_array($userIds) ? $userIds : [$userIds];
        foreach ($userIds as $userId) {
            if ((string) $userId === '') continue;
            $this->markUserLeft((string) $userId);
        }
    }

    private function markUserLeft(string $userId): void
    {
        $existing = DB::table('payroll_staff')
            ->where('dingtalk_userid', $userId)
            ->where('deleted', false)
            ->first(['id', 'name', 'resign_date']);

        if ($existing) {
            $leaveDate = null;
            try {
                // 优先取钉钉真实最后工作日；查不到再回退当天，已有离职日期不覆盖
                $records = (array) $this->dt->getLeaveRecords(now()->subDays(360)->format('Y-m-d\TH:i:s\Z'));
                $leaveDate = $records[$userId]['leave_time'] ?? null;
                if (!$leaveDate) {
                    $infos = (array) $this->dt->getDismissedUserInfos([$userId]);
                    $leaveDate = $infos[$userId]['last_work_date'] ?? null;
                }
            } catch (\Throwable $e) {
                Log::warning('回调离职日期查询失败，回退为当天', ['userid' => $userId, 'err' => $e->getMessage()]);
            }
            $upd = ['status' => '离职', 'updated_at' => now()];
            if (empty($existing->resign_date)) {
                $upd['resign_date'] = $leaveDate ?: date('Y-m-d');
            }
            DB::table('payroll_staff')->where('id', $existing->id)->update($upd);
            $this->log("回调人员离职: {$existing->name}", ['userid' => $userId, 'resign_date' => $upd['resign_date'] ?? $existing->resign_date]);
        }
    }

    private function handleDeptChange(array $body): void
    {
        $this->log('部门变更事件，将在下次全量同步时更新', ['event' => $body['EventType'] ?? '']);
    }

    // ─── 日志 ────────────────────────────────────────────────

    private function log(string $message, array $data = []): void
    {
        Log::info("钉钉同步: {$message}", $data);
    }
}
