<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Access\Preset;

use Bitrix\Main\Error;
use Bitrix\Main\SystemException;
use Bitrix\Rest\Internal\Access\User\Model\RestUserModel;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;
use Bitrix\Rest\Preset\Data\Element;

class IntegrationAccessGuard
{
	public function ensurePresetAvailable(string $elementCode): array
	{
		$presetData = Element::get($elementCode);
		if (empty($presetData))
		{
			throw new IntegrationRefusalException(new IntegrationError(IntegrationError::PRESET_NOT_AVAILABLE));
		}

		return $presetData;
	}

	public function ensureCanSave(int $userId, array $presetData, ?int $ownerId, bool $isApplicationPersonal): void
	{
		$presetData['OPTIONS']['IS_APPLICATION_PERSONAL'] = $isApplicationPersonal
			? Element::VALUE_YES
			: Element::VALUE_NO
		;

		$accessChecker = new PresetAccessChecker(RestUserModel::createFromId($userId));
		try
		{
			if ($ownerId === null)
			{
				$accessChecker->ensureCanCreateOwn($presetData);
			}
			elseif ($ownerId === $userId)
			{
				$accessChecker->ensureCanEditOwn($presetData);
			}
			else
			{
				$accessChecker->ensureCanEdit($presetData);
			}
		}
		catch (SystemException $exception)
		{
			$message = $exception->getMessage();
			$error = $message === ''
				? new IntegrationError(IntegrationError::ACCESS_DENIED)
				: new Error($message, IntegrationError::ACCESS_DENIED)
			;

			throw new IntegrationRefusalException($error);
		}
	}

	public function ensureCanDelete(int $userId, int $ownerId): void
	{
		if (($userId > 0 && $ownerId === $userId) || \CRestUtil::isAdmin())
		{
			return;
		}

		throw new IntegrationRefusalException(new IntegrationError(IntegrationError::ACCESS_DENIED));
	}
}
