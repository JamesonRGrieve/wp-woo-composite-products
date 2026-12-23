<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts;

use InvalidArgumentException;

/**
 * One slot of a composite: the products (or variations) the buyer chooses from, whether it may be left empty,
 * how many of the choice go in per composite, the choice made by default, and a discount on the slot's price.
 */
final readonly class Component
{
    /** @var list<int> */
    public array $options;
    public int $max;

    /** @param list<int> $options */
    public function __construct(
        public string $key,
        public string $title,
        array $options,
        public bool $optional = false,
        public int $min = 1,
        ?int $max = null,
        public ?int $default = null,
        public float $discount = 0.0,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,64}$/', $key) !== 1) {
            throw new InvalidArgumentException("A slot key is 1–64 lowercase letters, digits, - or _, got \"{$key}\".");
        }
        if (trim($title) === '') {
            throw new InvalidArgumentException("Slot \"{$key}\" needs a title.");
        }
        $options = array_values(array_unique($options));
        if ($options === [] || min($options) < 1) {
            throw new InvalidArgumentException("Slot \"{$key}\" needs products to choose from.");
        }
        $max ??= $min;
        if ($min < 1 || $max < $min) {
            throw new InvalidArgumentException("Slot \"{$key}\" takes at least 1, and its maximum is not below its minimum.");
        }
        if ($default !== null && !in_array($default, $options, true)) {
            throw new InvalidArgumentException("Slot \"{$key}\"'s default is one of its products.");
        }
        if ($discount < 0 || $discount >= 100) {
            throw new InvalidArgumentException("Slot \"{$key}\"'s discount is a percentage from 0 to under 100.");
        }
        $this->options = $options;
        $this->max = $max;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'options' => $this->options,
            'optional' => $this->optional,
            'min' => $this->min,
            'max' => $this->max,
            'default' => $this->default,
            'discount' => $this->discount,
        ];
    }

    /** @throws InvalidArgumentException when the values aren't a valid slot */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $key = $value['key'] ?? null;
        $title = $value['title'] ?? null;
        $options = $value['options'] ?? null;
        $min = $value['min'] ?? 1;
        $max = $value['max'] ?? null;
        $default = $value['default'] ?? null;
        $discount = $value['discount'] ?? 0.0;
        if (!is_string($key) || !is_string($title) || !is_array($options) || !is_int($min) || !(is_int($max) || $max === null)
            || !(is_int($default) || $default === null) || !(is_int($discount) || is_float($discount))) {
            return null;
        }

        return new self($key, $title, array_values(array_filter($options, is_int(...))), ($value['optional'] ?? false) === true, $min, $max, $default, (float) $discount);
    }
}
