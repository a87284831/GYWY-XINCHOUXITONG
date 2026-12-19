<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * op_logs 操作日志表：生产/新机由早期采购库合并时已存在，这里仅保证全新环境与测试库有该表。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('op_logs')) {
            return;
        }
        Schema::create('op_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->nullable();
            $table->string('username', 50)->default('');
            $table->string('role', 20)->default('');
            $table->string('action', 50)->index();
            $table->string('detail', 500)->default('');
            $table->dateTime('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        // 生产已有历史日志，禁止回滚删表
    }
};
