<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Registration;

use Bitrix\Main\Localization\Loc;
use Bitrix\Vibecodeconnector\Internal\Exception\RegistrationFailedException;

final class DemoLicenceException extends RegistrationFailedException
{
	public function __construct()
	{
		parent::__construct((string)Loc::getMessage('VIBECODECONNECTOR_REGISTRATION_ERROR_DEMO_LICENCE'));
	}

	public function getErrorCode(): string
	{
		return 'BOX_DEMO_LICENCE';
	}
}
