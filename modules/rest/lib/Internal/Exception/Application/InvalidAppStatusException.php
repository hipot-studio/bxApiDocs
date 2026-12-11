<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Exception\Application;

use Bitrix\Main\SystemException;
use Bitrix\Rest\Internal\Exception\ExceptionInterface;

final class InvalidAppStatusException extends SystemException implements ExceptionInterface
{
	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct('Invalid application status for quota access.', previous: $previous);
	}
}
