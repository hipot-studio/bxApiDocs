<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\Localization\Loc;

final class SectionUnavailableException extends ImplementationSectionException
{
	public const ERROR_CODE = 'SECTION_DISABLED';

	public function getLocalizedMessage(): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_ERROR_SECTION_DISABLED')
			?? 'Implementation section is unavailable.';
	}
}
