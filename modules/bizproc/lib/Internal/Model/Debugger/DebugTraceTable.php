<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Debugger;

use Bitrix\Bizproc\Internal\Service\Debugger\NodeDataHistoryClassifier;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Throwable;

/**
 * Class DebugTraceTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_DebugTrace_Query query()
 * @method static EO_DebugTrace_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_DebugTrace_Result getById($id)
 * @method static EO_DebugTrace_Result getList(array $parameters = [])
 * @method static EO_DebugTrace_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugTrace createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugTrace_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugTrace wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Debugger\EO_DebugTrace_Collection wakeUpCollection($rows)
 */
class DebugTraceTable extends DataManager
{
	use DeleteByFilterTrait
	{
		deleteByFilter as private deleteRowsByFilter;
	}

	public static function add(array $data): AddResult
	{
		return self::changeHistory(
			static fn(): AddResult => parent::add($data),
			static fn(): array => self::getAddedSessionIds([$data]),
		);
	}

	public static function addMulti($rows, $ignoreEvents = false): AddResult
	{
		$rows = (array)$rows;

		return self::changeHistory(
			static fn(): AddResult => parent::addMulti($rows, $ignoreEvents),
			static fn(): array => self::getAddedSessionIds($rows),
		);
	}

	public static function update($primary, array $data): UpdateResult
	{
		return self::changeHistory(
			static fn(): UpdateResult => parent::update($primary, $data),
			static fn(): array => self::getSessionIdsByPrimaries([$primary]),
		);
	}

	public static function updateMulti($primaries, $data, $ignoreEvents = false): UpdateResult
	{
		return self::changeHistory(
			static fn(): UpdateResult => parent::updateMulti($primaries, $data, $ignoreEvents),
			static fn(): array => self::getSessionIdsByPrimaries((array)$primaries),
		);
	}

	public static function delete($primary): DeleteResult
	{
		return self::changeHistory(
			static fn(): DeleteResult => parent::delete($primary),
			static fn(): array => self::getSessionIdsByPrimaries([$primary]),
		);
	}

	public static function deleteByFilter(array|Query\Filter\ConditionTree $filter): void
	{
		self::changeHistory(
			static function () use ($filter): void {
				static::deleteRowsByFilter($filter);
			},
			static fn(): array => self::getSessionIdsByFilter($filter),
		);
	}

	private static function getSessionIdsByFilter(array|Query\Filter\ConditionTree $filter): array
	{
		$query = static::query()->setSelect(['DEBUG_SESSION_ID'])->setGroup(['DEBUG_SESSION_ID']);
		if (is_array($filter))
		{
			$query->setFilter($filter);
		}
		else
		{
			$query->where($filter);
		}
		$rows = $query->exec();
		$ids = [];
		while ($row = $rows->fetch())
		{
			$ids[] = (int)$row['DEBUG_SESSION_ID'];
		}

		return $ids;
	}

	private static function getAddedSessionIds(array $rows): array
	{
		$ids = [];
		foreach ($rows as $row)
		{
			$object = $row['__object'] ?? null;
			$ids[] = $object !== null ? $object->get('DEBUG_SESSION_ID') : ($row['DEBUG_SESSION_ID'] ?? 0);
		}

		return array_values(array_unique(array_map('intval', $ids)));
	}

	private static function getSessionIdsByPrimaries(array $primaries): array
	{
		$ids = [];
		foreach ($primaries as $primary)
		{
			$ids[] = (int)(is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
		}
		$ids = array_values(array_unique(array_filter($ids)));
		$sessions = [];
		foreach (array_chunk($ids, 100) as $chunk)
		{
			$rows = static::query()->setSelect(['DEBUG_SESSION_ID'])->whereIn('ID', $chunk)->exec();
			while ($row = $rows->fetch())
			{
				$sessions[(int)$row['DEBUG_SESSION_ID']] = (int)$row['DEBUG_SESSION_ID'];
			}
		}

		return array_values($sessions);
	}

	/** Revisions and traces become visible together, including bulk paths that skip ORM events. */
	private static function changeHistory(callable $mutation, callable $findSessions): mixed
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$sessionIds = $findSessions();
			NodeDataHistoryClassifier::invalidateSessions($sessionIds);
			$revisionReads = NodeDataHistoryClassifier::countRevisionReads();
			$result = $mutation();
			if ($result instanceof Result && !$result->isSuccess())
			{
				self::rollbackHistoryChange();

				return $result;
			}
			// A callback may classify a provisional history; its revision must never become the final one.
			// Without such a read only the sessions the mutation has brought in still keep their old revision.
			$changedIds = $findSessions();
			NodeDataHistoryClassifier::invalidateSessions(
				NodeDataHistoryClassifier::countRevisionReads() !== $revisionReads
					? array_merge($sessionIds, $changedIds)
					: array_diff($changedIds, $sessionIds),
			);
			$connection->commitTransaction();

			return $result;
		}
		catch (Throwable $exception)
		{
			self::rollbackHistoryChange();

			throw $exception;
		}
	}

	private static function rollbackHistoryChange(): void
	{
		try
		{
			Application::getConnection()->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
			{
				throw $exception;
			}
		}
	}

	public static function getTableName(): string
	{
		return 'b_bp_debug_trace';
	}

	/**
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('DEBUG_SESSION_ID'))
				->configureRequired()
				->configureSize(255)
			,
			(new StringField('KEY'))
				->configureRequired()
				->configureSize(255)
			,
			(new StringField('TYPE'))
				->configureRequired()
				->configureSize(50)
			,
			(new StringField('MESSAGE'))
				->configureNullable()
				->configureSize(255)
			,
			(new TextField('DATA'))
				->configureNullable()
			,
			(new TextField('CONTEXT'))
				->configureNullable()
			,
			(new FloatField('TIMESTAMP'))
				->configureRequired()
				->configureScale(6)
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			(new Reference(
				'DEBUG_SESSION',
				DebugSessionTable::class,
				Join::on('this.DEBUG_SESSION_ID', 'ref.ID'),
			))
				->configureJoinType(Join::TYPE_LEFT)
			,
		];
	}
}
