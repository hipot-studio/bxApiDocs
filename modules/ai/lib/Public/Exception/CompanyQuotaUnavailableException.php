<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Exception;

final class CompanyQuotaUnavailableException extends \RuntimeException
{
	public const ERROR_CODE = 'UNAVAILABLE';

	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct(self::ERROR_CODE, 0, $previous);
	}
}
