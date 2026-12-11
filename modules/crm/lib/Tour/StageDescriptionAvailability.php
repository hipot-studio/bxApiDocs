<?php

namespace Bitrix\Crm\Tour;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\StatusTable;
use Bitrix\Main\ORM\Fields\ExpressionField;

final class StageDescriptionAvailability
{
	public function hasNoStageDescriptions(int $entityTypeId, ?int $categoryId): bool
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory || !$factory->isStagesSupported())
		{
			return false;
		}

		$stagesEntityId = $factory->getStagesEntityId($categoryId);
		if ($stagesEntityId === null || $stagesEntityId === '')
		{
			return false;
		}

		$stage = StatusTable::query()
			->setSelect(['ID'])
			->where('ENTITY_ID', $stagesEntityId)
			->registerRuntimeField(new ExpressionField('DESCRIPTION_LENGTH', 'LENGTH(%s)', 'DESCRIPTION'))
			->where('DESCRIPTION_LENGTH', '>', 0)
			->setLimit(1)
			->fetch()
		;

		return $stage === false;
	}
}
