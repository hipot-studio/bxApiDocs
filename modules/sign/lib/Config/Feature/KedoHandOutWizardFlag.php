<?php

namespace Bitrix\Sign\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class KedoHandOutWizardFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
