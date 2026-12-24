<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action\Service;

use Bitrix\Main\SystemException;
use CUser;

abstract class BaseService
{
	protected CUser $user;

	/**
	 * @throws SystemException
	 */
	public function currentUser(): CUser
	{
		if (!empty($this->user))
		{
			return $this->user;
		}

		if (!($GLOBALS['USER'] instanceof CUser))
		{
			throw new SystemException();
		}

		$this->user = $GLOBALS['USER'];

		return $this->user;
	}
}
