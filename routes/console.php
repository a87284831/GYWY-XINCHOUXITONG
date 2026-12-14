<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 钉钉全量同步：每日凌晨 2:13 执行（错开整点防钉钉 QPS 限流），保证花名册字段修改在 24 小时内同步到本地
// 依赖服务器 cron: * * * * * cd /path-to-laravel-app && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('dingtalk:sync')->dailyAt('02:13')->withoutOverlapping()->onOneServer();

// 维保预警扫描：每日 8:30（合同分级到期/无到期日、设备年检、签约方资质 → 站内消息，带防重）
Schedule::command('maintenance:scan-alerts')->dailyAt('08:30')->withoutOverlapping()->onOneServer();

// 开票邮件交付重试：每分钟扫描 next_delivery_at（1/5/15 分钟，最多 3 次）
Schedule::command('invoice:retry-deliveries')->everyMinute()->withoutOverlapping()->onOneServer();
