<?php

namespace App\Services;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PromotionFiltersTest extends TestCase {
    public function testSkuFamilyEntriesPreserveExactValuesAndRejectMalformedObjects(): void {
        $filters = PromotionFilters::from([
            'include_groups' => [['operator' => 'all', 'rules' => [[
                'type' => 'sku:in', 'value' => [
                    '001', '0', '001', ['sku' => ' PARENT ', 'include_variants' => true],
                    ['sku' => 'PARENT', 'include_variants' => true], 'UNKNOWN',
                ],
            ]]]],
        ]);
        self::assertSame(['001', '0', ['sku' => 'PARENT', 'include_variants' => true], 'UNKNOWN'],
            $filters->groups()[0]['rules'][0]['value']);
        self::assertTrue($filters->hasSkuFamilies());
        self::assertSame($filters->fingerprint(), PromotionFilters::from(json_encode($filters->forStorage()))->fingerprint());
        self::assertNotSame($filters->fingerprint(), PromotionFilters::from([
            'include_groups' => [['operator' => 'all', 'rules' => [[
                'type' => 'sku:in', 'value' => ['001', '0', 'PARENT', 'UNKNOWN'],
            ]]]],
        ])->fingerprint());
        foreach ([
            ['sku' => 'X'], ['sku' => '', 'include_variants' => true],
            ['sku' => 'X', 'include_variants' => false],
            ['sku' => 'X', 'include_variants' => true, 'extra' => 1],
        ] as $invalid) {
            try {
                PromotionFilters::from(['include_groups' => [['operator' => 'all', 'rules' => [[
                    'type' => 'sku:in', 'value' => [$invalid],
                ]]]]]);
                self::fail('Malformed family SKU was accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
    public function testLegacyFiltersHaveTheSameFingerprintAsTheirGroupedConversion(): void {
        $legacy = PromotionFilters::from('{"sku:in":"B,A","categories:in":[408,"409"],"is_visible":true,"exclude":{"brand_id":"2,3"}}');
        $grouped = PromotionFilters::from([
            'include_groups' => [[
                'operator' => 'all',
                'rules' => [
                    ['type' => 'is_visible', 'value' => true],
                    ['type' => 'categories:in', 'value' => [409, 408]],
                    ['type' => 'sku:in', 'value' => ['A', 'B']],
                ],
            ]],
            'exclude' => ['brand_id' => [3, 2]],
        ]);

        self::assertSame($legacy->fingerprint(), $grouped->fingerprint());
        self::assertSame([], PromotionFilters::from(['sku:in' => '', 'is_visible' => false])->groups());
        self::assertNotSame($legacy->fingerprint(), PromotionFilters::from(['categories:in' => [408]])->fingerprint());
    }

    public function testEmptyGroupsAndRulesArePrunedButFalseAndZeroRemainEffective(): void {
        $filters = PromotionFilters::from([
            'include_groups' => [
                ['operator' => 'any', 'rules' => []],
                ['operator' => 'all', 'rules' => [
                    ['type' => 'sku:in', 'value' => [' ', '']],
                    ['type' => 'categories:in', 'value' => []],
                ]],
                ['operator' => 'all', 'rules' => [
                    ['type' => 'is_visible', 'value' => false],
                    ['type' => 'sku:in', 'value' => ['0', '01', '1']],
                    ['type' => 'inventory_level:min', 'value' => '0'],
                ]],
            ],
            'exclude' => ['is_featured' => false, 'brand_id' => []],
            '_block_below_cost_price' => true,
            '_manual_unblocked_items' => ['v_123', 'v_123'],
        ])->forStorage();

        self::assertSame([
            'include_groups' => [['operator' => 'all', 'rules' => [
                ['type' => 'is_visible', 'value' => false],
                ['type' => 'sku:in', 'value' => ['0', '01', '1']],
                ['type' => 'inventory_level:min', 'value' => 0.0],
            ]]],
            'exclude' => ['is_featured' => false],
            '_block_below_cost_price' => true,
            '_manual_unblocked_items' => ['v_123'],
        ], $filters);
    }

    public function testRejectsMalformedAndUnsupportedRuleDefinitions(): void {
        foreach ([
            '{invalid',
            '{"include_groups":{}}',
            '{"include_groups":null}',
            '{"include_groups":[{"operator":"xor","rules":[]}]}',
            '{"include_groups":[{"operator":"all","rules":[{"type":"inventory_level:min"}]}]}',
            '{"include_groups":[{"operator":"all","rules":[{"type":"price:min","value":{}}]}]}',
            '{"include_groups":[{"operator":"any","rules":[{"type":"missing","value":null}]}]}',
            '{"include_groups":[{"operator":"all","rules":[{"type":"sku:in","value":[["ABC"]]}]}]}',
            '{"include_groups":[],"exclude":{"unknown":"ABC"}}',
            '{"include_groups":[],"sku":"ABC"}',
            '{"include_groups":[],"_manual_unblocked_items":[{"id":"v_123"}]}',
            '{"old_unknown_filter":"ABC"}',
        ] as $json) {
            try {
                PromotionFilters::from($json);
                self::fail('Unexpectedly accepted ' . $json);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testArchiveShowsOperatorsAndPreservesRepeatedTypes(): void {
        $archive = (new ReflectionClass(PromotionArchiveService::class))->newInstanceWithoutConstructor();
        $filters = [
            'include_groups' => [
                ['operator' => 'any', 'rules' => [
                    ['type' => 'categories:in', 'value' => [408]],
                    ['type' => 'categories:in', 'value' => [409]],
                ]],
                ['operator' => 'all', 'rules' => [
                    ['type' => 'is_visible', 'value' => true],
                    ['type' => 'brand_id', 'value' => [55]],
                ]],
            ],
            'exclude' => ['sku:in' => ['SKIP']],
        ];
        self::assertSame(
            '(Categories: Tools OR Categories: Parts) AND (Visible: yes AND Brands: Sample); Exclude SKUs: SKIP',
            $archive->buildFiltersText($filters, [
                'categories:in' => ['408' => 'Tools', '409' => 'Parts'],
                'brand_id' => ['55' => 'Sample'],
            ])
        );
        self::assertSame('(SKUs: PARENT (including variants), CHILD)', $archive->buildFiltersText([
            'include_groups' => [['operator' => 'all', 'rules' => [[
                'type' => 'sku:in', 'value' => [['sku' => 'PARENT', 'include_variants' => true], 'CHILD'],
            ]]]],
        ]));
    }
}
