<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\FHIRPath\Evaluator;

/**
 * Items in the order they were added, each held once by FHIRPath `=`.
 *
 * A few primitives are compared one by one. Beyond that, and for complex values from the second one on,
 * an item is only compared with those that share its {@see ItemEquality::key()}.
 *
 * @author Ardenexal <https://github.com/Ardenexal>
 */
final class ItemSet
{
    /** How many items may be compared one by one before keys pay for themselves. */
    private const int LINEAR_LIMIT = 8;

    /**
     * How many levels of a complex value a key may read. One level tells most values apart, but every
     * CodeableConcept with one coding has the same first level.
     */
    private const int MAX_DEPTH = 4;

    private int $depth = 1;

    /** @var list<mixed> */
    private array $items = [];

    /**
     * Where each object is. $items keeps the objects alive, so no other object can take over an id.
     *
     * @var array<int, int>
     */
    private array $positions = [];

    /** @var array<string, list<int>>|null positions by key, or null while the items are compared one by one */
    private ?array $buckets = null;

    public function __construct(private readonly ItemEquality $equality)
    {
    }

    /**
     * Add an item, unless an equal one is held already.
     *
     * @return int the position of the item, or of the one equal to it
     */
    public function add(mixed $item): int
    {
        [$found, $key] = $this->locate($item);
        if ($found !== null) {
            return $found;
        }

        $position      = count($this->items);
        $this->items[] = $item;
        if (is_object($item)) {
            $this->positions[spl_object_id($item)] = $position;
        }

        if ($key !== null) {
            $this->buckets[$key][] = $position;
            if ($this->depth < self::MAX_DEPTH && count($this->buckets[$key]) > self::LINEAR_LIMIT) {
                ++$this->depth;
                $this->fillBuckets();
            }
        } elseif ($position >= self::LINEAR_LIMIT || ($position > 0 && !is_scalar($item))) {
            $this->fillBuckets();
        }

        return $position;
    }

    /** The position of the item equal to this one, or null when none is held. */
    public function find(mixed $item): ?int
    {
        return $this->locate($item)[0];
    }

    /**
     * @return list<mixed>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * @return array{int|null, string|null} the position of an equal item, and the key it was looked up by
     */
    private function locate(mixed $item): array
    {
        if (is_object($item) && isset($this->positions[spl_object_id($item)])) {
            return [$this->positions[spl_object_id($item)], null];
        }

        $key        = $this->buckets === null ? null : $this->equality->key($item, $this->depth);
        $candidates = $key           === null ? array_keys($this->items) : ($this->buckets[$key] ?? []);

        foreach ($candidates as $position) {
            if ($this->equality->equals($this->items[$position], $item) === true) {
                return [$position, $key];
            }
        }

        return [null, $key];
    }

    private function fillBuckets(): void
    {
        $this->buckets = [];
        foreach ($this->items as $position => $item) {
            $this->buckets[$this->equality->key($item, $this->depth)][] = $position;
        }
    }
}
