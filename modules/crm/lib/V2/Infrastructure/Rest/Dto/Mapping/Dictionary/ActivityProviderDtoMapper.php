<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Dictionary;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Dictionary\ActivityProviderDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Dictionary\ActivityProviderTypeDto;
use Bitrix\Crm\V2\Public\Entity\Dictionary\ActivityProviderEntry;
use Bitrix\Crm\V2\Public\Entity\Dictionary\ActivityProviderTypeEntry;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;

final class ActivityProviderDtoMapper extends Mapper
{
	/**
	 * The published set of an entry, declared once: ActivityProviderListRequestMapper filters and sorts by
	 * the values of this very list.
	 */
	public const FIELDS = ['id', 'name', 'isAvailable', 'isActive', 'types', 'defaultTypeId', 'capabilities'];

	/**
	 * @param list<ActivityProviderEntry> $items
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(ActivityProviderDto::class);

		foreach ($items as $item)
		{
			$collection->add($this->mapItem($item, $fields));
		}

		return $collection;
	}

	/**
	 * The only binding of a published field to the entity. A field added to FIELDS and forgotten here
	 * fails at once with an unhandled match rather than answering silently.
	 */
	public static function getFieldValue(ActivityProviderEntry $item, string $field): mixed
	{
		return match ($field)
		{
			'id' => $item->getId(),
			'name' => $item->getName(),
			'isAvailable' => $item->isAvailable(),
			'isActive' => $item->isActive(),
			'types' => self::mapTypes($item->getTypes()),
			'defaultTypeId' => $item->getDefaultTypeId(),
			'capabilities' => $item->getCapabilities(),
		};
	}

	private function mapItem(ActivityProviderEntry $item, array $selectedFields): ActivityProviderDto
	{
		$dto = new ActivityProviderDto();
		$allFieldsSelected = $selectedFields === [];

		foreach (self::FIELDS as $field)
		{
			if ($field === 'types' && isset($selectedFields[$field]))
			{
				$dto->types = self::mapTypes($item->getTypes(), $selectedFields[$field]);
			}
			elseif ($allFieldsSelected || in_array($field, $selectedFields, true))
			{
				$dto->{$field} = self::getFieldValue($item, $field);
			}
		}

		return $dto;
	}

	/**
	 * @param list<ActivityProviderTypeEntry> $types
	 */
	private static function mapTypes(array $types, array $selectedFields = []): DtoCollection
	{
		$collection = new DtoCollection(ActivityProviderTypeDto::class);

		foreach ($types as $type)
		{
			$dto = new ActivityProviderTypeDto();
			if ($selectedFields === [] || in_array('providerTypeId', $selectedFields, true))
			{
				$dto->providerTypeId = $type->getProviderTypeId();
			}
			if ($selectedFields === [] || in_array('name', $selectedFields, true))
			{
				$dto->name = $type->getName();
			}
			if ($selectedFields === [] || in_array('directions', $selectedFields, true))
			{
				$dto->directions = (object)$type->getDirections();
			}

			$collection->add($dto);
		}

		return $collection;
	}
}
