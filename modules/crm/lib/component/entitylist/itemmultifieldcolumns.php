<?php

namespace Bitrix\Crm\Component\EntityList;

use Bitrix\Crm\Service;
use CCrmFieldMulti;
use CCrmOwnerType;
use CCrmViewHelper;

final class ItemMultifieldColumns
{
	private const TYPE_IDS = [CCrmFieldMulti::PHONE, CCrmFieldMulti::EMAIL, CCrmFieldMulti::WEB, CCrmFieldMulti::IM];

	public function __construct(private readonly Service\Factory $factory)
	{
	}

	public function isEnabled(): bool
	{
		return CCrmOwnerType::isPossibleDynamicTypeId($this->factory->getEntityTypeId())
			&& $this->factory->isMultiFieldsEnabled();
	}

	public function getVisibleTypeIds(array $visibleColumnIds): array
	{
		return $this->isEnabled() ? array_values(array_intersect($visibleColumnIds, self::TYPE_IDS)) : [];
	}

	public function expandExportHeaders(array $headers): array
	{
		if (!$this->isEnabled())
		{
			return $headers;
		}

		$result = [];
		foreach ($headers as $header)
		{
			$typeId = $header['id'];
			if (!in_array($typeId, self::TYPE_IDS, true))
			{
				$result[] = $header;
				continue;
			}
			foreach (CCrmFieldMulti::GetEntityTypeList($typeId) as $valueType => $caption)
			{
				$result[] = ['id' => $typeId . '_' . $valueType, 'name' => $caption, 'isMultifield' => true];
			}
		}

		return $result;
	}

	public function prepareExportValues(array $itemIds, array $typeIds): array
	{
		$typeIds = $this->getVisibleTypeIds($typeIds);
		if (empty($itemIds) || empty($typeIds))
		{
			return [];
		}

		$emptyValues = [];
		foreach ($typeIds as $typeId)
		{
			foreach (CCrmFieldMulti::GetEntityTypeList($typeId) as $valueType => $caption)
			{
				$emptyValues[$typeId . '_' . $valueType] = [];
			}
		}
		$collections = Service\Container::getInstance()->getMultifieldStorage()
			->getForMultipleOwners($this->factory->getEntityTypeId(), $itemIds)
		;
		$result = [];
		foreach ($collections as $itemId => $collection)
		{
			$values = $emptyValues;
			foreach ($collection as $value)
			{
				$columnId = $value->getTypeId() . '_' . $value->getValueType();
				if (isset($values[$columnId]))
				{
					$values[$columnId][] = $value->getValue();
				}
			}
			foreach ($values as $columnId => $columnValues)
			{
				$result[$itemId][$columnId] = htmlspecialcharsbx(implode(', ', $columnValues));
			}
		}

		return $result;
	}

	public function prepareGridValues(array $itemIds, array $typeIds): array
	{
		$typeIds = $this->getVisibleTypeIds($typeIds);
		if (empty($itemIds) || empty($typeIds))
		{
			return [];
		}

		$entityTypeId = $this->factory->getEntityTypeId();
		$entityName = CCrmOwnerType::ResolveName($entityTypeId);
		$collections = Service\Container::getInstance()->getMultifieldStorage()
			->getForMultipleOwners($entityTypeId, $itemIds)
		;
		$result = [];
		foreach ($collections as $itemId => $collection)
		{
			$fields = [];
			foreach ($collection as $value)
			{
				$fields['~' . $value->getTypeId() . '_' . $value->getValueType()][] = $value->getValue();
			}
			foreach ($typeIds as $typeId)
			{
				$result[$itemId][$typeId] = CCrmViewHelper::RenderListMultiField(
					$fields,
					$typeId,
					$entityName . $itemId . '_',
					null,
					[
						'ENABLE_SIP' => true,
						'SIP_PARAMS' => ['ENTITY_TYPE' => 'CRM_' . $entityName, 'ENTITY_ID' => $itemId],
					],
				);
			}
		}

		return $result;
	}
}
