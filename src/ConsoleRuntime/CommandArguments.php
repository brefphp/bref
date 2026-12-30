<?php declare(strict_types=1);

namespace Bref\ConsoleRuntime;

use InvalidArgumentException;

/**
 * @internal
 */
final class CommandArguments
{
    /**
     * Split a command string into arguments, with the quoting rules of a POSIX shell.
     *
     * Only spaces, quotes and backslashes are special: variables, `$(...)`, `;`, `|`, `&&`, `>` or `*` are plain text.
     *
     * @return list<string>
     */
    public static function parse(string $command): array
    {
        $arguments = [];
        $current = null; // `null` between arguments, because `''` is an empty argument
        $quote = null;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];
            $next = $command[$i + 1] ?? '';

            if ($char === $quote) {
                $quote = null;
            } elseif ($quote === "'") {
                $current .= $char;
            } elseif ($char === '\\' && $next === "\n") {
                // The argument continues on the next line
                $i++;
            } elseif ($char === '\\' && $next !== '' && ($quote === null || str_contains('$`"\\', $next))) {
                // Between double quotes, a backslash only escapes these characters
                $current .= $next;
                $i++;
            } elseif ($quote === null && ($char === "'" || $char === '"')) {
                $quote = $char;
                $current ??= '';
            } elseif ($quote === null && str_contains(" \t\n", $char)) {
                if ($current !== null) {
                    $arguments[] = $current;
                    $current = null;
                }
            } else {
                $current .= $char;
            }
        }

        if ($quote !== null) {
            throw new InvalidArgumentException('The command has an opening quote without a closing quote');
        }

        if ($current !== null) {
            $arguments[] = $current;
        }

        return $arguments;
    }
}
