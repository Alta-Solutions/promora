<?php

use App\Models\Database;
use App\Services\BigCommerceAPI;
use App\Services\PriceOwnershipService;
use App\Services\PromotionService;
use PHPUnit\Framework\TestCase;

class PriceOwnershipLegacyRecoveryTest extends TestCase {
    public function testExpiredLegacyOwnerRecoversFromMatchingArchiveAndPriorPrice(): void {
        $db = new LegacyPriceRecoveryFakeDb(484, 12723, 88124, '2026-12-01 00:02:11',
            '8.5000', '6.8000', '8.5000', false);
        $service = new PriceOwnershipService($db, new LegacyPriceRecoveryFakeApi(12723, '8.5000', '6.8000'), '2xoeaz93e6');

        $result = $service->prepare($db->item(), true);

        $this->assertSame('write', $result['action']);
        $this->assertNull($result['target']);
        $this->assertSame(1, $db->owner['prior_price_known']);
        $this->assertSame('6.8000', $db->owner['promo_price']);
        $this->assertSame('resolved', $db->conflict['decision']);
        $priorLookup = array_values(array_filter($db->reads, static fn(array $read): bool =>
            str_contains($read['sql'], 'FROM product_price_history')))[0];
        $this->assertStringContainsString('currency=?', $priorLookup['sql']);
        $this->assertStringNotContainsString('SELECT currency FROM bigcommerce_stores', $priorLookup['sql']);
        $this->assertSame(['2xoeaz93e6', 12723, null, 'EUR', '2026-12-01 00:02:11'], $priorLookup['params']);
    }

    public function testActiveLegacyOwnerCanApplyCorrectedDiscountAfterRecovery(): void {
        $db = new LegacyPriceRecoveryFakeDb(280, 12508, 82599, '2026-09-01 07:43:03',
            '24.2100', '12.1100', '24.2100', true);
        $service = new PriceOwnershipService($db, new LegacyPriceRecoveryFakeApi(12508, '24.2100', '12.1100'), '2xoeaz93e6');
        $item = $db->item();
        $item['promo_price'] = '9.9900';

        $result = $service->prepare($item, false);

        $this->assertSame('write', $result['action']);
        $this->assertSame('9.9900', $result['target']);
        $this->assertSame('12.1100', $db->owner['promo_price']);
        $this->assertSame('resolved', $db->conflict['decision']);
    }

    public function testDifferentPriorPriceKeepsLegacyConflictOpen(): void {
        $db = new LegacyPriceRecoveryFakeDb(484, 12723, 88124, '2026-12-01 00:02:11',
            '8.5000', '6.8000', '7.0000', false);
        $service = new PriceOwnershipService($db, new LegacyPriceRecoveryFakeApi(12723, '8.5000', '6.8000'), '2xoeaz93e6');

        $result = $service->prepare($db->item(), true);

        $this->assertSame('conflict', $result['action']);
        $this->assertSame(0, $db->owner['prior_price_known']);
        $this->assertSame('open', $db->conflict['decision']);
    }

    public function testChangedRemoteSalePriceCannotUseArchivedSnapshot(): void {
        $db = new LegacyPriceRecoveryFakeDb(484, 12723, 88124, '2026-12-01 00:02:11',
            '8.5000', '6.8000', '8.5000', false);
        $service = new PriceOwnershipService($db, new LegacyPriceRecoveryFakeApi(12723, '8.5000', '7.0000'), '2xoeaz93e6');

        $result = $service->prepare($db->item(), true);

        $this->assertSame('conflict', $result['action']);
        $this->assertSame(0, $db->owner['prior_price_known']);
    }

    public function testUnresolvedLegacyConflictMakesCleanupOutcomePartial(): void {
        $db = new LegacyPriceRecoveryFakeDb(484, 12723, 88124, '2026-12-01 00:02:11',
            '8.5000', '6.8000', '7.0000', false);
        $ownership = new PriceOwnershipService($db, new LegacyPriceRecoveryFakeApi(12723, '8.5000', '6.8000'), '2xoeaz93e6');
        $service = (new ReflectionClass(PromotionService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($service, 'ownership'))->setValue($service, $ownership);
        $method = new ReflectionMethod($service, 'restoreLockedItems');

        $result = $method->invoke($service, [$db->item()], 'promotion_cleanup');

        $this->assertSame(0, $result['processed']);
        $this->assertSame(1, $result['errors']);
    }

    public function testUnresolvedLegacyConflictIsNotReportedAsRuleSkip(): void {
        $db = new LegacyPriceRecoveryFakeDb(280, 12508, 82599, '2026-09-01 07:43:03',
            '24.2100', '12.1100', '20.0000', true);
        $ownership = new PriceOwnershipService($db, new LegacyPriceRecoveryFakeApi(12508, '24.2100', '12.1100'), '2xoeaz93e6');
        $service = (new ReflectionClass(PromotionService::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($service, 'ownership'))->setValue($service, $ownership);
        $method = new ReflectionMethod($service, 'applyLockedCandidates');
        $item = $db->item();
        $item['product_name'] = 'Archived product';
        $item['original_price'] = '24.2100';
        $item['promo_price'] = '9.9900';

        $result = $method->invoke($service, [$item], []);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(1, $result['errors']);
        $this->assertSame(0, $result['skipped']);
    }

    public function testNewPromotionCannotWritePriceWithoutOwnershipSnapshot(): void {
        $service = (new ReflectionClass(PromotionService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($service, 'applyLockedCandidates');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('complete ownership snapshot');
        $method->invoke($service, [[
            'promotion_id' => 500, 'product_id' => 12723,
            'original_price' => '8.5000', 'promo_price' => '6.8000',
        ]], []);
    }
}

class LegacyPriceRecoveryFakeDb extends Database {
    public array $owner;
    public array $conflict;
    public array $reads = [];

    public function __construct(
        private int $promotionId,
        private int $productId,
        int $ownerId,
        private string $appliedAt,
        private string $originalPrice,
        private string $promoPrice,
        private string $priorPrice,
        private bool $active
    ) {
        $this->owner = [
            'id' => $ownerId, 'promotion_id' => $promotionId, 'product_id' => $productId,
            'variant_id' => null, 'first_applied_at' => $appliedAt,
            'original_price' => null, 'promo_price' => null,
            'previous_sale_price' => null, 'prior_price_known' => 0,
        ];
        $this->conflict = ['decision' => 'open', 'expected_price' => null, 'observed_price' => $promoPrice];
    }

    public function item(): array { return $this->owner; }

    public function fetchOne($sql, $params = []) {
        $this->reads[] = ['sql' => $sql, 'params' => $params];
        if (str_contains($sql, 'FROM promotions')) {
            return ['created_at' => '2026-11-27 14:25:22', 'active_now' => (int)$this->active];
        }
        if (str_contains($sql, 'FROM price_conflicts')) return $this->conflict;
        if (str_contains($sql, 'FROM bigcommerce_stores')) return ['currency' => 'EUR'];
        if (str_contains($sql, 'FROM product_price_history')) return ['price' => $this->priorPrice];
        return false;
    }

    public function fetchAll($sql, $params = []) {
        if (str_contains($sql, 'FROM promotion_products')) return [$this->owner];
        if (str_contains($sql, 'FROM promotion_product_history')) {
            return [[
                'original_price' => $this->originalPrice,
                'promo_price' => $this->promoPrice,
                'applied_at' => $this->appliedAt,
            ]];
        }
        throw new RuntimeException('Unexpected database read');
    }

    public function transaction(callable $work) { return $work(); }

    public function query($sql, $params = []) {
        if (str_contains($sql, 'UPDATE promotion_products SET original_price')) {
            $this->owner['original_price'] = $params[0];
            $this->owner['promo_price'] = $params[1];
            $this->owner['prior_price_known'] = 1;
        } elseif (str_contains($sql, 'UPDATE price_conflicts SET decision')) {
            $this->conflict['decision'] = 'resolved';
        }
        return new class {
            public function rowCount(): int { return 1; }
        };
    }
}

class LegacyPriceRecoveryFakeApi extends BigCommerceAPI {
    public function __construct(private int $productId, private string $regular, private string $sale) {}

    public function call($method, $endpoint, $data = null) {
        if ($method !== 'GET') throw new RuntimeException('Unexpected BC write');
        return ['body' => ['data' => [
            'id' => $this->productId, 'price' => $this->regular, 'sale_price' => $this->sale,
        ]]];
    }
}
