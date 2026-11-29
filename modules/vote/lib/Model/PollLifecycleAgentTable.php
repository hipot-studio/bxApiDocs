<?php

declare(strict_types=1);

namespace Bitrix\Vote\Model;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/** @internal Durable cursors and generation of the lifecycle delivery agent. */
class PollLifecycleAgentTable extends DataManager
{
	public const SINGLETON_ID = 1;

	public static function getTableName(): string
	{
		return 'b_vote_lifecycle_agent';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary(),
			(new IntegerField('GENERATION'))->configureDefaultValue(0),
			(new IntegerField('MODE_CURSOR'))->configureDefaultValue(0),
			(new StringField('DELIVERY_CURSOR'))->configureSize(128)->configureNullable(),
			(new IntegerField('AGENT_ID'))->configureNullable(),
		];
	}

	public static function ensureInitialized(): array
	{
		$connection = static::getEntity()->getConnection();
		$sql = $connection->getSqlHelper()->prepareMerge(
			static::getTableName(),
			['ID'],
			['ID' => self::SINGLETON_ID, 'GENERATION' => 0, 'MODE_CURSOR' => 0],
			['ID' => self::SINGLETON_ID],
		);
		// The no-op duplicate branch preserves progress without aborting PostgreSQL transactions.
		$connection->queryExecute($sql[0]);

		return $connection->query(
			'SELECT * FROM ' . $connection->getSqlHelper()->quote(static::getTableName()) . ' WHERE ID = 1 FOR UPDATE',
		)->fetch();
	}

	public static function compareAndSwap(int $expectedGeneration, array $fields): bool
	{
		$allowed = ['GENERATION', 'MODE_CURSOR', 'DELIVERY_CURSOR', 'AGENT_ID'];
		if ($fields === [] || array_diff(array_keys($fields), $allowed))
		{
			throw new ArgumentException('Invalid lifecycle agent metadata fields.', 'fields');
		}
		$connection = static::getEntity()->getConnection();
		$update = $connection->getSqlHelper()->prepareUpdate(static::getTableName(), $fields);
		$connection->queryExecute(
			'UPDATE ' . $connection->getSqlHelper()->quote(static::getTableName()) . ' SET ' . $update[0]
			. ' WHERE ID = 1 AND GENERATION = ' . $expectedGeneration,
		);

		if ($connection->getAffectedRowsCount() === 1)
		{
			return true;
		}

		$row = $connection->query('SELECT GENERATION FROM ' . static::getTableName()
			. ' WHERE ID = 1 FOR UPDATE')->fetch();

		return $row !== false && (int)$row['GENERATION'] === $expectedGeneration;
	}
}
