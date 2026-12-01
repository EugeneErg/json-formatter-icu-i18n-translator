<?php

declare(strict_types=1);

namespace EugeneErg\JsonFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\FormatterInterface;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\JsonFormatterIcuI18nTranslator\Exceptions\JsonFormatException;
use JsonException;
use stdClass;

use function is_array;
use function is_string;
use function strlen;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * JSON translation files, nested or flat, one language per file:
 *
 *     {"cart": {"title": "Cart", "items": "{count, plural, one {# item} other {# items}}"}}
 *     {"cart.title": "Cart"}                  (FormatJS, i18next: keys are kept as written)
 *     ["Mon", "Tue"]                          (an array inside the file stays an array)
 *
 * The messages are ICU by default; another MessageSyntaxInterface (Laravel's ":name" and
 * "a|b") reads and writes them in its own syntax. Keys keep their order; a dot in a key
 * is not split, so flat files stay flat.
 */
final readonly class JsonFormatter implements FormatterInterface
{
    /**
     * @param MessageSyntaxInterface $syntax how the messages are written
     * @param int<1, 8> $indent spaces per level; JavaScript projects often use 2
     */
    public function __construct(
        private MessageSyntaxInterface $syntax = new IcuSyntax(),
        private int $indent = 4,
    ) {
    }

    public function languages(): FileLanguages
    {
        return FileLanguages::One;
    }

    public function parse(string $content, string $locale): TranslationFile
    {
        try {
            $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonFormatException('Invalid JSON: ' . $exception->getMessage(), previous: $exception);
        }

        if (!is_array($data)) {
            throw new JsonFormatException('A translation file is a JSON object.');
        }

        return TranslationFile::single($locale, $this->container($data, '', $locale));
    }

    public function format(TranslationFile $file): string
    {
        $json = json_encode(
            (object) $this->data($file->first(), $file->firstLocale()),
            JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR,
        );

        if ($this->indent !== 4) {
            // JSON strings hold no raw new lines, so every leading run of spaces is indentation
            $json = (string) preg_replace_callback(
                '/^( +)/m',
                fn (array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 4) * $this->indent),
                $json,
            );
        }

        return $json . "\n";
    }

    /**
     * @param array<mixed> $data
     */
    private function container(array $data, string $path, string $locale): FilePathContainer
    {
        $children = [];

        foreach ($data as $key => $value) {
            $key = (string) $key;
            $children[$key] = match (true) {
                is_string($value) => $this->message($value, $path . $key, $locale),
                is_array($value) => $this->container($value, $path . $key . '.', $locale),
                default => throw new JsonFormatException("\"{$path}{$key}\": a value is a message (string) or a group, not " . get_debug_type($value) . '.'),
            };
        }

        return new FilePathContainer($children);
    }

    private function message(string $text, string $key, string $locale): Message
    {
        try {
            return new Message($this->syntax->toIcu($text, $locale));
        } catch (TranslatorExceptionInterface $exception) {
            throw new JsonFormatException("\"{$key}\": {$exception->getMessage()}", previous: $exception);
        }
    }

    /**
     * @return array<array-key, mixed>|stdClass a list stays a JSON array, anything else is an object
     */
    private function data(FilePathContainer $container, string $locale): array|stdClass
    {
        $data = array_map(
            fn (FilePathContainer|Message $child): array|stdClass|string => $child instanceof FilePathContainer
                ? $this->data($child, $locale)
                : $this->syntax->fromIcu($child->types, $locale),
            $container->children,
        );

        return $data !== [] && array_is_list($data) ? $data : (object) $data;
    }
}
