<?php

declare(strict_types=1);

namespace Systemsdk\PhpCPD\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Systemsdk\PhpCPD\Cli\CliParser;
use Systemsdk\PhpCPD\Exceptions\CliParserException;

final class CliParserTest extends TestCase
{
    public function testEmptyOrScriptOnlyArgvReturnsEmptyTuples(): void
    {
        $parser = new CliParser();

        self::assertSame([[], []], $parser->parse([], 'hv', ['help', 'version']));
        self::assertSame([[], []], $parser->parse(['phpcpd'], 'hv', ['help', 'version']));
        self::assertSame([[['--help', null]], []], $parser->parse(['--help'], 'hv', ['help']));
    }

    public function testParsesShortFlagsClustersAndValues(): void
    {
        $parser = new CliParser();
        $argv = ['phpcpd', '-hv', '-oInline', '-o=WithEquals', '-p', 'Separate', '-q', '-qAttached', 'src'];

        $result = $parser->parse($argv, ':-hvo:p:q::');

        self::assertSame(
            [
                ['h', null],
                ['v', null],
                ['o', 'Inline'],
                ['o', '=WithEquals'],
                ['p', 'Separate'],
                ['q', null],
                ['q', 'Attached'],
            ],
            $result[0]
        );
        self::assertSame(['src'], $result[1]);
    }

    public function testParsesLongFlagsRepeatableOptionsAndOptionalValues(): void
    {
        $parser = new CliParser();
        $argv = [
            'phpcpd',
            '--fuzzy',
            '--suffix=.php',
            '--suffix',
            '.inc',
            '--exclude=path/a=b.php',
            '--min-lines=',
            '10',
            '--opt-flag==',
            '--opt-empty=',
            '--opt-empty',
            'src',
            'tests',
        ];

        $result = $parser->parse(
            $argv,
            '',
            ['', '=', '==', 'fuzzy', 'suffix=', 'exclude=', 'min-lines=', 'opt-flag==', 'opt-empty==']
        );

        self::assertSame(
            [
                ['--fuzzy', null],
                ['--suffix', '.php'],
                ['--suffix', '.inc'],
                ['--exclude', 'path/a=b.php'],
                ['--min-lines', '10'],
                ['--opt-flag', '='],
                ['--opt-empty', ''],
                ['--opt-empty', null],
            ],
            $result[0]
        );
        self::assertSame(['src', 'tests'], $result[1]);
    }

    public function testHandlesNumericShortAndLongOptionNamesWithoutTypeError(): void
    {
        $parser = new CliParser();
        $argv = ['phpcpd', '-0', '-1val', '--0', '--12=abc', 'src'];

        $result = $parser->parse($argv, '01:', ['0', '123=']);

        self::assertSame(
            [
                ['0', null],
                ['1', 'val'],
                ['--0', null],
                ['--123', 'abc'],
            ],
            $result[0]
        );
        self::assertSame(['src'], $result[1]);
    }

    public function testPreservesPositionalFirstItemAndSparseKeys(): void
    {
        $parser = new CliParser();
        $argv = [
            1 => '.',
            4 => '--min-lines',
            8 => '5',
            12 => '--',
            19 => '-h',
        ];

        $result = $parser->parse($argv, 'h', ['min-lines=']);

        self::assertSame([['--min-lines', '5']], $result[0]);
        self::assertSame(['.', '-h'], $result[1]);
    }

    public function testResolvesUnambiguousPrefixAndExactMatchPriority(): void
    {
        $parser = new CliParser();
        $argv = ['phpcpd', '--verb', '--help', 'src'];

        $result = $parser->parse($argv, '', ['verbose', 'help', 'help-extra']);

        self::assertSame(
            [
                ['--verbose', null],
                ['--help', null],
            ],
            $result[0]
        );
        self::assertSame(['src'], $result[1]);
    }

    public function testDoubleDashStopsOptionParsing(): void
    {
        $parser = new CliParser();
        $argv = ['phpcpd', '--fuzzy', '', '-', '--', '--not-an-option', '-h', 'dir'];

        $result = $parser->parse($argv, 'h', ['fuzzy']);

        self::assertSame([['--fuzzy', null]], $result[0]);
        self::assertSame(['-', '--not-an-option', '-h', 'dir'], $result[1]);
    }

    public function testLongOptionsTreatedAsPositionalWhenLongSpecsNull(): void
    {
        $parser = new CliParser();
        $argv = ['phpcpd', '--raw-token', '-h', '--', '-v'];

        $result = $parser->parse($argv, 'hv', null);

        self::assertSame([['h', null]], $result[0]);
        self::assertSame(['--raw-token', '-v'], $result[1]);
    }

    /**
     * @param list<string> $argv
     * @param list<string> $longOptions
     */
    #[DataProvider('invalidOptionProvider')]
    public function testInvalidOptionsThrowExpectedExceptionMessage(
        array $argv,
        string $shortOptions,
        array $longOptions,
        string $expectedMessage
    ): void {
        $parser = new CliParser();

        try {
            $parser->parse($argv, $shortOptions, $longOptions);
            self::fail('Expected CliParserException was not thrown.');
        } catch (CliParserException $exception) {
            self::assertSame($expectedMessage, $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: list<string>, 1: string, 2: list<string>, 3: string}>
     */
    public static function invalidOptionProvider(): array
    {
        return [
            'unknown short option' => [
                ['phpcpd', '-z'],
                'hv',
                [],
                'Unknown option "-z"',
            ],
            'unknown multibyte utf8 short option' => [
                ['phpcpd', '-в'],
                'hv',
                [],
                'Unknown option "-в"',
            ],
            'colon passed as short option' => [
                ['phpcpd', '-:'],
                'hv:',
                [],
                'Unknown option "-:"',
            ],
            'missing short option argument' => [
                ['phpcpd', '-o'],
                'o:',
                [],
                'Required argument for option "-o" is missing',
            ],
            'ambiguous long option' => [
                ['phpcpd', '--min-=5'],
                '',
                ['min-tokens=', 'min-lines='],
                'Option "--min-" is ambiguous. Similar options are: --min-lines, --min-tokens',
            ],
            'unexpected long option argument' => [
                ['phpcpd', '--fuzzy=true'],
                '',
                ['fuzzy'],
                'Option "--fuzzy" does not allow an argument',
            ],
            'unexpected empty long option argument' => [
                ['phpcpd', '--fuzzy='],
                '',
                ['fuzzy'],
                'Option "--fuzzy" does not allow an argument',
            ],
            'missing long option argument' => [
                ['phpcpd', '--min-lines'],
                '',
                ['min-lines='],
                'Required argument for option "--min-lines" is missing',
            ],
            'missing long option argument with trailing equals' => [
                ['phpcpd', '--min-lines='],
                '',
                ['min-lines='],
                'Required argument for option "--min-lines" is missing',
            ],
            'unknown long option with suggestions' => [
                ['phpcpd', '--fuzzi'],
                '',
                ['fuzzy', 'verbose', 'quiet'],
                'Unknown option "--fuzzi". Most similar options are --fuzzy, --quiet, --verbose',
            ],
            'unknown long option with numeric specs' => [
                ['phpcpd', '--999'],
                '',
                ['0', '123='],
                'Unknown option "--999". Most similar options are --0, --123',
            ],
            'unknown long option with empty long specs' => [
                ['phpcpd', '--unknown'],
                'h',
                [],
                'Unknown option "--unknown"',
            ],
            'triple dash option' => [
                ['phpcpd', '---fuzzy'],
                '',
                ['fuzzy'],
                'Unknown option "---fuzzy". Most similar options are --fuzzy',
            ],
            'empty long option name with equals' => [
                ['phpcpd', '--=value'],
                '',
                ['fuzzy'],
                'Unknown option "--". Most similar options are --fuzzy',
            ],
        ];
    }
}
