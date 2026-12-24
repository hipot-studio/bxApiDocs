<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action\Repository;

use Bitrix\Main\UserTable;

class UserRepository
{
	public function getFirstRegister()
	{
		$data = UserTable::query()
			->setSelect([
				'DATE_REGISTER',
			])
			->setOrder(['DATE_REGISTER'])
			->setLimit(1)
			->fetch()
		;

		if (empty($data['DATE_REGISTER']))
		{
			return null;
		}

		return $data['DATE_REGISTER'];
	}
}
