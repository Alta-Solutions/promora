<?php
namespace App\Support;

final class StorePriceTarget {
    public const VARIANTS = 'variants';
    public const PARENT = 'parent';

    public static function normalize($value): string {
        return $value === self::PARENT ? self::PARENT : self::VARIANTS;
    }

    public static function load($db, string $storeHash): string {
        try {
            $row = $db->fetchOne('SELECT settings FROM bigcommerce_stores WHERE store_hash = ?', [$storeHash]);
        } catch (\PDOException $e) {
            if (!str_contains($e->getMessage(), 'no such table')) throw $e;
            return self::VARIANTS;
        }
        $settings = json_decode((string)($row['settings'] ?? '{}'), true);
        return self::normalize(is_array($settings) ? ($settings['promotion_price_target'] ?? null) : null);
    }
}
