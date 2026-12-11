<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Item\Binding;

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\InvalidOperationException;
use CCrmOwnerType;

final class PrimaryContactFlag
{
	/**
	 * @return array{table: string, ownerColumn: string, typeColumn: ?string}
	 */
	public static function bindingTable(int $ownerEntityTypeId): array
	{
		return match ($ownerEntityTypeId)
		{
			CCrmOwnerType::Deal => [
				'table' => 'b_crm_deal_contact',
				'ownerColumn' => 'DEAL_ID',
				'typeColumn' => null,
			],
			CCrmOwnerType::Lead => [
				'table' => 'b_crm_lead_contact',
				'ownerColumn' => 'LEAD_ID',
				'typeColumn' => null,
			],
			CCrmOwnerType::Quote => [
				'table' => 'b_crm_quote_contact',
				'ownerColumn' => 'QUOTE_ID',
				'typeColumn' => null,
			],
			default => self::dynamicBindingTable($ownerEntityTypeId),
		};
	}

	/**
	 * Locks the owner row, then its binding rows.
	 *
	 * @return array<int, bool> bound contact id => whether it is primary, as read under the lock
	 */
	public static function lockOwnerAndBindings(int $ownerEntityTypeId, int $ownerId): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$factory = Container::getInstance()->getFactory($ownerEntityTypeId);
		if ($factory === null)
		{
			throw new InvalidOperationException('Primary contact owner factory is not available');
		}

		$ownerTable = $factory->getDataClass()::getTableName();
		$connection->query(
			'SELECT ' . $sqlHelper->quote('ID')
			. ' FROM ' . $sqlHelper->quote($ownerTable)
			. ' WHERE ' . $sqlHelper->quote('ID') . ' = ' . $ownerId
			. ' FOR UPDATE',
		)->fetch();

		$table = self::bindingTable($ownerEntityTypeId);
		$rows = $connection->query(
			'SELECT ' . $sqlHelper->quote('CONTACT_ID') . ', ' . $sqlHelper->quote('IS_PRIMARY')
			. ' FROM ' . $sqlHelper->quote($table['table'])
			. ' WHERE ' . self::bindingOwnerCondition($table, $ownerEntityTypeId, $ownerId)
			. ' FOR UPDATE',
		)->fetchAll();

		$bindings = [];
		foreach ($rows as $row)
		{
			$bindings[(int)$row['CONTACT_ID']] = $row['IS_PRIMARY'] === 'Y';
		}

		return $bindings;
	}

	public static function keepOnly(int $ownerEntityTypeId, int $ownerId, int $contactId): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$table = self::bindingTable($ownerEntityTypeId);
		$contactColumn = $sqlHelper->quote('CONTACT_ID');
		$primaryColumn = $sqlHelper->quote('IS_PRIMARY');

		$connection->queryExecute(
			'UPDATE ' . $sqlHelper->quote($table['table'])
			. " SET {$primaryColumn} = CASE WHEN {$contactColumn} = {$contactId} THEN 'Y' ELSE 'N' END"
			. ' WHERE ' . self::bindingOwnerCondition($table, $ownerEntityTypeId, $ownerId),
		);
	}

	/**
	 * @return array{table: string, ownerColumn: string, typeColumn: ?string}
	 */
	private static function dynamicBindingTable(int $ownerEntityTypeId): array
	{
		if (!CCrmOwnerType::isUseDynamicTypeBasedApproach($ownerEntityTypeId))
		{
			throw new InvalidOperationException('Primary contact is not supported for this entity type');
		}

		return [
			'table' => 'b_crm_entity_contact',
			'ownerColumn' => 'ENTITY_ID',
			'typeColumn' => 'ENTITY_TYPE_ID',
		];
	}

	/**
	 * @param array{table: string, ownerColumn: string, typeColumn: ?string} $table
	 */
	private static function bindingOwnerCondition(array $table, int $ownerEntityTypeId, int $ownerId): string
	{
		$sqlHelper = Application::getConnection()->getSqlHelper();
		$condition = $sqlHelper->quote($table['ownerColumn']) . ' = ' . $ownerId;
		if ($table['typeColumn'] !== null)
		{
			$condition .= ' AND ' . $sqlHelper->quote($table['typeColumn']) . ' = ' . $ownerEntityTypeId;
		}

		return $condition;
	}
}
