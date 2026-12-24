<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Request\Service\Authentication;

use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;

/**
 * The single failure of the box validator: unknown, revoked, expired token and a no longer
 * admitted owner are one and the same answer. Transport adapters turn it into 401 (or 10401),
 * never into a more specific code.
 *
 * Extends the exception the cloud filter already catches, so both branches map identically there.
 */
class NotAuthenticatedException extends InvalidArgumentException
{
}
