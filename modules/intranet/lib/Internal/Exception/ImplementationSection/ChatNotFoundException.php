<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\Localization\Loc;

final class ChatNotFoundException extends ImplementationSectionException
{
	public const ERROR_CODE = 'CHAT_NOT_FOUND';

	public function getLocalizedMessage(): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_ERROR_CHAT_NOT_FOUND') ?? 'Implementation chat was not found.';
	}
}
