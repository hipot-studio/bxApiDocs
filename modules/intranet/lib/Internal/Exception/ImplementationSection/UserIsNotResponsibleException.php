<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\Localization\Loc;

final class UserIsNotResponsibleException extends ImplementationSectionException
{
	public const ERROR_CODE = 'USER_IS_NOT_RESPONSIBLE';

	public function getLocalizedMessage(): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_ERROR_USER_IS_NOT_RESPONSIBLE') ?? 'User is not responsible for section.';
	}
}
