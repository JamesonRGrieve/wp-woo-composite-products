<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts;

use InvalidArgumentException;
use JsonException;

/**
 * A build-your-own product: slots, each with a choice of products, and how it is priced. A selection maps slot
 * keys to Choices; slots left out of it are empty.
 */
final readonly class Composite
{
    public const MISSING = 'missing';
    public const NOT_AN_OPTION = 'not_an_option';
    public const QUANTITY = 'quantity';

    /** @var list<Component> */
    public array $components;

    /** @param list<Component> $components */
    public function __construct(
        array $components,
        public Pricing $pricing = Pricing::PerItem,
    ) {
        if ($components === []) {
            throw new InvalidArgumentException('A composite needs at least one slot.');
        }
        $keys = array_map(static fn(Component $component): string => $component->key, $components);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('Two slots share a key.');
        }
        $this->components = $components;
    }

    /**
     * The default selection: each slot's default, else the first product of each slot that isn't optional.
     *
     * @return array<string, Choice>
     */
    public function defaults(): array
    {
        $selection = [];
        foreach ($this->components as $component) {
            $id = $component->default ?? ($component->optional ? null : $component->options[0]);
            if ($id !== null) {
                $selection[$component->key] = new Choice($id, $component->min);
            }
        }

        return $selection;
    }

    /**
     * What is wrong with a selection: a required slot left empty, a product the slot doesn't offer, or a quantity
     * outside the slot's range. Empty when it can be bought.
     *
     * @param array<string, Choice> $selection
     * @return list<array{string, Component}> problem code and slot
     */
    public function problems(array $selection): array
    {
        $problems = [];
        foreach ($this->components as $component) {
            $choice = $selection[$component->key] ?? null;
            if ($choice === null) {
                if (!$component->optional) {
                    $problems[] = [self::MISSING, $component];
                }
            } elseif (!in_array($choice->productId, $component->options, true)) {
                $problems[] = [self::NOT_AN_OPTION, $component];
            } elseif ($choice->quantity < $component->min || $choice->quantity > $component->max) {
                $problems[] = [self::QUANTITY, $component];
            }
        }

        return $problems;
    }

    /**
     * The valid choices of a selection, in slot order (unknown slots and invalid choices left out).
     *
     * @param array<string, Choice> $selection
     * @return list<array{Component, Choice}>
     */
    public function chosen(array $selection): array
    {
        $chosen = [];
        foreach ($this->components as $component) {
            $choice = $selection[$component->key] ?? null;
            if ($choice !== null && in_array($choice->productId, $component->options, true) && $choice->quantity >= $component->min && $choice->quantity <= $component->max) {
                $chosen[] = [$component, $choice];
            }
        }

        return $chosen;
    }

    /**
     * One composite's price with this selection; null when a chosen product has no price.
     *
     * @param array<string, Choice> $selection
     * @param array<int, float|null> $unitPrices by product ID
     */
    public function price(array $selection, array $unitPrices, float $own): ?float
    {
        if ($this->pricing === Pricing::Fixed) {
            return $own;
        }
        $price = $own;
        foreach ($this->chosen($selection) as [$component, $choice]) {
            $unit = $unitPrices[$choice->productId] ?? null;
            if ($unit === null) {
                return null;
            }
            $price += $unit * (float) $choice->quantity * (100.0 - $component->discount) / 100.0;
        }

        return round($price, 6);
    }

    /**
     * The lowest price it can be bought for (each required slot's cheapest priced product at its minimum), for
     * a "From" price; null when a required slot has no priced product.
     *
     * @param array<int, float|null> $unitPrices by product ID
     */
    public function lowestPrice(array $unitPrices, float $own): ?float
    {
        if ($this->pricing === Pricing::Fixed) {
            return $own;
        }
        $price = $own;
        foreach ($this->components as $component) {
            if ($component->optional) {
                continue;
            }
            $prices = array_filter(array_map(static fn(int $id): ?float => $unitPrices[$id] ?? null, $component->options), static fn(?float $unit): bool => $unit !== null);
            if ($prices === []) {
                return null;
            }
            $price += min($prices) * (float) $component->min * (100.0 - $component->discount) / 100.0;
        }

        return round($price, 6);
    }

    /**
     * How many composites the stock allows with this selection: null when nothing chosen limits it.
     *
     * @param array<string, Choice> $selection
     * @param array<int, int|null> $stock units on hand by product ID (null: unlimited)
     */
    public function available(array $selection, array $stock): ?int
    {
        $available = null;
        foreach ($this->chosen($selection) as [, $choice]) {
            $units = array_key_exists($choice->productId, $stock) ? $stock[$choice->productId] : 0;
            if ($units !== null) {
                $sets = intdiv(max(0, $units), $choice->quantity);
                $available = $available === null ? $sets : min($available, $sets);
            }
        }

        return $available;
    }

    /**
     * Whether every required slot offers at least one product the stock allows.
     *
     * @param array<int, int|null> $stock units on hand by product ID (null: unlimited)
     */
    public function buildable(array $stock): bool
    {
        foreach ($this->components as $component) {
            if ($component->optional) {
                continue;
            }
            $any = false;
            foreach ($component->options as $id) {
                $units = array_key_exists($id, $stock) ? $stock[$id] : 0;
                if ($units === null || $units >= $component->min) {
                    $any = true;
                    break;
                }
            }
            if (!$any) {
                return false;
            }
        }

        return true;
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public function toJson(): string
    {
        return json_encode([
            'components' => array_map(static fn(Component $component): array => $component->toArray(), $this->components),
            'pricing' => $this->pricing->value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** The composite stored by toJson(), or null when the value isn't one. */
    public static function fromJson(mixed $json): ?self
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $raw = $data['components'] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        try {
            $components = [];
            foreach (array_map(Component::fromArray(...), $raw) as $component) {
                if ($component === null) {
                    return null;
                }
                $components[] = $component;
            }

            return new self($components, Pricing::tryFrom(Read::string($data['pricing'] ?? null) ?? '') ?? Pricing::PerItem);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * A selection as stored in a cart line or on an order: slot key → [product ID, quantity].
     *
     * @param array<string, Choice> $selection
     * @return array<string, array{int, int}>
     */
    public static function selectionToArray(array $selection): array
    {
        return array_map(static fn(Choice $choice): array => [$choice->productId, $choice->quantity], $selection);
    }

    /** @return array<string, Choice> */
    public static function selectionFromArray(mixed $value): array
    {
        $selection = [];
        foreach (Read::rows($value) as $key => $pair) {
            $product = Read::whole($pair[0] ?? null);
            $quantity = Read::whole($pair[1] ?? null) ?? 0;
            if (is_string($key) && $product !== null && $quantity > 0) {
                $selection[$key] = new Choice($product, $quantity);
            }
        }

        return $selection;
    }
}
