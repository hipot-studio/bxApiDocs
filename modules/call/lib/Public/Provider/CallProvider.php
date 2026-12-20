<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Provider;

use Bitrix\Call\CallUser;
use Bitrix\Call\Model\CallTable;
use Bitrix\Call\Model\CallUserTable;
use Bitrix\Call\DTO\CallDto;
use Bitrix\Call\DTO\CallUserDto;
use Bitrix\Call\Public\Provider\Param\CallFilter;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\ORM\Query\Query;

final class CallProvider
{
	public const MAX_LIMIT = 100;
	public const ERROR_INVALID_LIMIT = 'CALL_INVALID_LIMIT';
	public const ERROR_INVALID_BEFORE_ID = 'CALL_INVALID_BEFORE_ID';

	/**
	 * Returns calls of the portal with their participants, newest first by id.
	 * Reads without access checks: the caller decides which calls a user may see.
	 *
	 * @param int $limit From 1 to MAX_LIMIT; a page shorter than the limit is the last one.
	 * @param ?int $beforeId The id of the last call of the previous page; null for the first page.
	 *
	 * @return Result Successful data contains calls: CallDto[], including an empty list.
	 *
	 * @throws SqlQueryException
	 */
	public function getList(CallFilter $filter, int $limit, ?int $beforeId = null): Result
	{
		$validation = $filter->validate();
		$result = (new Result())->addErrors($validation->getErrors());
		if ($limit < 1 || $limit > self::MAX_LIMIT)
		{
			$result->addError(new Error(
				'The call limit must be between 1 and ' . self::MAX_LIMIT,
				self::ERROR_INVALID_LIMIT,
				['parameter' => 'limit', 'min' => 1, 'max' => self::MAX_LIMIT],
			));
		}
		if ($beforeId !== null && $beforeId < 1)
		{
			$result->addError(new Error(
				'The call cursor must be a positive integer',
				self::ERROR_INVALID_BEFORE_ID,
				['parameter' => 'beforeId', 'min' => 1],
			));
		}
		if (!$result->isSuccess())
		{
			return $result;
		}

		$conditions = $validation->getData();
		$query = CallTable::query()
			->setSelect(['ID', 'CHAT_ID', 'STATE', 'INITIATOR_ID', 'START_DATE', 'END_DATE'])
			->setOrder(['ID' => 'DESC'])
			->setLimit($limit)
		;
		if ($conditions['ids'] !== [])
		{
			$query->whereIn('ID', $conditions['ids']);
		}
		if ($conditions['chatIds'] !== [])
		{
			$query->whereIn('CHAT_ID', $conditions['chatIds']);
		}
		if ($conditions['states'] !== [])
		{
			$query->whereIn('STATE', $conditions['states']);
		}
		if ($beforeId !== null)
		{
			$query->where('ID', '<', $beforeId);
		}

		$calls = $query->fetchAll();
		if ($calls === [])
		{
			return $result->setData(['calls' => []]);
		}

		$usersByCall = $this->getUsersByCall(array_map(static fn(array $call): int => (int)$call['ID'], $calls));

		$callDtos = array_map(
			static fn(array $call): CallDto => new CallDto(
				id: (int)$call['ID'],
				chatId: (int)$call['CHAT_ID'],
				state: (string)$call['STATE'],
				initiatorId: (int)$call['INITIATOR_ID'],
				startDate: $call['START_DATE'],
				endDate: $call['END_DATE'],
				users: $usersByCall[(int)$call['ID']] ?? [],
			),
			$calls,
		);

		return $result->setData(['calls' => $callDtos]);
	}

	/**
	 * Returns call metadata without loading participants. The caller checks access.
	 *
	 * @param int $callId
	 * @return CallDto|null
	 * @throws SqlQueryException
	 */
	public function getCallMetadata(int $callId): ?CallDto
	{
		if ($callId <= 0)
		{
			return null;
		}

		$call = CallTable::query()
			->setSelect(['ID', 'CHAT_ID', 'STATE', 'INITIATOR_ID', 'START_DATE', 'END_DATE'])
			->where('ID', $callId)
			->setLimit(1)
			->fetch()
		;
		if (!$call)
		{
			return null;
		}

		return new CallDto(
			id: (int)$call['ID'],
			chatId: (int)$call['CHAT_ID'],
			state: (string)$call['STATE'],
			initiatorId: (int)$call['INITIATOR_ID'],
			startDate: $call['START_DATE'],
			endDate: $call['END_DATE'],
			users: [],
		);
	}

	/**
	 * Returns distinct joined participant IDs, bounded in SQL. The caller checks access.
	 *
	 * @param int $callId
	 * @param int $limit From 1 to MAX_LIMIT.
	 * @return Result Successful data contains userIds: int[], including an empty list.
	 * @throws SqlQueryException
	 */
	public function getJoinedUserIds(int $callId, int $limit): Result
	{
		$result = new Result();
		if ($limit < 1 || $limit > self::MAX_LIMIT)
		{
			return $result->addError(new Error(
				'The participant limit must be between 1 and ' . self::MAX_LIMIT,
				self::ERROR_INVALID_LIMIT,
				['parameter' => 'limit', 'min' => 1, 'max' => self::MAX_LIMIT],
			));
		}
		if ($callId <= 0)
		{
			return $result->setData(['userIds' => []]);
		}

		$users = CallUserTable::query()
			->setSelect(['USER_ID'])
			->where('CALL_ID', $callId)
			->where(Query::filter()->logic('or')->whereNotNull('FIRST_JOINED')->where('STATE', CallUser::STATE_READY))
			->setGroup(['USER_ID'])
			->setOrder(['USER_ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return $result->setData([
			'userIds' => array_map(static fn(array $user): int => (int)$user['USER_ID'], $users),
		]);
	}

	/**
	 * @param int[] $callIds
	 *
	 * @return array<int, CallUserDto[]>
	 */
	private function getUsersByCall(array $callIds): array
	{
		$users = CallUserTable::query()
			->setSelect(['CALL_ID', 'USER_ID', 'STATE', 'FIRST_JOINED', 'LAST_SEEN'])
			->whereIn('CALL_ID', $callIds)
			->setOrder(['CALL_ID' => 'ASC', 'USER_ID' => 'ASC'])
			->exec()
		;

		$usersByCall = [];
		while ($user = $users->fetch())
		{
			$usersByCall[(int)$user['CALL_ID']][] = new CallUserDto(
				userId: (int)$user['USER_ID'],
				state: (string)$user['STATE'],
				firstJoined: $user['FIRST_JOINED'],
				lastSeen: $user['LAST_SEEN'],
			);
		}

		return $usersByCall;
	}
}
