<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Exception\ImplementationSection;

use Bitrix\Main\Localization\Loc;

final class StepNotFoundException extends ImplementationSectionException
{
	public const ERROR_CODE = 'STEP_NOT_FOUND';

	public function getLocalizedMessage(): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_ERROR_STEP_NOT_FOUND') ?? 'Implementation step was not found.';
	}
}
