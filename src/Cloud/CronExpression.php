<?php declare(strict_types=1);

namespace Bref\Cloud;

use RuntimeException;

/**
 * Validates the cron expressions of AWS on the machine that deploys, instead of failing during the deployment.
 *
 * AWS also accepts a few expressions that cannot be intended, e.g. `0/90` for the minutes: they are errors here.
 *
 * @internal
 */
final class CronExpression
{
    private const array FIELDS = [
        'minutes' => ['min' => 0, 'max' => 59, 'expected' => '0 to 59'],
        'hours' => ['min' => 0, 'max' => 23, 'expected' => '0 to 23'],
        'day of month' => ['min' => 1, 'max' => 31, 'expected' => '1 to 31, `L` for the last day, `15W` for the weekday closest to the 15th, or `?`'],
        'month' => ['min' => 1, 'max' => 12, 'expected' => '1 to 12, or JAN to DEC', 'names' => ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC']],
        'day of week' => ['min' => 1, 'max' => 7, 'expected' => 'SUN to SAT, or 1 (Sunday) to 7 (Saturday), `FRI#2` for the second Friday of the month, `FRIL` for the last one, or `?`', 'names' => ['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT']],
        'year' => ['min' => 1970, 'max' => 2199, 'expected' => '1970 to 2199'],
    ];

    /**
     * @return string The expression in the format of AWS: `cron(0 8 * * ? *)`.
     */
    public static function parse(string $expression): string
    {
        $expression = trim($expression);
        if (preg_match('/^(cron|rate)\s*\(/i', $expression, $matches) === 1) {
            throw new RuntimeException(strtolower($matches[1]) === 'cron'
                ? "Remove `cron()` from the cron expression `$expression`, e.g. `0 8 * * ? *`"
                : "`$expression` is not a cron expression: use the `rate` argument, e.g. `rate: Rate::minutes(5)`");
        }

        $fields = preg_split('/\s+/', $expression) ?: [];
        if (count($fields) !== count(self::FIELDS)) {
            throw new RuntimeException(sprintf(
                'The cron expression `%s` must have the 6 fields of AWS: minutes, hours, day of month, month, day of week, year. For example `0 8 * * ? *` runs every day at 8:00 UTC',
                $expression,
            ));
        }
        foreach (array_combine(array_keys(self::FIELDS), $fields) as $name => $field) {
            if (! self::isValid($name, $field)) {
                throw new RuntimeException(sprintf(
                    'Invalid %s `%s` in the cron expression `%s`: expected %s. `*`, lists (`1,3`), ranges (`1-3`) and steps (`*/2`) work too',
                    $name,
                    $field,
                    $expression,
                    self::FIELDS[$name]['expected'],
                ));
            }
        }
        if (($fields[2] === '?') === ($fields[4] === '?')) {
            throw new RuntimeException("The day of month or the day of week must be `?` in the cron expression `$expression`, and not both: `0 8 * * ? *` runs every day, `0 8 ? * MON *` every Monday");
        }

        return 'cron(' . implode(' ', $fields) . ')';
    }

    private static function isValid(string $name, string $field): bool
    {
        ['min' => $min, 'max' => $max] = self::FIELDS[$name];
        $field = strtoupper($field);
        foreach (self::FIELDS[$name]['names'] ?? [] as $index => $value) {
            $field = str_replace($value, (string) ($min + $index), $field);
        }
        $isValue = fn (string $value) => ctype_digit($value) && $value >= $min && $value <= $max;

        if ($name === 'day of month') {
            if (
                in_array($field, ['?', 'L', 'LW'], true)
                || preg_match('/^L-([1-9]|[12]\d|30)$/', $field) === 1
                || (str_ends_with($field, 'W') && $isValue(substr($field, 0, -1)))
            ) {
                return true;
            }
        }
        if ($name === 'day of week' && preg_match('/^(\?|L|[1-7]L|[1-7]#[1-5])$/', $field) === 1) {
            return true;
        }

        foreach (explode(',', $field) as $item) {
            if (preg_match('/^(?:\*|(\d+)(?:-(\d+))?)(?:\/(\d+))?$/', $item, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
                return false;
            }
            // `22-3` and `FRI-MON` are valid
            foreach ([$matches[1], $matches[2]] as $value) {
                if ($value !== null && ! $isValue($value)) {
                    return false;
                }
            }
            if ($matches[3] !== null && ((int) $matches[3] < 1 || (int) $matches[3] > $max)) {
                return false;
            }
        }

        return true;
    }
}
