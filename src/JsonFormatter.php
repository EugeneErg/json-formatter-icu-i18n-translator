<?php

declare(strict_types=1);

namespace EugeneErg\JsonFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\FormatterInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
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
 * JSON translation files with ICU messages as values, nested or flat:
 *
 *     {"cart": {"title": "Cart", "items": "{count, plural, one {# item} other {# items}}"}}
 *     {"cart.title": "Cart"}                  (FormatJS, i18next-icu: keys are kept as written)
 *     ["Mon", "Tue"]                          (an array inside the file stays an array)
 *
 * Keys keep their order; a dot in a key is not split, so flat files stay flat.
 */
final readonly class JsonFormatter implements FormatterInterface
{
    /**
     * @param int<1, 8> $indent spaces per level; JavaScript projects often use 2
     */
    public function __construct(private int $indent = 4)
    {
    }

    /**
     * @param array<mixed> $data
     */
    private static function container(array $data, string $path): FilePathContainer
    {
        $children = [];

        foreach ($data as $key => $value) {
            $key = (string) $key;
            $children[$key] = match (true) {
                is_string($value) => $value,
                is_array($value) => self::container($value, $path . $key . '.'),
                default => throw new JsonFormatException("\"{$path}{$key}\": a value is a message (string) or a group, not " . get_debug_type($value) . '.'),
            };
        }

        return new FilePathContainer($children);
    }

    /**
     * @return array<array-key, mixed>|stdClass a list stays a JSON array, anything else is an object
     */
    private static function data(FilePathContainer $container): array|stdClass
    {
        $data = array_map(
            static fn (FilePathContainer|string|Types $child): array|stdClass|string => $child instanceof FilePathContainer ? self::data($child) : (string) $child,
            $container->children,
        );

        return $data !== [] && array_is_list($data) ? $data : (object) $data;
    }

    public function parse(string $content): FilePathContainer
    {
        try {
            $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonFormatException('Invalid JSON: ' . $exception->getMessage(), previous: $exception);
        }

        if (!is_array($data)) {
            throw new JsonFormatException('A translation file is a JSON object.');
        }

        return self::container($data, '');
    }

    public function format(FilePathContainer $file): string
    {
        $json = json_encode(
            (object) self::data($file),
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
}
