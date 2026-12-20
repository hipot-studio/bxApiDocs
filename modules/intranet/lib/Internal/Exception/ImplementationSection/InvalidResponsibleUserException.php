<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\Localization\Loc;

final class InvalidResponsibleUserException extends ImplementationSectionException
{
	public const ERROR_CODE = 'INVALID_RESPONSIBLE_USER';

	public function getLocalizedMessage(): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_ERROR_INVALID_RESPONSIBLE_USER') ?? 'Responsible user is not eligible.';
	}
}
