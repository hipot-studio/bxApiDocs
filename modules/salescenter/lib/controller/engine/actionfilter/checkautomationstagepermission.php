<?php

declare(strict_types=1);

namespace Bitrix\SalesCenter\Controller\Engine\ActionFilter;

use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\SalesCenter\Integration\CrmManager;

class CheckAutomationStagePermission extends CheckWritePermission
{
	private const STAGE_KEYS = ['stageOnOrderPaid', 'stageOnDeliveryFinished'];

	protected function hasPermission(): bool
	{
		try
		{
			$arguments = $this->getAction()->getArguments();
		}
		catch (BinderArgumentException)
		{
			return false;
		}

		$entityId = $this->parsePlainDigitInt($arguments['entityId'] ?? null);
		$entityTypeId = $this->parsePlainDigitInt($arguments['entityTypeId'] ?? null);
		$stages = $arguments['stages'] ?? null;
		if ($entityId === null || $entityTypeId === null || !is_array($stages))
		{
			return false;
		}

		$crmManager = CrmManager::getInstance();
		if (
			!$crmManager->canReadOwnerEntity($entityId, $entityTypeId)
			|| !$crmManager->canEditAutomation($entityId, $entityTypeId)
		)
		{
			return false;
		}

		return $this->areStagesOfEntityCategory($crmManager, $entityId, $entityTypeId, $stages);
	}

	private function parsePlainDigitInt(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value;
		}

		if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1)
		{
			return null;
		}

		$number = filter_var($value, FILTER_VALIDATE_INT);

		return $number === false ? null : $number;
	}

	private function areStagesOfEntityCategory(
		CrmManager $crmManager,
		int $entityId,
		int $entityTypeId,
		array $stages
	): bool
	{
		$stageList = null;
		foreach (self::STAGE_KEYS as $key)
		{
			$stage = $stages[$key] ?? null;
			$leavesTriggerUnchanged = $stage === null;
			$removesTrigger = $stage === '';
			if ($leavesTriggerUnchanged || $removesTrigger)
			{
				continue;
			}

			if (!is_string($stage))
			{
				return false;
			}

			$stageList ??= $crmManager->getStageList($entityId, $entityTypeId);
			if (!array_key_exists($stage, $stageList))
			{
				return false;
			}
		}

		return true;
	}
}
