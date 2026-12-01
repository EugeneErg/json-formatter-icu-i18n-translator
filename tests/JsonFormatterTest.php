<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\Syntax\TextSyntax;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslator;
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
                "title": "Don't forget, {name}",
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

    /**
     * @return array<array-key, mixed>
     */
    private static function strings(FilePathContainer $tree): array
    {
        return array_map(
            static fn (FilePathContainer|Message $child): array|string => $child instanceof FilePathContainer ? self::strings($child) : (string) $child->types,
            $tree->children,
        );
    }

    #[Test]
    public function aFileHoldsOneLanguage(): void
    {
        $this->assertSame(FileLanguages::One, (new JsonFormatter())->languages());
    }

    #[Test]
    public function messagesAreIcu(): void
    {
        $file = (new JsonFormatter())->parse(self::NESTED, 'en');

        $this->assertSame('en', $file->sourceLocale);
        $this->assertSame([
            'cart' => [
                'title' => "Don't forget, {name}",
                'items' => '{count, plural, one {# item} other {# items}}',
                'empty' => [],
            ],
            'days' => ['Mon', 'Tue'],
            'link' => 'https://example.com/a/b',
            'emoji' => 'Привет 👋',
        ], self::strings($file->first()));
    }

    #[Test]
    public function aFileIsWrittenBackAsItWas(): void
    {
        $formatter = new JsonFormatter();

        $this->assertSame(self::NESTED, $formatter->format($formatter->parse(self::NESTED, 'en')));
    }

    #[Test]
    public function theWholePathKeepsPlaceholdersAndPlurals(): void
    {
        $memory = new InMemoryTranslator(['json' => new JsonFormatter()], ['Hello, ' => 'Привет, ', ' item' => ' товар', ' items' => ' товаров']);
        $memory->translator->addFile('json', 'm', '{"hi": "Hello, {name}", "n": "{count, plural, one {# item} other {# items}}"}', 'en');

        $this->assertSame(
            "{\n    \"hi\": \"Привет, {name}\",\n    \"n\": \"{count, plural, one {# товар} other {# товаров}}\"\n}\n",
            $memory->translator->getFile('json', 'm', 'ru'),
        );
    }

    #[Test]
    public function translationsAreImportedByKey(): void
    {
        $memory = new InMemoryTranslator(['json' => new JsonFormatter()]);
        $memory->translator->addFile('json', 'm', '{"hi": "Hello, {name}"}', 'en');

        $result = $memory->translator->importTranslations('json', 'm', '{"hi": "Привет, {name}"}', 'ru');

        $this->assertSame(['hi'], $result->imported);
        $this->assertSame("{\n    \"hi\": \"Привет, {name}\"\n}\n", $memory->translator->getFile('json', 'm', 'ru'));
        $this->assertSame([], $memory->machine->requests);
    }

    #[Test]
    public function plainTextFilesTakeBracesAsText(): void
    {
        $formatter = new JsonFormatter(new TextSyntax());
        $json = "{\n    \"a\": \"Use {braces} and it's fine\"\n}\n";

        $this->assertSame($json, $formatter->format($formatter->parse($json, 'en')));
    }

    #[Test]
    public function flatKeysStayFlat(): void
    {
        $json = "{\n  \"app.title\": \"Hi\",\n  \"app.menu.open\": \"Open\"\n}\n";
        $formatter = new JsonFormatter(indent: 2);

        $this->assertSame(['app.title', 'app.menu.open'], array_keys($formatter->parse($json, 'en')->first()->children));
        $this->assertSame($json, $formatter->format($formatter->parse($json, 'en')));
    }

    #[Test]
    public function anEmptyFileIsAnEmptyObject(): void
    {
        $this->assertSame("{}\n", (new JsonFormatter())->format(TranslationFile::single('en', new FilePathContainer())));
        $this->assertEquals(new FilePathContainer(), (new JsonFormatter())->parse('{}', 'en')->first());
    }

    #[DataProvider('provideOtherJsonIsRefusedCases')]
    #[Test]
    public function otherJsonIsRefused(string $json, string $message): void
    {
        $this->expectException(JsonFormatException::class);
        $this->expectExceptionMessage($message);

        (new JsonFormatter())->parse($json, 'en');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideOtherJsonIsRefusedCases(): iterable
    {
        yield 'invalid' => ['{"a": ', 'Invalid JSON'];

        yield 'scalar' => ['"text"', 'a JSON object'];

        yield 'number value' => ['{"a": {"b": 1}}', '"a.b": a value is a message (string) or a group, not int.'];

        yield 'null value' => ['{"a": null}', 'not null'];

        yield 'boolean value' => ['{"a": true}', 'not bool'];

        yield 'invalid ICU' => ['{"a": {"b": "{count, plural"}}', '"a.b": '];
    }
}
