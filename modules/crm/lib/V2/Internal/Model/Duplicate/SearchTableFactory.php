<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\Duplicate;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\IntegerField;

final class SearchTableFactory
{
	private const MAX_TYPE_ID = 2147483647;
	private const FAMILIES = ['key', 'bucket', 'group', 'group_member'];
	private const NAMESPACE = __NAMESPACE__ . '\\PerType';

	public static function forType(int $typeId, string $family): string
	{
		self::validateTypeId($typeId);
		if (!in_array($family, self::FAMILIES, true))
		{
			throw new ArgumentException('Unknown duplicate search table family');
		}

		$entityName = self::entityName($typeId, $family);
		$className = self::NAMESPACE . '\\' . $entityName . 'Table';
		if (class_exists($className, false))
		{
			return $className;
		}

		Entity::compileEntity($entityName, self::fields($family), [
			'namespace' => self::NAMESPACE,
			'table_name' => self::tableName($typeId, $family),
		]);

		return $className;
	}

	public static function tableNameForType(int $typeId, string $family): string
	{
		self::validateTypeId($typeId);
		if (!in_array($family, self::FAMILIES, true))
		{
			throw new ArgumentException('Unknown duplicate search table family');
		}

		return self::tableName($typeId, $family);
	}

	public static function indexDefinitions(int $typeId, string $family, Connection $connection): array
	{
		self::validateTypeId($typeId);
		if (!in_array($family, self::FAMILIES, true))
		{
			throw new ArgumentException('Unknown duplicate search table family');
		}

		$prefix = 'crm_dup_search_' . $family . '_' . $typeId;
		$indexes = match ($family) {
			'key' => [
				['ux_' . $prefix . '_business', ['RUN_ID', 'FIELD_ID', 'KEY_HASH', 'ENTITY_ID', 'VALUE_HASH'], true],
				[
					'ix_' . $prefix . ($connection->getType() === 'pgsql' ? '_entity_id' : '_entity'),
					$connection->getType() === 'pgsql'
						? ['RUN_ID', 'ENTITY_ID', 'ID']
						: ['RUN_ID', 'ENTITY_ID'],
					false,
				],
			],
			'bucket' => [
				['ux_' . $prefix . '_business', ['RUN_ID', 'FIELD_ID', 'KEY_HASH'], true],
			],
			'group' => [
				['ix_' . $prefix . '_run', $connection->getType() === 'pgsql' ? ['RUN_ID', 'ID'] : ['RUN_ID'], false],
				[
					'ix_' . $prefix . '_order',
					$connection->getType() === 'pgsql'
						? ['RUN_ID', 'ORDER_GROUP_ID', 'ID']
						: ['RUN_ID', 'ORDER_GROUP_ID'],
					false,
				],
			],
			'group_member' => [
				['ux_' . $prefix . '_entity', ['RUN_ID', 'ENTITY_ID'], true],
				['ix_' . $prefix . '_group', ['RUN_ID', 'GROUP_ID', 'ENTITY_ID'], false],
				['ix_' . $prefix . '_entity_run', ['ENTITY_ID', 'RUN_ID', 'GROUP_ID'], false],
			],
		};

		return $indexes;
	}

	private static function fields(string $family): array
	{
		if ($family === 'key')
		{
			return self::mapFields(SearchKeyTable::getMap());
		}
		if ($family === 'bucket')
		{
			return self::mapFields(SearchBucketTable::getMap());
		}
		if ($family === 'group')
		{
			$fields = self::mapFields(SearchGroupTable::getMap());
			$fields['RUN_ID']->configurePrimary(false);
			$fields['ID'] = self::createIdField();
			$fields['ORDER_GROUP_ID'] = (new IntegerField('ORDER_GROUP_ID'))
				->configureRequired()
				->configureDefaultValue(0);

			return [
				'ID' => $fields['ID'],
				'RUN_ID' => $fields['RUN_ID'],
				'IS_STALE' => $fields['IS_STALE'],
				'ITEM_COUNT' => $fields['ITEM_COUNT'],
				'ORDER_GROUP_ID' => $fields['ORDER_GROUP_ID'],
			];
		}

		$fields = self::mapFields(SearchGroupMemberTable::getMap());
		$fields['RUN_ID']->configurePrimary(false);
		$fields['ENTITY_ID']->configurePrimary(false);

		return ['ID' => self::createIdField()] + $fields;
	}

	private static function mapFields(array $fields): array
	{
		$mappedFields = [];
		foreach ($fields as $field)
		{
			$mappedFields[$field->getName()] = $field;
		}

		return $mappedFields;
	}

	private static function createIdField(): IntegerField
	{
		return (new IntegerField('ID'))->configurePrimary()->configureAutocomplete();
	}

	private static function entityName(int $typeId, string $family): string
	{
		return 'Search' . str_replace(' ', '', ucwords(str_replace('_', ' ', $family))) . 'Type' . $typeId;
	}

	private static function tableName(int $typeId, string $family): string
	{
		return 'b_crm_dup_search_' . $family . '_' . $typeId;
	}

	private static function validateTypeId(int $typeId): void
	{
		if ($typeId <= 0 || $typeId > self::MAX_TYPE_ID)
		{
			throw new ArgumentException('Duplicate search type ID must fit a positive signed INT');
		}
	}
}
