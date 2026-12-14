<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\Castable;
use InvalidArgumentException;
use JsonSerializable;

/**
 * Immutable money value object. All amounts are stored as integer paisa
 * (1 PKR = 100 paisa) to avoid floating point drift. Serializes to an
 * integer (paisa) so the API always speaks in the smallest unit.
 */
final class Money implements JsonSerializable, Castable
{
    public function __construct(public readonly int $paisa)
    {
    }

    public static function fromPaisa(int $paisa): self
    {
        return new self($paisa);
    }

    /** Build from a rupee amount (e.g. "1234.56" or 1234.56). */
    public static function fromRupees(int|float|string $rupees): self
    {
        return new self((int) round(((float) $rupees) * 100));
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function rupees(): float
    {
        return $this->paisa / 100;
    }

    public function isZero(): bool
    {
        return $this->paisa === 0;
    }

    public function plus(Money $other): self
    {
        return new self($this->paisa + $other->paisa);
    }

    public function minus(Money $other): self
    {
        return new self($this->paisa - $other->paisa);
    }

    /** Multiply by a scalar, rounding to the nearest paisa. */
    public function times(int|float $factor): self
    {
        return new self((int) round($this->paisa * $factor));
    }

    /**
     * Split this amount across the given integer ratios with no paisa lost.
     * Uses the largest-remainder method: floor each share, then hand the
     * leftover paisa out one at a time to the shares with the biggest remainder.
     *
     * @param  array<int|float>  $ratios
     * @return array<int, Money>
     */
    public function allocate(array $ratios): array
    {
        if (count($ratios) === 0) {
            throw new InvalidArgumentException('Cannot allocate to zero targets.');
        }

        $total = array_sum($ratios);
        if ($total <= 0) {
            throw new InvalidArgumentException('Allocation ratios must sum to a positive value.');
        }

        $shares = [];
        $remainders = [];
        $allocated = 0;

        foreach ($ratios as $i => $ratio) {
            $exact = $this->paisa * $ratio / $total;
            $floor = (int) floor($exact);
            $shares[$i] = $floor;
            $remainders[$i] = $exact - $floor;
            $allocated += $floor;
        }

        $leftover = $this->paisa - $allocated;

        // Distribute leftover paisa to the largest remainders first.
        arsort($remainders);
        foreach (array_keys($remainders) as $i) {
            if ($leftover <= 0) {
                break;
            }
            $shares[$i]++;
            $leftover--;
        }

        ksort($shares);

        return array_map(fn (int $p) => new self($p), $shares);
    }

    /**
     * Split evenly across N targets with no paisa lost.
     *
     * @return array<int, Money>
     */
    public function allocateEvenly(int $n): array
    {
        return $this->allocate(array_fill(0, $n, 1));
    }

    /** Human formatted, e.g. "Rs 1,234.56". */
    public function format(string $symbol = 'Rs'): string
    {
        return trim($symbol.' '.number_format($this->paisa / 100, 2));
    }

    public function jsonSerialize(): int
    {
        return $this->paisa;
    }

    public function __toString(): string
    {
        return (string) $this->paisa;
    }

    public static function castUsing(array $arguments): string
    {
        return \App\Casts\MoneyCast::class;
    }
}
