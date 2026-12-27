<?php declare(strict_types=1);

namespace Bref\Test\Cloud;

use Bref\Cloud\CronExpression;
// phpcs:ignore SlevomatCodingStandard.Namespaces.UnusedUses.UnusedUse -- the coding standard does not read attributes yet
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CronExpressionTest extends TestCase
{
    /** All of them were accepted by EventBridge. */
    #[DataProvider('validExpressions')]
    public function test_valid_expressions(string $expression): void
    {
        self::assertSame("cron($expression)", CronExpression::parse($expression));
    }

    public static function validExpressions(): iterable
    {
        $expressions = [
            '0 8 * * ? *',
            '*/15 * * * ? *',
            '0/15 * * * ? *',
            '10-40/10 * * * ? *',
            '*/59 */23 */31 */12 ? *',
            '05 08 * * ? *',
            '0,30 22-3 * * ? *',
            '0 8 1,15 * ? *',
            '0 8 L * ? *',
            '0 8 L-30 * ? *',
            '0 8 LW * ? *',
            '0 8 31W * ? *',
            '0 8 * JAN,jul-SEP ? *',
            '0 8 * 1/3 ? *',
            '0 8 ? * MON *',
            '0 8 ? * mon-FRI *',
            '0 8 ? * FRI-MON *',
            '0 8 ? * MON-WED,6 *',
            '0 8 ? * */7 *',
            '0 8 ? * FRI#3 *',
            '0 8 ? * 1#5 *',
            '0 8 ? * FRIL *',
            '0 8 ? * L *',
            '0 8 * * ? 1970-2199',
            '0 8 * * ? 2027/2',
        ];
        foreach ($expressions as $expression) {
            yield $expression => [$expression];
        }
    }

    public function test_extra_spaces_are_removed(): void
    {
        self::assertSame('cron(0 8 * * ? *)', CronExpression::parse(' 0  8 * * ? * '));
    }

    #[DataProvider('invalidExpressions')]
    public function test_invalid_expressions(string $expression, string $expectedError): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedError);

        CronExpression::parse($expression);
    }

    public static function invalidExpressions(): iterable
    {
        yield 'empty' => ['', 'must have the 6 fields of AWS'];
        yield 'crontab format' => ['0 8 * * *', 'must have the 6 fields of AWS'];
        yield 'with cron()' => ['cron(0 8 * * ? *)', 'Remove `cron()`'];
        yield 'a rate' => ['rate(5 minutes)', '`rate: Rate::minutes(5)`'];
        yield 'both days' => ['0 8 1 * MON *', 'must be `?`'];
        yield 'no day' => ['0 8 ? * ? *', 'must be `?`'];
        yield 'minutes' => ['60 * * * ? *', 'Invalid minutes `60`'];
        yield '? for the minutes' => ['? 8 * * ? *', 'Invalid minutes `?`'];
        yield 'step of 0' => ['*/0 * * * ? *', 'Invalid minutes `*/0`'];
        yield 'hours' => ['0 24 * * ? *', 'Invalid hours `24`'];
        yield 'step of the hours' => ['0 */30 * * ? *', 'Invalid hours `*/30`'];
        yield 'day 0' => ['0 8 0 * ? *', 'Invalid day of month `0`'];
        yield 'L in a list' => ['0 8 1,L * ? *', 'Invalid day of month `1,L`'];
        yield 'month' => ['0 8 * 13 ? *', 'Invalid month `13`'];
        yield 'name of the month' => ['0 8 * MARCH ? *', 'Invalid month `MARCH`'];
        yield 'day of week 0' => ['0 8 ? * 0 *', 'Invalid day of week `0`'];
        yield 'sixth Friday' => ['0 8 ? * FRI#6 *', 'Invalid day of week `FRI#6`'];
        yield 'year' => ['0 8 * * ? 1969', 'Invalid year `1969`'];
        yield 'trailing comma' => ['0 8 1, * ? *', 'Invalid day of month `1,`'];
    }
}
