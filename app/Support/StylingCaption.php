<?php

namespace App\Support;

/**
 * Khối "Cách phối" trong caption bài "1 đôi – nhiều cách phối" (người dùng chốt 2026-12-11: kênh hướng dẫn phối đồ theo
 * từng đôi, caption liệt kê cách phối từng ảnh). Mỗi dòng: nhãn ảnh + tên outfit OOTD worker phối đồ đã vẽ, BỎ phần giày
 * của outfit gốc (Flow đã vẽ đúng đôi của shop thay vào).
 *
 *   Cách phối:
 *   01 Tiểu thư: Set tweed hồng + chân váy tweed mini
 *   02 Sang chảnh: Đầm corset satin trắng + tay ren rời
 *
 * Chèn vào chỗ {CACH_PHOI} trong nội dung; không có thì thay khối cũ (làm lại bài); chưa có thì chèn TRƯỚC đoạn cuối
 * (đoạn cuối thường là câu kêu gọi comment), nội dung 1 đoạn thì thêm vào cuối.
 */
class StylingCaption
{
    public const PLACEHOLDER = '{CACH_PHOI}';

    public const HEADER = 'Cách phối:';

    /** Phần tên outfit nói về giày (ngăn bởi "+", ",") -> bỏ. */
    private const SHOE_WORDS = '/\b(giày|giay|sneaker|boot|bốt|bot|sandal|sandals|dép|dep|cao gót|guốc|loafer|mule|slingback|búp bê|mary ?jane|crocs|clog|sục|tabi|kitten heel|heels?)\b/iu';

    /** Nhãn tự có thứ tự (Mùng 1, Thứ 2, Ngày 3, có chữ số) -> không thêm số. */
    private const ORDINAL = '/^\s*(mùng|thứ|ngày|chủ nhật|cn\b|tuần)|\d/iu';

    /**
     * @param  array<int, array{label: ?string, title: ?string}>  $looks  theo thứ tự ảnh
     */
    public static function block(array $looks): ?string
    {
        $lines = [];
        foreach (array_values($looks) as $k => $look) {
            $title = self::withoutShoes((string) ($look['title'] ?? ''));
            $label = trim((string) ($look['label'] ?? ''));
            if ($title === '') {
                continue;
            }
            $prefix = $label === '' ? sprintf('%02d', $k + 1)
                : (preg_match(self::ORDINAL, $label) ? str_replace(':', ' -', $label) : sprintf('%02d %s', $k + 1, $label));
            $lines[] = $prefix.': '.$title;
        }

        return $lines ? self::HEADER."\n".implode("\n", $lines) : null;
    }

    public static function withoutShoes(string $title): string
    {
        $parts = preg_split('/\s*[+,]\s*/u', trim($title)) ?: [];
        $kept = array_values(array_filter($parts, fn ($p) => $p !== '' && ! preg_match(self::SHOE_WORDS, $p)));

        return implode(' + ', $kept);
    }

    public static function apply(string $content, ?string $block): string
    {
        $content = trim($content);
        if (str_contains($content, self::PLACEHOLDER)) {
            return trim(preg_replace('/\n{3,}/', "\n\n", str_replace(self::PLACEHOLDER, (string) $block, $content)));
        }
        if ($block === null) {
            return $content;
        }
        $paragraphs = preg_split('/\n\s*\n/u', $content) ?: [];
        $paragraphs = array_values(array_filter($paragraphs, fn ($p) => ! str_starts_with(trim($p), self::HEADER) && trim($p) !== ''));
        if (count($paragraphs) <= 1) {
            $paragraphs[] = $block;
        } else {
            array_splice($paragraphs, count($paragraphs) - 1, 0, [$block]);
        }

        return implode("\n\n", $paragraphs);
    }
}
