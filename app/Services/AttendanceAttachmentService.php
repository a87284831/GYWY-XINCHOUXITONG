<?php

namespace App\Services;

/**
 * 考勤证明附件（按项目 + 月份统一图片包）：私有存储 + 缩略图，供在线预览与工资表导出嵌入。
 */
class AttendanceAttachmentService
{
    public const TABLE = 'payroll_attendance_attachments';
    public const MAX_PER_MONTH = 50;
    public const MAX_FILE_SIZE = 10 * 1024 * 1024;

    public static function baseDir(): string
    {
        return storage_path('app/private/attendance_attachments');
    }

    public static function dir(string $project, string $ym): string
    {
        return self::baseDir() . '/' . md5($project . '|' . $ym);
    }

    /** 附件原始文件路径（thumb=true 优先返回缩略图，缩略图不存在时回退原图） */
    public static function filePath(object $row, bool $thumb = false): ?string
    {
        $dir = self::dir((string) $row->project_name, (string) $row->year_month);
        $name = $thumb && !empty($row->thumb_name) ? (string) $row->thumb_name : (string) $row->file_name;
        if ($name === '') return null;
        $path = $dir . '/' . $name;
        if (is_file($path)) return $path;
        if ($thumb && !empty($row->file_name)) {
            $fallback = $dir . '/' . (string) $row->file_name;
            if (is_file($fallback)) return $fallback;
        }
        return null;
    }

    /** 生成缩略图（JPG，最长边不超过 $maxSide，白底，按 EXIF 方向校正） */
    public static function makeThumb(string $src, string $dst, int $maxSide = 640): bool
    {
        if (!function_exists('imagecreatefromstring')) return false;
        $raw = @file_get_contents($src);
        if ($raw === false) return false;
        $img = @imagecreatefromstring($raw);
        if (!$img) return false;

        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($src);
            $ori = (int) ($exif['Orientation'] ?? 1);
            if ($ori === 3) $img = imagerotate($img, 180, 0);
            elseif ($ori === 6) $img = imagerotate($img, -90, 0);
            elseif ($ori === 8) $img = imagerotate($img, 90, 0);
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($img);
            return false;
        }
        $scale = min(1.0, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dstImg = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($dstImg, 255, 255, 255);
        imagefill($dstImg, 0, 0, $white);
        imagecopyresampled($dstImg, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $ok = imagejpeg($dstImg, $dst, 82);
        imagedestroy($dstImg);
        imagedestroy($img);
        return (bool) $ok;
    }
}
