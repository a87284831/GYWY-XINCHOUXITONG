<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class AuthSecurityTest extends TestCase
{
    // 旧无盐 SHA-256 口令兼容已随上线前终检移除（生产旧哈希账号为 0），相关算法用例同步删除。
    // 以下用例仍有效：hash_equals 防时序比较继续用于工资条证件尾号校验。

    public function test_hash_equals_is_timing_safe(): void
    {
        $expected = 'abc123def456';
        $this->assertTrue(hash_equals($expected, $expected));
        $this->assertFalse(hash_equals($expected, 'abc123def457'));
        $this->assertFalse(hash_equals($expected, 'short'));
    }

    public function test_id_card_last6_comparison(): void
    {
        $fullCard = '110101199001011234';
        $last6 = strtoupper(substr($fullCard, -6));
        $this->assertEquals('011234', $last6);

        $this->assertTrue(hash_equals('011234', $last6));
        $this->assertFalse(hash_equals('011235', $last6));
    }
}
