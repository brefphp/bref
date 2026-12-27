<?php declare(strict_types=1);

namespace Bref\Cloud;

use RuntimeException;

/**
 * How often something runs, e.g. `Rate::minutes(5)` for every 5 minutes.
 *
 * @experimental
 */
final class Rate
{
    private function __construct(
        private readonly int $value,
        private readonly string $unit,
    ) {
        if ($value < 1) {
            throw new RuntimeException("Rate::{$unit}s($value) is invalid: the minimum is 1");
        }
    }

    public static function minutes(int $minutes): self
    {
        return new self($minutes, 'minute');
    }

    public static function hours(int $hours): self
    {
        return new self($hours, 'hour');
    }

    public static function days(int $days): self
    {
        return new self($days, 'day');
    }

    /**
     * @internal
     */
    public function toExpression(): string
    {
        // AWS rejects `rate(1 minutes)` and `rate(5 minute)`
        return "rate($this->value $this->unit" . ($this->value === 1 ? '' : 's') . ')';
    }
}
