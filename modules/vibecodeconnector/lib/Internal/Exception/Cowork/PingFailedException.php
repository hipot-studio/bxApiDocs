<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Cowork;

use Bitrix\Main\Localization\Loc;

final class PingFailedException extends CoworkException
{
	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct(
			(string)Loc::getMessage('VIBECODECONNECTOR_COWORK_CONNECT_ERROR_PING_FAILED'),
			previous: $previous,
		);
	}

	public function getErrorCode(): string
	{
		return 'PING_FAILED';
	}
}
