<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts;

use InvalidArgumentException;

/**
 * Slots as text, one a line: `key | Title | product IDs | settings`, where the settings (any order, space or
 * comma separated, all optional) are `optional`, `qty=2` or `qty=1-3`, `default=<product ID>` and
 * `discount=<percent>`. For example: `base | Base | 41, 42, 43 | default=42` or `extra | Extra | 50, 51 | optional
 * qty=1-2`.
 */
final class ComponentLines
{
    /**
     * @return list<Component>
     * @throws InvalidArgumentException naming the line that can't be read
     */
    public static function parse(string $text): array
    {
        $components = [];
        foreach (preg_split('/\R/', $text) ?: [] as $number => $line) {
            if (trim($line) === '') {
                continue;
            }
            try {
                $components[] = self::component($line);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(sprintf('line %d: %s', $number + 1, $e->getMessage()), 0, $e);
            }
        }

        return $components;
    }

    /** @param list<Component> $components */
    public static function format(array $components): string
    {
        return implode("\n", array_map(static function (Component $component): string {
            $settings = [];
            if ($component->optional) {
                $settings[] = 'optional';
            }
            if ($component->min !== 1 || $component->max !== 1) {
                $settings[] = 'qty=' . ($component->min === $component->max ? $component->min : $component->min . '-' . $component->max);
            }
            if ($component->default !== null) {
                $settings[] = 'default=' . $component->default;
            }
            if ($component->discount > 0) {
                $settings[] = 'discount=' . (string) $component->discount;
            }

            return implode(' | ', array_filter([$component->key, $component->title, implode(', ', $component->options), implode(' ', $settings)], static fn(string $part): bool => $part !== ''));
        }, $components));
    }

    private static function component(string $line): Component
    {
        $parts = array_map(trim(...), explode('|', $line));
        if (count($parts) < 3 || count($parts) > 4) {
            throw new InvalidArgumentException('expected "key | Title | product IDs | settings".');
        }
        $ids = [];
        foreach (array_filter(array_map(trim(...), explode(',', $parts[2])), static fn(string $id): bool => $id !== '') as $id) {
            if (preg_match('/^\d+$/', $id) !== 1) {
                throw new InvalidArgumentException("\"{$id}\" isn't a product ID.");
            }
            $ids[] = (int) $id;
        }
        $optional = false;
        $min = 1;
        $max = null;
        $default = null;
        $discount = 0.0;
        $settings = preg_split('/[\s,]+/', $parts[3] ?? '', -1, PREG_SPLIT_NO_EMPTY);
        foreach ($settings === false ? [] : $settings as $setting) {
            if ($setting === 'optional') {
                $optional = true;
            } elseif (preg_match('/^qty=(\d+)(?:-(\d+))?$/', $setting, $m) === 1) {
                $min = (int) $m[1];
                $max = isset($m[2]) ? (int) $m[2] : $min;
            } elseif (preg_match('/^default=(\d+)$/', $setting, $m) === 1) {
                $default = (int) $m[1];
            } elseif (preg_match('/^discount=(\d+(?:\.\d+)?)%?$/', $setting, $m) === 1) {
                $discount = (float) $m[1];
            } else {
                throw new InvalidArgumentException("unknown setting \"{$setting}\".");
            }
        }

        return new Component($parts[0], $parts[1], $ids, $optional, $min, $max, $default, $discount);
    }
}
