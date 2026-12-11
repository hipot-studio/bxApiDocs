<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Synchronization\UserFieldSynchronizer;
use RuntimeException;

/** Adapts legacy CRM field arrays to the same Disk copy path used by Item operations. */
final class DiskCopyFromFields
{
	public function runSameTypeCopy(
		int $entityTypeId,
		int $sourceItemId,
		array &$fields,
		int $userId,
		callable $save,
	): mixed
	{
		$hasDiskMarkup = false;
		foreach ($fields as $value)
		{
			foreach (is_array($value) ? $value : [$value] as $part)
			{
				if (is_string($part) && stripos($part, '[disk') !== false)
				{
					$hasDiskMarkup = true;
					break 2;
				}
			}
		}
		if (!$hasDiskMarkup)
		{
			return $save();
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		$source = $factory?->getItem($sourceItemId);
		if ($factory === null || $source === null)
		{
			throw new RuntimeException('The source CRM item for rich text copying is unavailable.');
		}

		$plan = $this->prepare($source, $fields, $factory, $userId);
		$id = 0;
		try
		{
			$id = DiskCopyIntent::run($plan, $save);

			return $id;
		}
		finally
		{
			if ((int)$id <= 0)
			{
				$plan->cleanup();
			}
		}
	}

	public function prepareForLeadConversion(
		Item $source,
		array &$fields,
		Factory $targetFactory,
		int $userId,
	): DiskCopyPlan
	{
		return $this->prepareForMappedConversion($source, $fields, $targetFactory, $userId);
	}

	public function prepareForMappedConversion(
		Item $source,
		array &$fields,
		Factory $targetFactory,
		int $userId,
	): DiskCopyPlan
	{
		$sourceTypeId = $source->getEntityTypeId();
		$targetTypeId = $targetFactory->getEntityTypeId();
		$sourceFactory = Container::getInstance()->getFactory($sourceTypeId);
		if ($sourceFactory === null)
		{
			return new DiskCopyPlan($userId, $targetTypeId, [], []);
		}

		$sourceByName = [];
		foreach ($sourceFactory->getUserFields() as $definition)
		{
			$sourceByName[$definition['FIELD_NAME']] = $definition;
		}
		$targetByName = [];
		foreach ($targetFactory->getUserFields() as $definition)
		{
			$targetByName[$definition['FIELD_NAME']] = $definition;
		}
		$mapping = [];
		foreach (UserFieldSynchronizer::getIntersection($sourceTypeId, $targetTypeId) as $intersection)
		{
			$sourceName = $intersection['SRC_FIELD_NAME'];
			$targetName = $intersection['DST_FIELD_NAME'];
			$sourceField = $sourceByName[$sourceName] ?? null;
			$targetField = $targetByName[$targetName] ?? null;
			if (
				($sourceField['USER_TYPE_ID'] ?? null) === 'rich_text'
				&& ($targetField['USER_TYPE_ID'] ?? null) === 'rich_text'
				&& array_key_exists($targetName, $fields)
			)
			{
				$mapping[$targetName] = ['name' => $sourceName, 'id' => (int)$sourceField['ID']];
			}
		}
		if ($mapping === [])
		{
			return new DiskCopyPlan($userId, $targetTypeId, [], []);
		}

		return $this->prepare($source, $fields, $targetFactory, $userId, $mapping);
	}

	/** @param array<string, array{name: string, id: int}> $sourceFieldsByTarget */
	public function prepare(
		Item $source,
		array &$fields,
		Factory $factory,
		int $userId,
		array $sourceFieldsByTarget = [],
	): DiskCopyPlan
	{
		$values = [];
		foreach ($factory->getUserFields() as $definition)
		{
			$name = $definition['FIELD_NAME'] ?? null;
			if (
				($definition['USER_TYPE_ID'] ?? null) === 'rich_text'
				&& is_string($name)
				&& array_key_exists($name, $fields)
			)
			{
				$values[$name] = $fields[$name];
			}
		}

		$target = $factory->createItem($values);
		$plan = (new DiskValueCopier())->prepare($source, $target, $factory, $userId, $sourceFieldsByTarget);
		foreach (array_keys($values) as $name)
		{
			$fields[$name] = $target->get($name);
		}

		return $plan;
	}
}
