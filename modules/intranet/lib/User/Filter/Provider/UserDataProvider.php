<?php

namespace Bitrix\Intranet\User\Filter\Provider;

use Bitrix\Intranet\User\Filter\IntranetUserSettings;
use Bitrix\Main\Filter;

class UserDataProvider extends Filter\UserDataProvider
{
	public function prepareFields(): array
	{
		$fields = parent::prepareFields();
		if (!$this->getSettings()->isFilterAvailable(IntranetUserSettings::FIRED_FIELD))
		{
			unset($fields[IntranetUserSettings::FIRED_FIELD]);
		}

		return $fields;
	}
}
