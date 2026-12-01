<?php

declare(strict_types=1);

namespace EugeneErg\JsonFormatterIcuI18nTranslator\Exceptions;

use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use RuntimeException;

/**
 * Not a translation file: invalid JSON, or a value that is neither a message nor a group.
 */
final class JsonFormatException extends RuntimeException implements TranslatorExceptionInterface
{
}
