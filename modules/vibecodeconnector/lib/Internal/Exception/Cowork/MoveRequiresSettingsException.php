<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Cowork;

use Bitrix\Main\Localization\Loc;

final class MoveRequiresSettingsException extends CoworkException
{
	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct(
			(string)Loc::getMessage('VIBECODECONNECTOR_COWORK_CONNECT_ERROR_MOVE_REQUIRES_SETTINGS'),
			previous: $previous,
		);
	}

	public function getErrorCode(): string
	{
		return 'MOVE_REQUIRES_SETTINGS';
	}
}
