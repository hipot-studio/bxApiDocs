<?php

namespace Bitrix\BIConnector\Access\Rls;

/**
 * Failure of building a row condition; the code is one of RlsAccess::ERROR_*.
 */
final class RlsException extends \RuntimeException
{
	public function __construct(private readonly string $errorCode, ?\Throwable $previous = null)
	{
		parent::__construct($errorCode, 0, $previous);
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}
}
