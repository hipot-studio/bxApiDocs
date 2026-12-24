<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Cowork;

use Bitrix\Main\Localization\Loc;

final class ConnectInProgressException extends CoworkException
{
	public function __construct()
	{
		parent::__construct((string)Loc::getMessage('VIBECODECONNECTOR_COWORK_CONNECT_ERROR_CONNECT_IN_PROGRESS'));
	}

	public function getErrorCode(): string
	{
		return 'CONNECT_IN_PROGRESS';
	}
}
