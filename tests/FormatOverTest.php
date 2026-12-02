<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\JsonFormatterIcuI18nTranslator\Exceptions\JsonFormatException;
use EugeneErg\JsonFormatterIcuI18nTranslator\JsonFormatter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_array;
use function is_string;

/**
 * formatOver(): the texts go into the file as it is: its order, shape and indentation stay.
 *
 * @internal
 */
final class FormatOverTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $messages ICU strings and nested arrays
     */
    private static function tree(array $messages): FilePathContainer
    {
        return new FilePathContainer(array_map(
            static fn (mixed $value): FilePathContainer|Message => is_array($value)
                ? self::tree($value)
                : new Message((new Parser())->parse(is_string($value) ? $value : '')),
            $messages,
        ));
    }

    /**
     * @param array<array-key, mixed> $messages
     */
    private static function over(string $base, array $messages, JsonFormatter $formatter = new JsonFormatter()): string
    {
        return $formatter->formatOver(TranslationFile::single('ru', self::tree($messages)), $base);
    }

    #[Test]
    public function orderShapeAndIndentationStay(): void
    {
        $base = "{\n  \"z\": \"Старое\",\n  \"a.b\": \"Flat\",\n  \"days\": [\"Пн\"],\n  \"old\": \"x\",\n  \"1\": \"One\"\n}";

        $this->assertSame(
            "{\n  \"z\": \"Новое\",\n  \"a.b\": \"Flat\",\n  \"days\": [\n    \"Пн\",\n    \"Вт\"\n  ],\n  \"1\": \"One\",\n  \"new\": {\n    \"x\": \"X\"\n  }\n}",
            self::over($base, ['new' => ['x' => 'X'], '1' => 'One', 'a.b' => 'Flat', 'z' => 'Новое', 'days' => ['Пн', 'Вт']]),
        );
    }

    #[Test]
    public function tabsAndTheLastNewLineStay(): void
    {
        $this->assertSame(
            "{\n\t\"a\": {\n\t\t\"b\": \"B\"\n\t}\n}\n",
            self::over("{\n\t\"a\": {\n\t\t\"b\": \"old\"\n\t}\n}\n", ['a' => ['b' => 'B']]),
        );
    }

    #[Test]
    public function aFileOnOneLineGetsTheFormattersIndentation(): void
    {
        $this->assertSame("{\n  \"a\": \"A\"\n}", self::over('{"a":"x"}', ['a' => 'A'], new JsonFormatter(indent: 2)));
    }

    #[Test]
    public function anObjectWithNumericKeysStaysAnObject(): void
    {
        $this->assertSame("{\n    \"0\": \"A\",\n    \"1\": \"B\"\n}", self::over('{"0": "a", "1": "b"}', ['A', 'B']));
    }

    #[Test]
    public function aGroupAndAMessageReplaceEachOther(): void
    {
        $this->assertSame(
            "{\n    \"a\": {\n        \"x\": \"X\"\n    },\n    \"b\": \"B\",\n    \"e\": {}\n}",
            self::over('{"a": "A", "b": {"c": "C"}, "e": {}}', ['a' => ['x' => 'X'], 'b' => 'B', 'e' => []]),
        );
    }

    #[Test]
    public function aFileThatIsNotATranslationFileIsRefused(): void
    {
        $this->expectException(JsonFormatException::class);
        $this->expectExceptionMessage('is a JSON object');

        self::over('"text"', ['a' => 'A']);
    }

    #[Test]
    public function invalidJsonIsRefused(): void
    {
        $this->expectException(JsonFormatException::class);
        $this->expectExceptionMessage('Invalid JSON');

        self::over('{', ['a' => 'A']);
    }

    #[Test]
    public function whatCannotBeReadBackAsMeantIsNotWritten(): void
    {
        $lossy = new class() implements MessageSyntaxInterface {
            public function toIcu(string $message, string $locale): Types
            {
                return (new IcuSyntax())->toIcu(strtolower($message), $locale);
            }

            public function fromIcu(Types $message, string $locale): string
            {
                return (new IcuSyntax())->fromIcu($message, $locale);
            }
        };

        $this->expectException(JsonFormatException::class);
        $this->expectExceptionMessage('could not be written over safely');

        self::over('{"a": "x"}', ['a' => 'NEW'], new JsonFormatter($lossy));
    }
}
