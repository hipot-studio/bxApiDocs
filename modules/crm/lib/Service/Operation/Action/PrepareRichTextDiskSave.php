<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Operation\Action;

use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskSaveSession;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Operation\Action;
use Bitrix\Main\ORM\Objectify\Values;
use Bitrix\Main\Result;

final class PrepareRichTextDiskSave extends Action
{
	public function process(Item $item): Result
	{
		$result = new Result();
		$factory = Container::getInstance()->getFactory($item->getEntityTypeId());
		if ($factory === null)
		{
			return $result;
		}
		$entityTypeId = $item->getEntityTypeId();
		$isDynamic = \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId);
		if (
			!$isDynamic
			&& !in_array($entityTypeId, [
				\CCrmOwnerType::Lead,
				\CCrmOwnerType::Deal,
				\CCrmOwnerType::Contact,
				\CCrmOwnerType::Company,
				\CCrmOwnerType::Quote,
			], true)
		)
		{
			return $result;
		}
		$dataClass = $factory->getDataClass();

		$fieldNames = [];
		foreach ($factory->getUserFields() as $definition)
		{
			if (($definition['USER_TYPE_ID'] ?? null) === 'rich_text')
			{
				$fieldNames[] = $definition['FIELD_NAME'];
			}
		}
		if ($fieldNames === [])
		{
			return $result;
		}

		$session = DiskSaveSession::prepare(
			$item->getDataForFields($fieldNames, Values::CURRENT),
			$entityTypeId,
			$item->isNew() ? null : $item->getId(),
			$isDynamic ? ($dataClass::getType() ?? []) : [],
			$factory->getUserFieldEntityId(),
			$isDynamic,
			$this->getContext()->getUserId(),
		);
		if ($session !== null)
		{
			$item->setSaveContext(DiskSaveSession::ITEM_CONTEXT_KEY, $session);
		}

		return $result;
	}
}
