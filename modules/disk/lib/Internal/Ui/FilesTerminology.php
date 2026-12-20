<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Ui;

use Bitrix\Disk\Public\Features\FilesTerminologyFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Localization\Loc;

final class FilesTerminology
{
	public static function getMessage(string $code): ?string
	{
		return (Feature::isEnabled(FilesTerminologyFlag::class) ? Loc::getMessage($code . '_FILES') : null)
			?? Loc::getMessage($code)
		;
	}
}
