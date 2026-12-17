<?php

use Illuminate\Support\Facades\Route;

// 旧 v3 单页系统已下线：根路径一律进新 SPA（/app/）
Route::get('/', function () {
    return redirect('/app/');
});

Route::get('/index.html', function () {
    return redirect('/app/');
});

// 工资条自助查询页（员工免登录入口，新 SPA 设置页直接引用此 URL）
Route::get('/payslip.html', function () {
    return response()->file(public_path('payslip.html'));
});

// 业主扫码开票 H5（免登录，项目入口 token 由 ?p= 传入）
Route::get('/invoice.html', function () {
    return response()->file(public_path('invoice.html'));
});

// 停车场登记 H5（免登录，门入口 token 由 ?p= 传入）
Route::get('/parking.html', function () {
    return response()->file(public_path('parking.html'));
});

// SPA fallback：前端 router 为 history 模式（base=/app/），深链/刷新时把 /app/{any} 交回 index.html
// 静态文件（/app/assets/*、/app/index.html）由 PHP 内置服务器优先直返，不会进入此路由
// 注意：HTML 必须显式 no-cache/no-store，否则浏览器会按 Last-Modified 启发式缓存旧 index.html，
// 导致前端发布后仍加载旧 hash 的 JS/CSS（旧资源为 immutable 缓存，不会自动更新）。
Route::get('/app/{any}', function () {
    $path = public_path('app/index.html');
    if (!is_file($path)) {
        abort(404);
    }
    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
})->where('any', '.*');
