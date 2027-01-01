<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Tests\Unit\Evaluator;

use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\FHIRPathEvaluator;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemEquality;
use Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDateTime;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathDecimal;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRPathTime;
use Ardenexal\FHIRTools\Component\FHIRPath\Type\FHIRTypedScalar;
use Ardenexal\FHIRTools\Component\Models\R4\DataType\CodeableConcept;
use Ardenexal\FHIRTools\Component\Models\R4\DataType\Coding;
use Ardenexal\FHIRTools\Component\Models\R4\DataType\Extension;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\CodePrimitive;
use Ardenexal\FHIRTools\Component\Models\R4\Primitive\StringPrimitive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemSet
 * @covers \Ardenexal\FHIRTools\Component\FHIRPath\Evaluator\ItemEquality
 */
final class ItemSetTest extends TestCase
{
    private ItemEquality $equality;

    protected function setUp(): void
    {
        $this->equality = (new FHIRPathEvaluator())->getComparisonService()->getItemEquality();
    }

    /**
     * An equal item under another key would be missed, and only in collections large enough to use keys.
     */
    public function testEqualItemsShareAKey(): void
    {
        $quantity = static fn (string|int|float $value, string $code): array => ['value' => $value, 'unit' => $code, 'system' => 'http://unitsofmeasure.org', 'code' => $code];
        $items    = [
            1, 1.0, '1', '1.0', new FHIRPathDecimal('1.00'), new FHIRTypedScalar('1.0', 'decimal'), new FHIRTypedScalar('1E0', 'decimal'),
            0, -0.0, new FHIRPathDecimal('-0.0'), new FHIRPathDecimal('0'),
            true, false, 'true', '', ' 1',
            '2020', new FHIRPathDateTime('@2020'), new FHIRTypedScalar('2020', 'date'), new FHIRPathDecimal('2020'),
            '2020-01-01', '@2020-01-01', new FHIRTypedScalar('2020-01-01', 'date'),
            '2020-01-01T00:00:00Z', '2020-01-01T10:00:00+10:00', '2020-01-01T00:00:00.000Z', new FHIRPathDateTime('@2020-01-01T00:00:00Z'),
            'T10:00:00', 'T10:00:00.000', '10:00:00', new FHIRTypedScalar('10:00:00', 'time'), new FHIRPathTime('@T10:00:00'), '8480-6', 'laboratory', new StringPrimitive(value: 'laboratory'), new CodePrimitive(value: 'laboratory'),
            new StringPrimitive(extension: [new Extension(url: 'urn:x')]), new StringPrimitive(extension: [new Extension(url: 'urn:x')]),
            $quantity(1, 'cm'), $quantity('10.0', 'mm'), $quantity(10, 'mm'), $quantity(1, '1'), $quantity(2020, '1'), $quantity(0.3, 'kg'), $quantity(300, 'g'),
            ['system' => 'urn:s', 'code' => 'a'], ['code'                                   => 'a', 'system' => 'urn:s'], ['code' => 'a'],
            ['coding' => [['system' => 'urn:s', 'code' => 'a']], 'text' => null], ['coding' => [['code' => 'a', 'system' => 'urn:s']]],
            self::concept('a'), self::concept('a'), self::concept('b'),
        ];

        $equalPairs = 0;
        foreach ($items as $i => $a) {
            foreach ($items as $j => $b) {
                if ($i === $j || $this->equality->equals($a, $b) !== true) {
                    continue;
                }

                ++$equalPairs;
                foreach (range(0, 5) as $depth) {
                    self::assertSame($this->equality->key($a, $depth), $this->equality->key($b, $depth), "Items {$i} and {$j} at depth {$depth}");
                }
            }
        }

        self::assertGreaterThan(50, $equalPairs);
    }

    public function testAnItemIsHeldOnceHoweverManyThereAre(): void
    {
        $set = new ItemSet($this->equality);
        foreach (range(1, 2) as $_) {
            foreach (range(0, 99) as $n) {
                self::assertSame($n, $set->add(self::concept("c{$n}")));
            }
        }

        self::assertCount(100, $set->items());
        self::assertSame(42, $set->find(self::concept('c42')));
        self::assertNull($set->find(self::concept('c100')));
    }

    /**
     * Items that share a key are compared one by one, so a key that took these for the same would make
     * the cost of a large collection quadratic.
     */
    #[DataProvider('distinctItems')]
    public function testDifferentItemsHaveKeysOfTheirOwn(\Closure $item): void
    {
        $keys = [];
        foreach (range(0, 59) as $n) {
            $keys[$this->equality->key($item($n), 4)] = true;
        }

        self::assertCount(60, $keys);
    }

    /**
     * @return iterable<string, array{\Closure(int): mixed}>
     */
    public static function distinctItems(): iterable
    {
        yield 'concepts that differ in a code' => [static fn (int $n): object => self::concept("c{$n}")];
        yield 'concepts that differ in the second coding' => [static fn (int $n): object => new CodeableConcept(coding: [new Coding(display: 'same'), new Coding(display: "c{$n}")])];
        yield 'instants' => [static fn (int $n): string => sprintf('2020-01-01T10:00:%02dZ', $n)];
        yield 'times' => [static fn (int $n): FHIRTypedScalar => new FHIRTypedScalar(sprintf('10:00:%02d', $n), 'time')];
        yield 'quantities' => [static fn (int $n): array => ['value' => $n, 'code' => 'mg']];
        yield 'components that differ in a quantity' => [static fn (int $n): array => ['code' => ['text' => 'same'], 'value' => ['value' => $n, 'code' => 'mg']]];
    }

    private static function concept(string $code): CodeableConcept
    {
        return new CodeableConcept(coding: [new Coding(code: new CodePrimitive(value: $code))]);
    }
}
