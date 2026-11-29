<?php

namespace Bitrix\Sign\Service\B2e\LegalInfo;

use Bitrix\Sign\Config\LegalInfo;
use Bitrix\Sign\Item\B2e\LegalInfo\LegalValueCheckResult;
use Bitrix\Sign\Type\B2e\LegalInfo\FieldErrorCode;

class LegacyUserFieldAdapter
{
	public function check(int $userId, array $values): LegalValueCheckResult
	{
		global $USER_FIELD_MANAGER, $APPLICATION;

		try
		{
			if ($USER_FIELD_MANAGER->CheckFields(LegalInfo::USER_FIELD_ENTITY_ID, $userId, $values))
			{
				return new LegalValueCheckResult($values, []);
			}

			$exception = $APPLICATION->GetException();
			$refusedFieldCodes = [];
			if ($exception instanceof \CAdminException)
			{
				foreach ($exception->GetMessages() as $message)
				{
					$refusedFieldCodes[] = (string)($message['id'] ?? '');
				}
			}
		}
		finally
		{
			$this->resetException();
		}

		$fieldCodes = array_keys($values);
		$namedFieldCodes = array_intersect($fieldCodes, $refusedFieldCodes);
		$errors = [];
		foreach ($namedFieldCodes === [] ? $fieldCodes : $namedFieldCodes as $fieldCode)
		{
			$errors[$fieldCode] = FieldErrorCode::INVALID_VALUE;
		}

		return new LegalValueCheckResult([], $errors);
	}

	public function update(int $userId, array $values): bool
	{
		global $USER_FIELD_MANAGER;

		try
		{
			return (bool)$USER_FIELD_MANAGER->Update(LegalInfo::USER_FIELD_ENTITY_ID, $userId, $values);
		}
		finally
		{
			$this->resetException();
		}
	}

	public function resetException(): void
	{
		global $APPLICATION;

		$APPLICATION->ResetException();
	}
}
