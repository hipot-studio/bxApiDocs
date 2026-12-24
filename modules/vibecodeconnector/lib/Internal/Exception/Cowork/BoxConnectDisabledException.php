<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Cowork;

use Bitrix\Main\Localization\Loc;

final class BoxConnectDisabledException extends CoworkException
{
	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct(
			(string)Loc::getMessage('VIBECODECONNECTOR_COWORK_CONNECT_ERROR_BOX_CONNECT_DISABLED'),
			previous: $previous,
		);
	}

	public function getErrorCode(): string
	{
		return 'BOX_CONNECT_DISABLED';
	}
}
