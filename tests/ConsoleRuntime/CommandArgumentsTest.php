<?php declare(strict_types=1);

namespace Bref\Test\ConsoleRuntime;

use Bref\ConsoleRuntime\CommandArguments;
use InvalidArgumentException;
// phpcs:ignore SlevomatCodingStandard.Namespaces.UnusedUses.UnusedUse -- the coding standard does not read attributes yet
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommandArgumentsTest extends TestCase
{
    #[DataProvider('provideCommands')]
    public function test parse(string $command, array $expected)
    {
        $this->assertSame($expected, CommandArguments::parse($command));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideCommands(): iterable
    {
        yield 'empty' => ['', []];
        yield 'only spaces' => ["  \n ", []];
        yield 'arguments and options' => ['migrate --force  --step=1', ['migrate', '--force', '--step=1']];
        yield 'several lines' => ["migrate\n    --force\n", ['migrate', '--force']];
        yield 'escaped end of line' => ["migrate \\\n --for\\\nce", ['migrate', '--force']];
        yield 'single quotes' => ["--name='John \"\\n\" Doe' 'a'b", ['--name=John "\n" Doe', 'ab']];
        yield 'double quotes' => ['--name="John \'Doe\'" "a"b', ["--name=John 'Doe'", 'ab']];
        yield 'empty arguments' => ["'' \"\"", ['', '']];
        yield 'a single quote in single quotes' => ["--execute='echo '\\''é'\\'';'", ["--execute=echo 'é';"]];
        yield 'escapes in double quotes' => ['"\$a \"b\" \\\\ \`c\` App\Models\User"', ['$a "b" \\ `c` App\Models\User']];
        yield 'escapes without quotes' => ['a\ b \"c\" \$d App\\\\User', ['a b', '"c"', '$d', 'App\User']];
        yield 'backslash at the end' => ['foo\\', ['foo\\']];
        yield 'PHP code' => ["tinker --execute='\$user = User::first(); echo \$user->email;'", ['tinker', '--execute=$user = User::first(); echo $user->email;']];
        yield 'variables in double quotes' => ['tinker --execute="echo $user;"', ['tinker', '--execute=echo $user;']];
        yield 'shell syntax' => ['a;b && c|d >e $(f) `g` * ~ #h', ['a;b', '&&', 'c|d', '>e', '$(f)', '`g`', '*', '~', '#h']];
    }

    public function test long arguments()
    {
        $value = str_repeat('é\\\\"\'$ ', 1_000_000);

        $this->assertSame([$value], CommandArguments::parse("'" . str_replace("'", "'\\''", $value) . "'"));
        $this->assertSame([$value], CommandArguments::parse('"' . addcslashes($value, '"\\$`') . '"'));
    }

    #[DataProvider('provideUnclosedQuotes')]
    public function test unclosed quotes(string $command)
    {
        $this->expectException(InvalidArgumentException::class);

        CommandArguments::parse($command);
    }

    /**
     * @return list<array{string}>
     */
    public static function provideUnclosedQuotes(): array
    {
        return [["foo 'bar"], ['foo "bar'], ['foo "bar\"']];
    }
}
