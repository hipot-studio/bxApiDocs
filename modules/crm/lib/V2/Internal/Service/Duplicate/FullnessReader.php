<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\FieldMultiTable;
use Bitrix\Crm\Item;
use Bitrix\Crm\Multifield\OwnerEntityIdConverter;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/** Reads only presence bits, including the serialized array header of multiple UFs. */
final class FullnessReader
{
	/**
	 * @param Item[] $items
	 * @param string[] $fieldIds fields already filtered by user-field visibility
	 * @return array<int, int>
	 */
	public function readVisible(Factory $factory, array $items, array $fieldIds, int $userId): array
	{
		if ($items === [])
		{
			return [];
		}

		$entityType = EntityType::fromId($factory->getEntityTypeId());
		$idsByCategory = [];
		foreach ($items as $item)
		{
			$categoryId = AvailabilityLevel::resolveCategoryId(
				$entityType,
				$factory->isCategoriesSupported() ? $item->getCategoryId() : null,
			);
			$idsByCategory[$categoryId][] = $item->getId();
		}
		$unavailableByCategory = ServiceLocator::getInstance()->get(SurfaceAvailability::class)->namesByCategory(
			$entityType,
			array_keys($idsByCategory),
			$userId,
			NameDictionary::Canonical,
		);
		$batches = [];
		foreach ($idsByCategory as $categoryId => $ids)
		{
			$visibleFieldIds = array_values(array_diff($fieldIds, $unavailableByCategory[$categoryId] ?? []));
			$key = implode('|', $visibleFieldIds);
			$batches[$key]['fields'] = $visibleFieldIds;
			$batches[$key]['ids'] = [...($batches[$key]['ids'] ?? []), ...$ids];
		}

		$scores = [];
		foreach ($batches as $batch)
		{
			$scores += $this->read($factory, $batch['ids'], $batch['fields']);
		}

		return $scores;
	}

	/** @return array<int, int> */
	public function read(Factory $factory, array $ids, array $fieldIds): array
	{
		$scores = array_fill_keys($ids, 0);
		if ($ids === [])
		{
			return $scores;
		}
		$helper = Application::getConnection()->getSqlHelper();
		$dataClass = $factory->getDataClass();
		$scalarProjections = [];
		$batches = [];
		foreach ($fieldIds as $fieldId)
		{
			if ($fieldId === Item::FIELD_NAME_FM)
			{
				$rows = FieldMultiTable::query()
					->setSelect(['ELEMENT_ID'])
					->where('ENTITY_ID', OwnerEntityIdConverter::toEntityId($factory->getEntityTypeId()))
					->whereIn('ELEMENT_ID', $ids)
					->setGroup(['ELEMENT_ID'])
					->exec()
				;
				while ($row = $rows->fetch())
				{
					++$scores[(int)$row['ELEMENT_ID']];
				}

				continue;
			}
			$source = (new FieldValueSource())->resolve($factory, $fieldId);
			if ($source === null)
			{
				throw new \UnexpectedValueException('No fullness source for ' . $fieldId);
			}
			[$path, $ormField, $isRelation] = $source;
			$field = $factory->getFieldsCollection()->getField($fieldId);
			$text = $helper->castToChar('%s');
			$valueField = $ormField instanceof ExpressionField ? $ormField->getValueField() : $ormField;
			if ($field->isUserField() && $field->isMultiple())
			{
				$present = $text . " NOT IN ('', 'N;', 'a:0:{}')";
			}
			elseif (!($valueField instanceof StringField) && !($valueField instanceof TextField))
			{
				$present = !$isRelation && $ormField->cast(null) !== null
					? 'CASE WHEN %s IS NULL THEN 1 ELSE 1 END = 1'
					: '%s IS NOT NULL';
			}
			else
			{
				foreach (["\t", "\n", "\r", "\x0B"] as $whitespace)
				{
					$text = "REPLACE({$text}, '" . $helper->forSql($whitespace) . "', '')";
				}
				if (Application::getConnection()->getType() === 'mysql')
				{
					$text = "REPLACE({$text}, CHAR(0), '')";
				}
				$present = "TRIM({$text}) <> ''";
			}
			$projection = [$path, $present];
			if ($isRelation)
			{
				$batches[] = [$projection];
			}
			else
			{
				$scalarProjections[] = $projection;
			}
		}
		foreach ([...array_chunk($scalarProjections, 32), ...$batches] as $projections)
		{
			$query = $dataClass::query()->setSelect(['ID'])->whereIn('ID', $ids)->setGroup(['ID']);
			foreach ($projections as $index => [$path, $present])
			{
				$name = 'IS_PRESENT_' . $index;
				$query->registerRuntimeField(new ExpressionField(
					$name, 'MAX(CASE WHEN ' . $present . ' THEN 1 ELSE 0 END)', [$path],
				))->addSelect($name);
			}
			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$id = (int)$row['ID'];
				foreach (array_keys($projections) as $index)
				{
					$scores[$id] += (int)$row['IS_PRESENT_' . $index];
				}
			}
		}

		return $scores;
	}
}
