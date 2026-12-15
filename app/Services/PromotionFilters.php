<?php

namespace App\Services;

use InvalidArgumentException;
use JsonException;
use stdClass;

final class PromotionFilters {
    public const BLOCK_BELOW_COST = '_block_below_cost_price';
    public const MANUAL_UNBLOCK = '_manual_unblocked_items';

    private array $data;

    private function __construct(array $data) {
        $this->data = $data;
    }

    public static function from($filters): self {
        if ($filters instanceof self) {
            return $filters;
        }

        if (is_string($filters)) {
            try {
                $filters = json_decode($filters, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new InvalidArgumentException('Invalid promotion filter JSON.', 0, $e);
            }
        }

        $jsonObject = $filters instanceof stdClass;
        $filters = self::readMap($filters, 'Promotion filters');
        $grouped = array_key_exists('include_groups', $filters);
        $data = ['include_groups' => []];
        $legacyRules = [];

        foreach ($filters as $type => $value) {
            switch ($type) {
                case 'include_groups':
                    $data[$type] = self::readGroups($value);
                    break;
                case 'exclude':
                    if ($grouped && $jsonObject && !($value instanceof stdClass)) {
                        throw new InvalidArgumentException('Promotion filter exclusions must be an object.');
                    }
                    foreach (self::readMap($value, 'Promotion filter exclusions') as $excludeType => $excludeValue) {
                        $rule = self::readRule($excludeType, $excludeValue, !$grouped);
                        if ($rule !== null) {
                            $data['exclude'][$rule['type']] = $rule['value'];
                        }
                    }
                    break;
                case self::BLOCK_BELOW_COST:
                    if ($grouped && !is_bool($value)) {
                        throw new InvalidArgumentException('The promotion cost price control must be a boolean.');
                    }
                    $data[$type] = $value;
                    break;
                case self::MANUAL_UNBLOCK:
                    if ($grouped) {
                        foreach (self::readList($value, 'Promotion cost price overrides') as $item) {
                            if (!is_string($item) || !preg_match('/^[pv]_\d+$/D', trim($item))) {
                                throw new InvalidArgumentException('Invalid promotion cost price override item.');
                            }
                        }
                    }
                    $data[$type] = $value;
                    break;
                default:
                    if ($grouped) {
                        throw new InvalidArgumentException('Unexpected promotion filter key: ' . $type);
                    }
                    $rule = self::readRule($type, $value, true);
                    if ($rule !== null) {
                        $legacyRules[] = $rule;
                    }
            }
        }

        if ($legacyRules !== []) {
            $data['include_groups'][] = ['operator' => 'all', 'rules' => $legacyRules];
        }

        return new self($data);
    }

    public function groups(): array {
        return $this->data['include_groups'];
    }

    public function exclusions(): array {
        return $this->data['exclude'] ?? [];
    }

    public static function splitSkuValues(array $values): array {
        $exact = [];
        $families = [];
        foreach ($values as $value) {
            if (is_array($value) && ($value['include_variants'] ?? false) === true) {
                $families[] = $value['sku'];
            } else {
                $exact[] = $value;
            }
        }
        return [$exact, $families];
    }

    public function hasSkuFamilies(): bool {
        foreach ($this->groups() as $group) {
            foreach ($group['rules'] as $rule) {
                if ($rule['type'] === 'sku:in' && self::splitSkuValues($rule['value'])[1] !== []) {
                    return true;
                }
            }
        }
        return isset($this->exclusions()['sku:in'])
            && self::splitSkuValues($this->exclusions()['sku:in'])[1] !== [];
    }

    public function toArray(): array {
        return $this->data;
    }

    public function forStorage(): array {
        $data = $this->data;
        unset($data[self::BLOCK_BELOW_COST], $data[self::MANUAL_UNBLOCK]);

        if (!empty($this->data[self::BLOCK_BELOW_COST])) {
            $data[self::BLOCK_BELOW_COST] = true;
            $items = array_filter((array)($this->data[self::MANUAL_UNBLOCK] ?? []), static function ($item): bool {
                return is_string($item) && preg_match('/^[pv]_\d+$/D', trim($item));
            });
            $items = array_values(array_unique(array_map('trim', $items)));
            if ($items !== []) {
                $data[self::MANUAL_UNBLOCK] = $items;
            }
        }

        return $data;
    }

    public function fingerprint(): string {
        return json_encode(self::sortForComparison($this->data), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function readGroups($groups): array {
        $result = [];
        foreach (self::readList($groups, 'Promotion filter groups') as $group) {
            $group = self::readMap($group, 'Promotion filter group');
            $operator = $group['operator'] ?? null;
            if (count($group) !== 2 || !in_array($operator, ['all', 'any'], true) || !array_key_exists('rules', $group)) {
                throw new InvalidArgumentException('A promotion filter group must contain an all or any operator and a list of rules.');
            }

            $rules = [];
            foreach (self::readList($group['rules'], 'Promotion filter rules') as $rule) {
                $rule = self::readMap($rule, 'Promotion filter rule');
                if (count($rule) !== 2 || !is_string($rule['type'] ?? null) || !array_key_exists('value', $rule)) {
                    throw new InvalidArgumentException('A promotion filter rule must contain a type and a value.');
                }
                $normalized = self::readRule($rule['type'], $rule['value'], false);
                if ($normalized !== null) {
                    $rules[] = $normalized;
                }
            }

            if ($rules !== []) {
                $result[] = ['operator' => $operator, 'rules' => $rules];
            }
        }

        return $result;
    }

    private static function readRule(string $type, $value, bool $legacy): ?array {
        $customField = strncmp($type, 'custom_field:', 13) === 0;
        if ($customField) {
            $type = 'custom_field:' . self::normalizeText(substr($type, 13));
            $customField = $type !== 'custom_field:';
        }

        $multiValue = $customField || in_array($type, ['categories:in', 'brand_id', 'sku:in'], true);
        $boolean = in_array($type, ['is_visible', 'is_featured'], true);
        $numeric = in_array($type, ['price:min', 'price:max', 'inventory_level:min', 'product_id'], true);
        if (!$multiValue && !$boolean && !$numeric && !in_array($type, ['sku', 'name:like'], true)) {
            throw new InvalidArgumentException('Unsupported promotion filter type: ' . $type);
        }

        // The flat SQL format skipped false (and any other empty value except numeric zero).
        if ($legacy && empty($value) && $value !== 0 && $value !== '0') {
            return null;
        }
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if ($multiValue) {
            $values = is_array($value) ? self::readList($value, $type)
                : ($customField ? [$value] : explode(',', self::readText($value, $type)));
            $normalized = [];
            foreach ($values as $item) {
                if ($type === 'sku:in' && !$legacy && (is_array($item) || $item instanceof stdClass)) {
                    $family = self::readMap($item, 'SKU family');
                    if (count($family) !== 2 || !is_string($family['sku'] ?? null)
                        || ($family['include_variants'] ?? null) !== true) {
                        throw new InvalidArgumentException('Invalid SKU family selection.');
                    }
                    $sku = trim(self::normalizeText($family['sku']), " '\"");
                    if ($sku === '') {
                        throw new InvalidArgumentException('SKU family selection requires a SKU.');
                    }
                    $normalized[] = ['sku' => $sku, 'include_variants' => true];
                    continue;
                }
                $item = self::readText($item, $type);
                if ($type === 'sku:in') {
                    $item = trim($item, " '\"");
                }
                if ($item === '' || ($legacy && $type === 'sku:in' && $item === '0')) {
                    continue;
                }
                if ($type === 'categories:in' || $type === 'brand_id') {
                    if (!preg_match('/^\d+$/D', $item)) {
                        throw new InvalidArgumentException('Invalid ID for promotion filter ' . $type);
                    }
                    $item = (int)$item;
                    if ($type === 'categories:in' && $item === 0) {
                        continue;
                    }
                }
                $normalized[] = $item;
            }
            if ($type === 'sku:in') {
                $seen = [];
                $value = [];
                foreach ($normalized as $item) {
                    $key = is_array($item) ? 'family:' . $item['sku'] : 'exact:' . $item;
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $value[] = $item;
                    }
                }
            } else {
                $value = array_values(array_unique($normalized, SORT_STRING));
            }
            if ($value === []) {
                return null;
            }
        } elseif ($boolean) {
            $value = !is_scalar($value) ? null : ($legacy
                ? (bool)$value
                : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE));
            if ($value === null) {
                throw new InvalidArgumentException('Invalid boolean for promotion filter ' . $type);
            }
        } elseif ($numeric) {
            $value = self::readText($value, $type);
            if ($value === '') {
                return null;
            }
            if (!is_numeric($value) || !is_finite((float)$value)) {
                throw new InvalidArgumentException('Invalid number for promotion filter ' . $type);
            }
            $value = $type === 'product_id' ? (int)$value : (float)$value;
        } else {
            $value = self::readText($value, $type);
            if ($value === '') {
                return null;
            }
        }

        return ['type' => $type, 'value' => $value];
    }

    private static function readMap($value, string $label): array {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }
        if (!is_array($value) || ($value !== [] && array_values($value) === $value)) {
            throw new InvalidArgumentException($label . ' must be an object.');
        }
        return $value;
    }

    private static function readList($value, string $label): array {
        if (!is_array($value) || array_values($value) !== $value) {
            throw new InvalidArgumentException($label . ' must be a list.');
        }
        return $value;
    }

    private static function readText($value, string $type): string {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Invalid value for promotion filter ' . $type);
        }
        return self::normalizeText((string)$value);
    }

    public static function normalizeText(string $value): string {
        return preg_replace_callback('/(?:\\\\u[0-9a-fA-F]{4})+/', static function (array $matches): string {
            return json_decode('"' . $matches[0] . '"') ?? $matches[0];
        }, trim($value));
    }

    private static function sortForComparison(array $value): array {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::sortForComparison($item);
            }
        }
        unset($item);

        if (array_values($value) === $value) {
            usort($value, static fn($left, $right): int => strcmp(json_encode($left), json_encode($right)));
        } else {
            ksort($value);
        }
        return $value;
    }
}
