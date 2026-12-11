<?php

namespace Bitrix\Crm\Feature\Category;

use Bitrix\Main\Localization\Loc;

final class SystemField extends BaseCategory
{
	public function getName(): string
	{
		return Loc::getMessage('FEATURE_CATEGORY_SYSTEM_FIELD_NAME') ?? $this->getId();
	}

	public function getSort(): int
	{
		return 400;
	}
}
