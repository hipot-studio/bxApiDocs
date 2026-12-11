<?php

namespace Bitrix\Crm\Integration\AI\Function\Category\Stage;

use Bitrix\Crm\Integration\AI\Contract\AIFunction;
use Bitrix\Crm\Integration\AI\Function\Category\Dto\Stage\RenameParameters;
use Bitrix\Crm\Integration\Analytics\Builder\FunnelAnalytics\Stage\RenameEvent;
use Bitrix\Crm\Integration\Analytics\Dictionary;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Result;
use CCrmStatus;

final class Rename implements AIFunction
{
	private readonly UserPermissions $permissions;

	public function __construct(
		private readonly int $currentUserId,
	)
	{
		$this->permissions = Container::getInstance()->getUserPermissions($this->currentUserId);
	}

	public function isAvailable(): bool
	{
		return true;
	}

	public function invoke(...$args): \Bitrix\Main\Result
	{
		$parameters = new RenameParameters($args);
		if ($parameters->hasValidationErrors())
		{
			return Result::fail($parameters->getValidationErrors());
		}

		if (!$this->permissions->isAdminForEntity($parameters->entityTypeId))
		{
			return Result::failAccessDenied();
		}
		foreach ($parameters->names as $item)
		{
			if ($item->description !== null && strlen($item->description) > CCrmStatus::DESCRIPTION_MAX_LENGTH)
			{
				return Result::fail('Stage description exceeds ' . CCrmStatus::DESCRIPTION_MAX_LENGTH . ' bytes.');
			}
		}

		/** @var Factory $factory */
		$factory = Container::getInstance()->getFactory($parameters->entityTypeId);

		$renamedStagesCount = 0;
		$stageCollection = $factory->getStages($parameters->categoryId);
		foreach ($stageCollection->getAll() as $stage)
		{
			$item = $parameters->getRenameItem($stage->getStatusId());
			if ($item !== null)
			{
				$stage->setName($item->name);
				if ($item->description !== null)
				{
					$stage->setDescription($item->description);
				}
				$renamedStagesCount++;
			}
		}

		$result = $stageCollection->save();

		(new RenameEvent(section: Dictionary::SECTION_AI, count: $renamedStagesCount))
			->setStatus($result->isSuccess() ? Dictionary::STATUS_SUCCESS : Dictionary::STATUS_ERROR)
			->buildEvent()
			->send()
		;

		return $result;
	}
}
