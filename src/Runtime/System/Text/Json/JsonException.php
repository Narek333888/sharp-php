<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text\Json;

use SharpPhp\Runtime\System\Exception;

/**
 * System.Text.Json.JsonException: text that is not valid JSON, or a value that cannot be written as JSON (a cycle).
 */
class JsonException extends Exception
{
    protected const ?string DEFAULT_MESSAGE = "Exception of type 'System.Text.Json.JsonException' was thrown.";
}
