<?php

use App\Controllers\SettingsController;
use App\Models\Database;
use PHPUnit\Framework\TestCase;

final class SettingsControllerPriceTargetTest extends TestCase {
    public function testActivePromotionTakesPriorityOverOtherBlockers(): void {
        $blocker = $this->findBlocker([
            'promotions' => ['id' => 7],
            'promotion_products' => ['id' => 41, 'promotion_id' => 9],
        ]);

        self::assertSame('price_target_active_promotion', $blocker['key']);
        self::assertSame(['id' => 7], $blocker['params']);
    }

    public function testExpiredPromotionOwnershipExplainsTheBlock(): void {
        $blocker = $this->findBlocker([
            'promotion_products' => ['id' => 41, 'promotion_id' => 9],
        ]);

        self::assertSame('price_target_ownership', $blocker['key']);
        self::assertSame(['id' => 41, 'promotion_id' => 9], $blocker['params']);
    }

    public function testOpenJobExplainsTheBlockWhenNoPromotionOwnsPrices(): void {
        $blocker = $this->findBlocker([
            'sync_jobs' => ['id' => 52, 'job_type' => 'omnibus_sync', 'status' => 'pending'],
        ]);

        self::assertSame('price_target_job', $blocker['key']);
        self::assertSame(['id' => 52, 'type' => 'omnibus_sync', 'status' => 'pending'], $blocker['params']);
    }

    public function testChangeCanProceedWhenNoBlockerExists(): void {
        self::assertNull($this->findBlocker([]));
    }

    private function findBlocker(array $rows): ?array {
        $db = $this->createMock(Database::class);
        $db->method('fetchOne')->willReturnCallback(function (string $sql, array $params) use ($rows) {
            self::assertSame(['test-store'], $params);
            foreach (['promotions', 'promotion_products', 'sync_jobs'] as $table) {
                if (str_contains($sql, 'FROM ' . $table)) {
                    return $rows[$table] ?? false;
                }
            }
            self::fail('Unexpected query: ' . $sql);
        });

        $controller = new SettingsController();
        $method = new ReflectionMethod($controller, 'findPriceTargetBlocker');
        return $method->invoke($controller, $db, 'test-store');
    }
}
