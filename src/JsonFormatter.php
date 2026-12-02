<?php

declare(strict_types=1);

namespace EugeneErg\JsonFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\MergingFormatterInterface;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\JsonFormatterIcuI18nTranslator\Exceptions\JsonFormatException;
use JsonException;
use stdClass;

use function array_is_list;
use function array_key_exists;
use function get_object_vars;
use function is_array;
use function is_string;
use function ksort;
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
 *
 * formatOver() writes the texts into a file as it is: its keys keep their order, missing
 * ones are added at the end of their object, ones the source lacks are removed, and the
 * file keeps its indentation (spaces or tabs) and its last new line.
 */
final readonly class JsonFormatter implements MergingFormatterInterface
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

    /**
     * @param array<mixed>|stdClass $data
     * @param string $indent one level: spaces or a tab
     */
    private static function encode(array|stdClass $data, string $indent): string
    {
        $json = json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);

        return $indent === '    ' ? $json : (string) preg_replace_callback(
            '/^( +)/m',
            static fn (array $match): string => str_repeat($indent, intdiv(strlen($match[1]), 4)),
            $json,
        );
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
        return self::encode((object) $this->data($file->first(), $file->firstLocale()), str_repeat(' ', $this->indent)) . "\n";
    }

    public function formatOver(TranslationFile $file, string $base): string
    {
        try {
            $current = json_decode($base, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new JsonFormatException('Invalid JSON: ' . $exception->getMessage(), previous: $exception);
        }

        if (!is_array($current) && !$current instanceof stdClass) {
            throw new JsonFormatException('A translation file is a JSON object.');
        }

        // JSON strings hold no raw new lines: the first indented line shows the file's indentation
        $indent = preg_match('/^([ \\t]+)\\S/m', $base, $match) === 1 ? $match[1] : str_repeat(' ', $this->indent);

        $locale = $file->firstLocale();
        $result = self::encode($this->merged($current, $file->first(), $locale), $indent) . (str_ends_with($base, "\n") ? "\n" : '');

        // read back: what is written is what was meant, or nothing is
        if ($this->texts($this->parse($result, $locale)->first(), $locale) !== $this->texts($file->first(), $locale)) {
            throw new JsonFormatException('The file could not be written over safely; write it anew with format().');
        }

        return $result;
    }

    /**
     * Every message as the file writes it, by its path.
     *
     * @return array<array-key, string>
     */
    private function texts(FilePathContainer $tree, string $locale, string $path = ''): array
    {
        $texts = [];

        foreach ($tree->children as $key => $child) {
            if ($child instanceof Message) {
                $texts[$path . $key] = $this->syntax->fromIcu($child->types, $locale);
            } elseif ($child->children === []) {
                $texts[$path . $key . "\0"] = '[]'; // an empty group is still there
            } else {
                foreach ($this->texts($child, $locale, $path . $key . "\0") as $name => $text) {
                    $texts[$name] = $text;
                }
            }
        }

        ksort($texts);

        return $texts;
    }

    /**
     * $tree in the shape of $current: its keys in their order, new ones after them, an object
     * stays an object and an array an array.
     *
     * @param array<mixed>|stdClass $current
     *
     * @return array<array-key, mixed>|stdClass
     */
    private function merged(array|stdClass $current, FilePathContainer $tree, string $locale): array|stdClass
    {
        $data = [];

        foreach (is_array($current) ? $current : get_object_vars($current) as $key => $value) {
            $child = $tree->children[$key] ?? null;

            if ($child !== null) {
                $data[$key] = $child instanceof Message
                    ? $this->syntax->fromIcu($child->types, $locale)
                    : ($value instanceof stdClass || is_array($value) ? $this->merged($value, $child, $locale) : $this->data($child, $locale));
            }
        }

        foreach ($tree->children as $key => $child) {
            if (!array_key_exists($key, $data)) {
                $data[$key] = $child instanceof Message ? $this->syntax->fromIcu($child->types, $locale) : $this->data($child, $locale);
            }
        }

        return is_array($current) && array_is_list($data) ? $data : (object) $data;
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
