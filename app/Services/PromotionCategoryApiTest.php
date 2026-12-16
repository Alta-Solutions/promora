<?php
namespace App\Services;

use PHPUnit\Framework\TestCase;

final class PromotionCategoryApiTest extends TestCase {
    public function testCategoryPagesAndExactAssignmentEndpoints(): void {
        $api = new class extends BigCommerceAPI {
            public array $calls = [];
            public function __construct() {}
            protected function request($method, $endpoint, $data = null) {
                $this->calls[] = [$method, $endpoint, $data];
                if (str_contains($endpoint, 'trees/categories?limit=250&page=1')) {
                    return ['body' => ['data' => [['category_id' => 1, 'name' => 'Root', 'parent_id' => 0]],
                        'meta' => ['pagination' => ['total_pages' => 2]]]];
                }
                if (str_contains($endpoint, 'trees/categories?limit=250&page=2')) {
                    return ['body' => ['data' => [['category_id' => 2, 'name' => 'Child', 'parent_id' => 1]],
                        'meta' => ['pagination' => ['total_pages' => 2]]]];
                }
                if (str_contains($endpoint, 'trees/categories?category_id:in=2')) {
                    return ['body' => ['data' => [['category_id' => 2]]]];
                }
                if (str_contains($endpoint, 'category-assignments?product_id:in=81&limit=250&page=1')) {
                    return ['body' => ['data' => [['product_id' => 81, 'category_id' => 7]],
                        'meta' => ['pagination' => ['total_pages' => 2]]]];
                }
                if (str_contains($endpoint, 'category-assignments?product_id:in=81&limit=250&page=2')) {
                    return ['body' => ['data' => [['product_id' => 81, 'category_id' => 55]],
                        'meta' => ['pagination' => ['total_pages' => 2]]]];
                }
                if ($method === 'GET') return ['body' => ['data' => []]];
                return ['status' => 204, 'body' => []];
            }
        };
        self::assertSame([1, 2], array_column($api->getPromotionCategories(), 'category_id'));
        self::assertSame(['category_id' => 2], $api->getPromotionCategory(2));
        self::assertFalse($api->hasProductCategoryAssignment(81, 55));
        self::assertSame([7, 55], $api->getProductCategoryIds(81));
        $api->addProductCategoryAssignment(81, 55);
        $api->removeProductCategoryAssignment(81, 55);
        self::assertSame(['PUT', 'catalog/products/category-assignments',
            [['product_id' => 81, 'category_id' => 55]]], $api->calls[6]);
        self::assertSame(['DELETE', 'catalog/products/category-assignments?product_id:in=81&category_id:in=55', null],
            $api->calls[7]);
    }
}
