<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\Localization\Loc;

final class ChatUpdateFailedException extends ImplementationSectionException
{
	public const ERROR_CODE = 'CHAT_UPDATE_FAILED';

	public function getLocalizedMessage(): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_ERROR_CHAT_UPDATE_FAILED') ?? 'Implementation chat was not updated.';
	}
}
