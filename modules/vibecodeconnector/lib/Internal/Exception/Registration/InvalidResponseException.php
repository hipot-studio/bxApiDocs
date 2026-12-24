<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Registration;

use Bitrix\Main\Localization\Loc;
use Bitrix\Vibecodeconnector\Internal\Exception\RegistrationFailedException;

final class InvalidResponseException extends RegistrationFailedException
{
	public function __construct()
	{
		parent::__construct((string)Loc::getMessage('VIBECODECONNECTOR_REGISTRATION_ERROR_INVALID_RESPONSE'));
	}

	public function getErrorCode(): string
	{
		return 'INVALID_RESPONSE';
	}
}
