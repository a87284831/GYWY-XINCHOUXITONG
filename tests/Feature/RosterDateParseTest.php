<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DingtalkCallbackController;
use Tests\TestCase;

/**
 * 钉钉花名册「调薪生效日期」字段解析（2026-12-14 新增）。
 * 解析失败必须返回 null，由调用方回退「同步当月 1 号」，不得写坏生效日。
 */
class RosterDateParseTest extends TestCase
{
    public function test_parse_common_formats(): void
    {
        $this->assertSame('2026-12-01', DingtalkCallbackController::parseRosterDate('2026-12-01'));
        $this->assertSame('2026-12-01', DingtalkCallbackController::parseRosterDate('2026/12/1'));
        $this->assertSame('2026-12-01', DingtalkCallbackController::parseRosterDate('2026年12月1日'));
        $this->assertSame('2026-12-01', DingtalkCallbackController::parseRosterDate('20261201'));
        $this->assertSame('2026-12-01', DingtalkCallbackController::parseRosterDate('2026-12-01 00:00:00'));
    }

    public function test_parse_timestamp_uses_shanghai_timezone(): void
    {
        // 1701360000000 ms = 2023-11-30 16:00 UTC = 2023-12-01 00:00 Asia/Shanghai
        $this->assertSame('2023-12-01', DingtalkCallbackController::parseRosterDate(1701360000000));
        // 秒级时间戳同样支持
        $this->assertSame('2023-12-01', DingtalkCallbackController::parseRosterDate(1701360000));
    }

    public function test_invalid_values_return_null(): void
    {
        $this->assertNull(DingtalkCallbackController::parseRosterDate(null));
        $this->assertNull(DingtalkCallbackController::parseRosterDate(''));
        $this->assertNull(DingtalkCallbackController::parseRosterDate('abc'));
        $this->assertNull(DingtalkCallbackController::parseRosterDate('2026-02-31'));
        $this->assertNull(DingtalkCallbackController::parseRosterDate(0));
    }

    public function test_resign_date_timestamp_not_shifted_to_previous_day(): void
    {
        // 1701360000000 ms = 2023-11-30 16:00 UTC = 2023-12-01 00:00 Asia/Shanghai
        // 旧写法 new DateTime('@ts', tz) 会得到 2023-11-30（早一天），此用例锁死回归
        $this->assertSame('2023-12-01', DingtalkCallbackController::toShanghaiDate('1701360000000'));
        $this->assertSame('2023-12-01', DingtalkCallbackController::toShanghaiDate('1701360000'));
        $this->assertSame('2026-12-01', DingtalkCallbackController::toShanghaiDate('2026-12-01'));
        $this->assertSame('2026-12-01', DingtalkCallbackController::toShanghaiDate('2026-12-01T00:00:00+08:00'));
        $this->assertNull(DingtalkCallbackController::toShanghaiDate(''));
    }

    public function test_invalid_date_throws_so_sync_reports_error(): void
    {
        // 非法离职日期保持抛异常，由同步层计入 roster_field_errors（不静默吞掉）
        $this->expectException(\Exception::class);
        DingtalkCallbackController::toShanghaiDate('not-a-date');
    }
}
