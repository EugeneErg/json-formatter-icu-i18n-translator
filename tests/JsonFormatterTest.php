<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\JsonFormatterIcuI18nTranslator\Exceptions\JsonFormatException;
use EugeneErg\JsonFormatterIcuI18nTranslator\JsonFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class JsonFormatterTest extends TestCase
{
    private const NESTED = <<<'JSON'
        {
            "cart": {
                "title": "Don't forget",
                "items": "{count, plural, one {# item} other {# items}}",
                "empty": {}
            },
            "days": [
                "Mon",
                "Tue"
            ],
            "link": "https://example.com/a/b",
            "emoji": "Привет 👋"
        }

        JSON;

    #[Test]
    public function nestedGroupsBecomeContainers(): void
    {
        $file = (new JsonFormatter())->parse(self::NESTED);

        $this->assertEquals(new FilePathContainer([
            'cart' => new FilePathContainer([
                'title' => "Don't forget",
                'items' => '{count, plural, one {# item} other {# items}}',
                'empty' => new FilePathContainer(),
            ]),
            'days' => new FilePathContainer(['Mon', 'Tue']),
            'link' => 'https://example.com/a/b',
            'emoji' => 'Привет 👋',
        ]), $file);
    }

    #[Test]
    public function aFileIsWrittenBackAsItWas(): void
    {
        $formatter = new JsonFormatter();

        $this->assertSame(self::NESTED, $formatter->format($formatter->parse(self::NESTED)));
    }

    #[Test]
    public function flatKeysStayFlat(): void
    {
        $json = "{\n  \"app.title\": \"Hi\",\n  \"app.menu.open\": \"Open\"\n}\n";
        $formatter = new JsonFormatter(indent: 2);

        $this->assertSame(['app.title' => 'Hi', 'app.menu.open' => 'Open'], $formatter->parse($json)->children);
        $this->assertSame($json, $formatter->format($formatter->parse($json)));
    }

    #[Test]
    public function translatedMessagesAreWrittenAsIcu(): void
    {
        $plural = (new Parser())->parse('{n, plural, one {# fichier} other {# fichiers}}');

        $this->assertSame(
            "{\n    \"files\": \"{n, plural, one {# fichier} other {# fichiers}}\"\n}\n",
            (new JsonFormatter())->format(new FilePathContainer(['files' => $plural])),
        );
    }

    #[Test]
    public function anEmptyFileIsAnEmptyObject(): void
    {
        $this->assertSame("{}\n", (new JsonFormatter())->format(new FilePathContainer()));
        $this->assertEquals(new FilePathContainer(), (new JsonFormatter())->parse('{}'));
    }

    #[DataProvider('provideOtherJsonIsRefusedCases')]
    #[Test]
    public function otherJsonIsRefused(string $json): void
    {
        $this->expectException(JsonFormatException::class);

        (new JsonFormatter())->parse($json);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherJsonIsRefusedCases(): iterable
    {
        yield 'invalid' => ['{"a": '];

        yield 'scalar' => ['"text"'];

        yield 'number value' => ['{"a": {"b": 1}}'];

        yield 'null value' => ['{"a": null}'];

        yield 'boolean value' => ['{"a": true}'];
    }

    #[Test]
    public function theErrorNamesTheKey(): void
    {
        $this->expectExceptionMessage('"a.b": a value is a message (string) or a group, not int.');

        (new JsonFormatter())->parse('{"a": {"b": 1}}');
    }
}
