<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorEffectTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable;

/**
 * @phpstan-type Claim array{id: int, type: string, operationId: string, attempts: int, leaseToken: string, chatSelection: ?ChatSelection}
 * @phpstan-type ChatSelection array{dialogIds: list<string>, save: bool, send: bool}
 */
final class ExecutorEffectRepository
{
	/** @param ChatSelection|null $chatSelection */
	public function enqueue(string $type, string $operationId, DateTime $dueAt, ?array $chatSelection = null): int
	{
		$result = ExecutorEffectTable::add([
			'EFFECT_TYPE' => $type,
			'OPERATION_ID' => $operationId,
			'DUE_AT' => $dueAt,
			'CHAT_SELECTION' => $chatSelection,
		]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException('Cannot enqueue an executor effect', errors: $result->getErrors());
		}

		return (int)$result->getId();
	}

	/**
	 * @param ChatSelection $selection
	 * @return list<int>
	 */
	public function enqueueCheckInChats(string $type, int $checkInId, DateTime $dueAt, array $selection): array
	{
		$selections = [];
		if ($selection['save'])
		{
			$selections[$checkInId] = [
				'dialogIds' => $selection['dialogIds'],
				'save' => true,
				'send' => false,
			];
		}
		if ($selection['send'])
		{
			foreach ($selection['dialogIds'] as $dialogId)
			{
				$operationId = $checkInId . ':' . hash('sha256', $dialogId);
				$selections[$operationId] = [
					'dialogIds' => [$dialogId],
					'save' => false,
					'send' => true,
				];
			}
		}

		$operationIds = array_map('strval', array_keys($selections));
		if (count($operationIds) === 1)
		{
			$operationId = $operationIds[0];

			return [$this->enqueue($type, $operationId, $dueAt, $selections[$operationId])];
		}

		$ids = $this->enqueueBatch($type, $operationIds, $dueAt, $selections);

		return array_map(
			static fn (string $operationId): int => $ids[$operationId]
				?? throw new PersistenceException('Cannot read an enqueued executor chat effect'),
			$operationIds,
		);
	}

	/** @param ChatSelection $selection */
	public function completeCheckInPublishWithChats(
		int $id,
		string $leaseToken,
		string $chatType,
		int $checkInId,
		DateTime $dueAt,
		array $selection,
	): void
	{
		$connection = ExecutorEffectTable::getEntity()->getConnection();
		$connection->startTransaction();
		try
		{
			if ($this->complete($id, $leaseToken, 'done'))
			{
				$this->enqueueCheckInChats($chatType, $checkInId, $dueAt, $selection);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * @param list<string> $operationIds
	 * @return array<string, int>
	 */
	public function enqueuePlanBatch(string $type, array $operationIds, DateTime $dueAt): array
	{
		return $this->enqueueBatch($type, $operationIds, $dueAt);
	}

	/**
	 * @param list<string> $operationIds
	 * @param array<array-key, ChatSelection> $selections
	 * @return array<string, int>
	 */
	private function enqueueBatch(string $type, array $operationIds, DateTime $dueAt, array $selections = []): array
	{
		$ids = [];
		foreach (array_chunk($operationIds, 250) as $batch)
		{
			$rows = array_map(static fn (string $operationId): array => [
				'EFFECT_TYPE' => $type,
				'OPERATION_ID' => $operationId,
				'DUE_AT' => $dueAt,
				'CHAT_SELECTION' => $selections[$operationId] ?? null,
			], $batch);
			$result = ExecutorEffectTable::addMulti($rows, true);
			if (!$result->isSuccess())
			{
				throw new PersistenceException('Cannot enqueue executor effects', errors: $result->getErrors());
			}

			$stored = ExecutorEffectTable::query()
				->setSelect(['ID', 'OPERATION_ID'])
				->where('EFFECT_TYPE', $type)
				->whereIn('OPERATION_ID', $batch)
				->fetchAll()
			;
			if (count($stored) !== count($batch))
			{
				throw new PersistenceException('Cannot read enqueued executor effects');
			}
			foreach ($stored as $row)
			{
				$ids[(string)$row['OPERATION_ID']] = (int)$row['ID'];
			}
		}

		return $ids;
	}

	/** @param list<int> $ids */
	public function supersedePlanNotifications(array $ids): void
	{
		foreach (array_chunk($ids, 250) as $batch)
		{
			$this->updateWhere(
				['TERMINAL_STATE' => 'skipped', 'LEASE_TOKEN' => null, 'LEASE_UNTIL' => null],
				'TERMINAL_STATE IS NULL AND ID IN (' . implode(', ', $batch) . ')',
			);
		}
	}

	/**
	 * @param list<string> $types
	 * @return list<int>
	 */
	public function findDueIds(DateTime $now, int $limit, array $types = [], bool $currentPlansOnly = false): array
	{
		if ($limit < 1)
		{
			return [];
		}

		$availableLease = Query::filter();
		$availableLease->logic('or');
		$availableLease->whereNull('LEASE_UNTIL')->where('LEASE_UNTIL', '<=', $now);

		$query = ExecutorEffectTable::query()
			->setSelect(['ID'])
			->whereNull('TERMINAL_STATE')
			->where('DUE_AT', '<=', $now)
			->where($availableLease)
			->setOrder(['DUE_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
		;
		if ($types !== [])
		{
			$query->whereIn('EFFECT_TYPE', $types);
		}

		if ($currentPlansOnly)
		{
			$query->whereIn(
				'ID',
				ExecutorPlanRevisionTable::query()->setSelect(['EFFECT_ID'])->whereNotNull('EFFECT_ID'),
			);
		}

		return array_map('intval', array_column($query->fetchAll(), 'ID'));
	}

	/**
	 * @param list<string> $types
	 * @return Claim|null
	 */
	public function claim(int $id, DateTime $now, DateTime $leaseUntil, array $types = []): ?array
	{
		if ($leaseUntil->getTimestamp() <= $now->getTimestamp())
		{
			throw new \InvalidArgumentException('An executor effect lease must expire after the claim');
		}

		$helper = ExecutorEffectTable::getEntity()->getConnection()->getSqlHelper();
		$timestamp = $helper->convertToDbDateTime($now);
		$token = bin2hex(random_bytes(16));
		$typeFilter = $types === [] ? '' : ' AND EFFECT_TYPE IN ('
			. implode(', ', array_map(static fn (string $type): string => "'" . $helper->forSql($type) . "'", $types))
			. ')';
		$claimed = $this->updateWhere(
			[
				'LEASE_UNTIL' => $leaseUntil,
				'LEASE_TOKEN' => $token,
				'ATTEMPTS' => new SqlExpression('?# + 1', 'ATTEMPTS'),
			],
			'ID = ' . $id . ' AND TERMINAL_STATE IS NULL AND DUE_AT <= ' . $timestamp
				. ' AND (LEASE_UNTIL IS NULL OR LEASE_UNTIL <= ' . $timestamp . ')' . $typeFilter,
		);
		if (!$claimed)
		{
			return null;
		}

		$row = ExecutorEffectTable::query()
			->setSelect(['ID', 'EFFECT_TYPE', 'OPERATION_ID', 'ATTEMPTS', 'LEASE_TOKEN', 'CHAT_SELECTION'])
			->where('ID', $id)
			->where('LEASE_TOKEN', $token)
			->fetch()
		;

		return is_array($row) ? [
			'id' => (int)$row['ID'],
			'type' => (string)$row['EFFECT_TYPE'],
			'operationId' => (string)$row['OPERATION_ID'],
			'attempts' => (int)$row['ATTEMPTS'],
			'leaseToken' => (string)$row['LEASE_TOKEN'],
			'chatSelection' => $row['CHAT_SELECTION'],
		] : null;
	}

	public function complete(int $id, string $leaseToken, string $terminalState): bool
	{
		return $this->releaseClaim($id, $leaseToken, ['TERMINAL_STATE' => $terminalState]);
	}

	public function retry(int $id, string $leaseToken, DateTime $dueAt): bool
	{
		return $this->releaseClaim($id, $leaseToken, ['DUE_AT' => $dueAt]);
	}

	public function beginPlanSend(int $id, string $leaseToken): bool
	{
		return $this->updateClaim($id, $leaseToken, ['TERMINAL_STATE' => 'sending'], 'TERMINAL_STATE IS NULL');
	}

	public function finishPlanSend(
		int $id,
		string $leaseToken,
		string $state,
		?DateTime $nextAttempt = null,
	): bool
	{
		$fields = [
			'TERMINAL_STATE' => $nextAttempt === null ? $state : null,
			'LEASE_TOKEN' => null,
			'LEASE_UNTIL' => null,
		];
		if ($nextAttempt !== null)
		{
			$fields['DUE_AT'] = $nextAttempt;
		}

		return $this->updateClaim($id, $leaseToken, $fields, "TERMINAL_STATE = 'sending'");
	}

	private function releaseClaim(int $id, string $leaseToken, array $fields): bool
	{
		return $this->updateClaim(
			$id,
			$leaseToken,
			$fields + ['LEASE_TOKEN' => null, 'LEASE_UNTIL' => null],
			'TERMINAL_STATE IS NULL',
		);
	}

	private function updateClaim(int $id, string $leaseToken, array $fields, string $expectedState): bool
	{
		$helper = ExecutorEffectTable::getEntity()->getConnection()->getSqlHelper();

		return $this->updateWhere(
			$fields,
			'ID = ' . $id . ' AND ' . $expectedState . " AND LEASE_TOKEN = '" . $helper->forSql($leaseToken) . "'",
		);
	}

	private function updateWhere(array $fields, string $where): bool
	{
		$connection = ExecutorEffectTable::getEntity()->getConnection();
		$table = ExecutorEffectTable::getTableName();
		[$set] = $connection->getSqlHelper()->prepareUpdate($table, $fields);
		$connection->queryExecute('UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $where);

		return $connection->getAffectedRowsCount() > 0;
	}
}
