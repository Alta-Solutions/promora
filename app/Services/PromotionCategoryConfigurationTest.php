<?php
namespace App\Services;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class PromotionCategoryConfigurationTest extends TestCase {
    private function validator(): array {
        $service = (new ReflectionClass(PromotionService::class))->newInstanceWithoutConstructor();
        $api = new class extends BigCommerceAPI {
            public function __construct() {}
            public function getPromotionCategory(int $categoryId): ?array {
                return $categoryId === 55 ? ['id' => 55, 'name' => 'Sale'] : null;
            }
        };
        (new ReflectionProperty(PromotionService::class, 'api'))->setValue($service, $api);
        return [$service, new ReflectionMethod(PromotionService::class, 'validateCategoryConfiguration')];
    }

    public function testDisabledSettingClearsStaleCategory(): void {
        [$service, $method] = $this->validator();
        $data = ['category_assignment_enabled' => 0, 'promotion_category_id' => 55];
        $method->invokeArgs($service, [&$data]);
        self::assertSame(0, $data['category_assignment_enabled']);
        self::assertNull($data['promotion_category_id']);
    }

    public function testEnabledSettingRequiresExistingCategory(): void {
        [$service, $method] = $this->validator();
        $data = ['category_assignment_enabled' => 1, 'promotion_category_id' => '55', 'filters' => []];
        $method->invokeArgs($service, [&$data]);
        self::assertSame(55, $data['promotion_category_id']);
        $data['promotion_category_id'] = '999';
        $this->expectException(\InvalidArgumentException::class);
        $method->invokeArgs($service, [&$data]);
    }

    public function testTargetCategoryCannotBeItsOwnFilter(): void {
        [$service, $method] = $this->validator();
        $data = ['category_assignment_enabled' => 1, 'promotion_category_id' => '55',
            'filters' => ['exclude' => ['categories:in' => [55]]]];
        $this->expectException(\InvalidArgumentException::class);
        $method->invokeArgs($service, [&$data]);
    }
}
