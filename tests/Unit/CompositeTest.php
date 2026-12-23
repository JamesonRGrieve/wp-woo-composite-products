<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooCompositeProducts\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooCompositeProducts\Choice;
use WooCompositeProducts\Component;
use WooCompositeProducts\ComponentLines;
use WooCompositeProducts\Composite;
use WooCompositeProducts\Pricing;

final class CompositeTest extends TestCase
{
    private Composite $bike;

    protected function setUp(): void
    {
        $this->bike = new Composite([
            new Component('frame', 'Frame', [41, 42], default: 42),
            new Component('wheels', 'Wheels', [50, 51], min: 2),
            new Component('bell', 'Bell', [60], optional: true, max: 2, discount: 50.0),
        ]);
    }

    public function testDefaultsFillEveryRequiredSlot(): void
    {
        $defaults = $this->bike->defaults();

        self::assertSame(['frame', 'wheels'], array_keys($defaults));
        self::assertSame(42, $defaults['frame']->productId);
        self::assertSame(2, $defaults['wheels']->quantity);
        self::assertSame([], $this->bike->problems($defaults));
    }

    public function testProblemsNameTheSlot(): void
    {
        $problems = $this->bike->problems(['frame' => new Choice(99), 'bell' => new Choice(60, 3)]);

        self::assertSame(
            [[Composite::NOT_AN_OPTION, 'frame'], [Composite::MISSING, 'wheels'], [Composite::QUANTITY, 'bell']],
            array_map(static fn(array $problem): array => [$problem[0], $problem[1]->key], $problems),
        );
    }

    public function testPerItemPriceAddsEachChoiceLessItsSlotDiscount(): void
    {
        $prices = [41 => 300.0, 42 => 350.0, 50 => 40.0, 51 => 60.0, 60 => 10.0];
        $selection = ['frame' => new Choice(41), 'wheels' => new Choice(51, 2), 'bell' => new Choice(60, 2)];

        // base 20 + frame 300 + 2 × 60 + 2 × 10 at half price
        self::assertSame(450.0, $this->bike->price($selection, $prices, 20.0));
        // cheapest build: base + cheapest frame + two cheapest wheels; the bell is optional
        self::assertSame(400.0, $this->bike->lowestPrice($prices, 20.0));
        self::assertNull($this->bike->price($selection, [41 => 300.0], 20.0), 'a chosen product without a price');
        self::assertSame(99.0, (new Composite($this->bike->components, Pricing::Fixed))->price($selection, $prices, 99.0));
    }

    public function testStockLimitsHowManyCanBeBuilt(): void
    {
        $selection = ['frame' => new Choice(41), 'wheels' => new Choice(50, 2)];

        self::assertSame(2, $this->bike->available($selection, [41 => 5, 50 => 5]));
        self::assertNull($this->bike->available($selection, [41 => null, 50 => null]));
        self::assertTrue($this->bike->buildable([41 => 0, 42 => 1, 50 => 1, 51 => 2]));
        self::assertFalse($this->bike->buildable([41 => 3, 42 => 3, 50 => 1, 51 => 1]), 'no wheel comes in twos');
    }

    public function testRoundTripsThroughJsonAndSelectionsThroughArrays(): void
    {
        $copy = Composite::fromJson($this->bike->toJson());

        self::assertNotNull($copy);
        self::assertTrue($this->bike->equals($copy));
        self::assertNull(Composite::fromJson('{"components": []}'));
        self::assertNull(Composite::fromJson('nope'));

        $selection = ['frame' => new Choice(41), 'wheels' => new Choice(50, 2)];
        self::assertEquals($selection, Composite::selectionFromArray(Composite::selectionToArray($selection)));
        self::assertSame([], Composite::selectionFromArray(['frame' => ['41', 1], 7 => [1, 1]]));
    }

    public function testSlotsReadAndWriteAsLines(): void
    {
        $text = "frame | Frame | 41, 42 | default=42\nwheels | Wheels | 50, 51 | qty=2\n\nbell | Bell | 60 | optional qty=1-2 discount=50";

        $components = ComponentLines::parse($text);

        self::assertEquals($this->bike->components, $components);
        self::assertSame("frame | Frame | 41, 42 | default=42\nwheels | Wheels | 50, 51 | qty=2\nbell | Bell | 60 | optional qty=1-2 discount=50", ComponentLines::format($components));
    }

    public function testRefusesSlotsThatCantBeSold(): void
    {
        foreach ([
            static fn() => new Component('Bad Key', 'X', [1]),
            static fn() => new Component('x', 'X', []),
            static fn() => new Component('x', 'X', [1], min: 2, max: 1),
            static fn() => new Component('x', 'X', [1], default: 2),
            static fn() => new Component('x', 'X', [1], discount: 100.0),
            static fn() => new Composite([]),
            static fn() => new Composite([new Component('x', 'X', [1]), new Component('x', 'Y', [2])]),
            static fn() => ComponentLines::parse('x | X | 1 | sometimes'),
        ] as $make) {
            try {
                $make();
                self::fail('accepted a slot that cannot be sold');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
