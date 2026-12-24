<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action\Service;

use Bitrix\Main\SystemException;

class UserService extends BaseService
{
	protected string $userName;

	public function getUserName(): string
	{
		if (empty($this->userName))
		{
			$user = $this->currentUser();
			$this->userName = \CUser::formatName(
				\CSite::GetNameFormat(),
				[
					'NAME' => $user->GetFirstName() ?? '',
					'LAST_NAME' => $user->GetLastName() ?? '',
					'SECOND_NAME' => $user->GetSecondName() ?? '',
					'EMAIL' => $user->GetEmail() ?? '',
					'ID' => $user->GetID() ?? '',
					'LOGIN' => $user->GetLogin() ?? '',
				],
				true,
				false
			);
		}

		return $this->userName;
	}

	public function getFirstName(): string
	{
		try
		{
			$name = $this->currentUser()->GetFirstName();
		}
		catch (SystemException)
		{
			return '';
		}

		if (empty($name) || !is_string($name))
		{
			return '';
		}

		return $name;
	}
}
