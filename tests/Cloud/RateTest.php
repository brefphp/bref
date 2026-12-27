<?php declare(strict_types=1);

namespace Bref\Test\Cloud;

use Bref\Cloud\Rate;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RateTest extends TestCase
{
    public function test_the_expressions_of_AWS(): void
    {
        self::assertSame('rate(1 minute)', Rate::minutes(1)->toExpression());
        self::assertSame('rate(5 minutes)', Rate::minutes(5)->toExpression());
        self::assertSame('rate(1 hour)', Rate::hours(1)->toExpression());
        self::assertSame('rate(7 days)', Rate::days(7)->toExpression());
    }

    public function test_the_minimum_is_1(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rate::minutes(0) is invalid: the minimum is 1');

        Rate::minutes(0);
    }
}
