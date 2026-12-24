<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Enum\MessageVoteValue;
use Bitrix\AiAssistant\Core\Model\MessageVoteTable;
use Bitrix\AiAssistant\Core\Model\MessageVoteSyncTable;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Type\DateTime;

class MessageVoteSyncRepository
{
	public function __construct(
		private readonly Connection $connection,
	)
	{
	}

	public function lockPair(int $messageId, int $userId): ?array
	{
		$now = DateTime::createFromPhp(new \DateTime('now', new \DateTimeZone('UTC')));
		$vote = MessageVoteTable::getByPrimary(['MESSAGE_ID' => $messageId, 'USER_ID' => $userId])->fetch();
		$insertFields = [
			'MESSAGE_ID' => $messageId,
			'USER_ID' => $userId,
			'GENERATION' => 0,
			'ACK_GENERATION' => 0,
			'SYNC_STATUS' => 'not_applicable',
			'ATTEMPT_COUNT' => 0,
			'FIRST_PENDING_AT' => $now,
			'TRACE_ID' => $vote['TRACE_ID'] ?? null,
			'PORTAL_BASE_URL' => $vote['PORTAL_BASE_URL'] ?? null,
			'SCORE_TIMESTAMP' => $vote['SCORE_TIMESTAMP'] ?? null,
		];
		$sqlHelper = $this->connection->getSqlHelper();
		[$fields, $values] = $sqlHelper->prepareInsert(MessageVoteSyncTable::getTableName(), $insertFields);
		$this->connection->queryExecute(
			$sqlHelper->getInsertIgnore(
				MessageVoteSyncTable::getTableName(),
				" ({$fields})",
				" VALUES ({$values})",
			),
		);

		return $this->selectLockedPair($messageId, $userId);
	}

	public function lockExistingPair(int $messageId, int $userId): ?array
	{
		$syncTable = MessageVoteSyncTable::getTableName();
		$voteTable = MessageVoteTable::getTableName();
		$sqlHelper = $this->connection->getSqlHelper();
		$now = $sqlHelper->getCurrentDateTimeFunction();
		$fields = ' (MESSAGE_ID, USER_ID, GENERATION, ACK_GENERATION, SYNC_STATUS,'
			. ' ATTEMPT_COUNT, FIRST_PENDING_AT, TRACE_ID, PORTAL_BASE_URL, SCORE_TIMESTAMP)';
		$select = " SELECT MESSAGE_ID, USER_ID, 0, 0, 'not_applicable', 0, {$now},"
			. " TRACE_ID, PORTAL_BASE_URL, SCORE_TIMESTAMP FROM {$voteTable}"
			. " WHERE MESSAGE_ID = {$messageId} AND USER_ID = {$userId}"
			. $this->deliveredVoteCondition();
		$this->connection->queryExecute($sqlHelper->getInsertIgnore($syncTable, $fields, $select));

		return $this->selectLockedPair($messageId, $userId);
	}

	public function lockSyncPair(int $messageId, int $userId): ?array
	{
		return $this->selectLockedPair($messageId, $userId);
	}

	private function selectLockedPair(int $messageId, int $userId): ?array
	{
		$row = $this->connection->query(
			'SELECT GENERATION, DESIRED_VALUE, TRACE_ID, PORTAL_BASE_URL, SCORE_TIMESTAMP,'
			. ' WRITE_REQUESTED_AT, WRITE_SCORE_TIMESTAMP,'
			. ' DELETE_REQUESTED_AT, LEASE_UNTIL FROM b_aiassistant_message_vote_sync'
			. ' WHERE MESSAGE_ID = ' . $messageId . ' AND USER_ID = ' . $userId . ' FOR UPDATE',
		)->fetch();
		if (!$row)
		{
			return null;
		}
		foreach (['SCORE_TIMESTAMP', 'WRITE_REQUESTED_AT', 'WRITE_SCORE_TIMESTAMP', 'DELETE_REQUESTED_AT', 'LEASE_UNTIL'] as $field)
		{
			if ($row[$field] instanceof DateTime || $row[$field] instanceof \DateTimeInterface)
			{
				$row[$field] = gmdate('Y-m-d H:i:s', $row[$field]->getTimestamp());
			}
		}

		return $row;
	}

	public function queueRemovalsForMessage(
		int $messageId,
		bool $createMissingRows = true,
		?string $fallbackTraceId = null,
		?string $fallbackPortalBaseUrl = null,
	): void
	{
		$syncTable = MessageVoteSyncTable::getTableName();
		$voteTable = MessageVoteTable::getTableName();
		$sqlHelper = $this->connection->getSqlHelper();
		$now = $sqlHelper->getCurrentDateTimeFunction();
		$fields = ' (MESSAGE_ID, USER_ID, GENERATION, ACK_GENERATION, DESIRED_VALUE,'
			. ' TRACE_ID, PORTAL_BASE_URL, SCORE_TIMESTAMP, WRITE_REQUESTED_AT, WRITE_SCORE_TIMESTAMP,'
			. ' DELETE_REQUESTED_AT, SYNC_STATUS, ATTEMPT_COUNT, FIRST_PENDING_AT, NEXT_ATTEMPT_AT,'
			. ' LEASE_UNTIL, LAST_ERROR_CODE)';
		$fallbackTraceSql = $fallbackTraceId === null
			? 'NULL'
			: "'" . $sqlHelper->forSql($fallbackTraceId) . "'";
		$fallbackPortalSql = $fallbackPortalBaseUrl === null
			? 'NULL'
			: "'" . $sqlHelper->forSql($fallbackPortalBaseUrl) . "'";
		$effectiveVoteTraceId = "COALESCE(TRACE_ID, {$fallbackTraceSql})";
		$effectiveVotePortalBaseUrl = "COALESCE(PORTAL_BASE_URL, {$fallbackPortalSql})";
		$select = " SELECT MESSAGE_ID, USER_ID, 0, 0, NULL, {$effectiveVoteTraceId},"
			. " {$effectiveVotePortalBaseUrl}, SCORE_TIMESTAMP,"
			. " NULL, NULL, NULL, 'not_applicable', 0, {$now}, NULL, NULL, NULL"
			. " FROM {$voteTable} WHERE MESSAGE_ID = {$messageId}";
		if (!$createMissingRows)
		{
			$select .= $this->deliveredVoteCondition();
		}
		$this->connection->queryExecute($sqlHelper->getInsertIgnore($syncTable, $fields, $select));

		$voteTraceId = "(SELECT V.TRACE_ID FROM {$voteTable} V"
			. " WHERE V.MESSAGE_ID = {$syncTable}.MESSAGE_ID AND V.USER_ID = {$syncTable}.USER_ID)";
		$votePortalBaseUrl = "(SELECT V.PORTAL_BASE_URL FROM {$voteTable} V"
			. " WHERE V.MESSAGE_ID = {$syncTable}.MESSAGE_ID AND V.USER_ID = {$syncTable}.USER_ID)";
		$voteScoreTimestamp = "(SELECT V.SCORE_TIMESTAMP FROM {$voteTable} V"
			. " WHERE V.MESSAGE_ID = {$syncTable}.MESSAGE_ID AND V.USER_ID = {$syncTable}.USER_ID)";
		$effectiveTraceId = "COALESCE({$syncTable}.TRACE_ID, {$voteTraceId}, {$fallbackTraceSql})";
		$effectivePortalBaseUrl = "COALESCE({$syncTable}.PORTAL_BASE_URL,"
			. " {$votePortalBaseUrl}, {$fallbackPortalSql})";
		$this->connection->queryExecute(
			"UPDATE {$syncTable} SET"
			. ' GENERATION = GENERATION + 1,'
			. ' DESIRED_VALUE = NULL,'
			. " TRACE_ID = {$effectiveTraceId},"
			. " PORTAL_BASE_URL = {$effectivePortalBaseUrl},"
			. " SCORE_TIMESTAMP = COALESCE({$syncTable}.SCORE_TIMESTAMP, {$voteScoreTimestamp}),"
			. ' WRITE_SCORE_TIMESTAMP = CASE WHEN WRITE_REQUESTED_AT IS NOT NULL'
			. ' THEN COALESCE(WRITE_SCORE_TIMESTAMP, SCORE_TIMESTAMP) ELSE NULL END,'
			. " SYNC_STATUS = 'pending',"
			. ' ATTEMPT_COUNT = 0,'
			. " FIRST_PENDING_AT = {$now},"
			. " NEXT_ATTEMPT_AT = {$now},"
			. " LAST_ERROR_CODE = CASE WHEN {$effectiveTraceId} IS NULL OR {$effectiveTraceId} = ''"
			. " THEN 'TRACE_NOT_AVAILABLE' ELSE NULL END"
			. " WHERE {$syncTable}.MESSAGE_ID = {$messageId}"
			. " AND EXISTS (SELECT 1 FROM {$voteTable} V"
			. " WHERE V.MESSAGE_ID = {$syncTable}.MESSAGE_ID AND V.USER_ID = {$syncTable}.USER_ID)",
		);
	}

	private function deliveredVoteCondition(): string
	{
		return " AND TRACE_ID IS NOT NULL AND TRACE_ID <> ''"
			. " AND PORTAL_BASE_URL IS NOT NULL AND PORTAL_BASE_URL <> ''"
			. ' AND SCORE_TIMESTAMP IS NOT NULL';
	}

	public function recordChange(
		int $messageId,
		int $userId,
		array $row,
		?MessageVoteValue $vote,
		?string $traceId,
		string $portalBaseUrl,
		bool $hadVote,
	): bool
	{
		$now = DateTime::createFromPhp(new \DateTime('now', new \DateTimeZone('UTC')));

		$effectiveTraceId = $traceId ?? $row['TRACE_ID'];
		$effectivePortalBaseUrl = $traceId !== null || !$row['PORTAL_BASE_URL']
			? $portalBaseUrl
			: $row['PORTAL_BASE_URL'];
		$writeTimestamp = $row['WRITE_REQUESTED_AT']
			? ($row['WRITE_SCORE_TIMESTAMP'] ?? $row['SCORE_TIMESTAMP'])
			: null;
		$timestamp = $row['SCORE_TIMESTAMP']
			? DateTime::createFromPhp(new \DateTime($row['SCORE_TIMESTAMP'], new \DateTimeZone('UTC')))
			: null;
		if ($vote !== null && $timestamp)
		{
			$timestamp = DateTime::createFromPhp(new \DateTime(
				'@' . max($now->getTimestamp(), $timestamp->getTimestamp() + 1),
			));
		}
		elseif (!$timestamp && !$hadVote && $vote !== null)
		{
			$timestamp = $now;
		}
		$result = MessageVoteSyncTable::update(
			['MESSAGE_ID' => $messageId, 'USER_ID' => $userId],
			[
				'GENERATION' => (int)$row['GENERATION'] + 1,
				'DESIRED_VALUE' => $vote?->value,
				'TRACE_ID' => $effectiveTraceId,
				'PORTAL_BASE_URL' => $effectivePortalBaseUrl,
				'SCORE_TIMESTAMP' => $timestamp,
				'WRITE_REQUESTED_AT' => $row['WRITE_REQUESTED_AT']
					? DateTime::createFromPhp(new \DateTime($row['WRITE_REQUESTED_AT'], new \DateTimeZone('UTC')))
					: null,
				'WRITE_SCORE_TIMESTAMP' => $writeTimestamp
					? DateTime::createFromPhp(new \DateTime($writeTimestamp, new \DateTimeZone('UTC')))
					: null,
				'DELETE_REQUESTED_AT' => $row['DELETE_REQUESTED_AT']
					? DateTime::createFromPhp(new \DateTime($row['DELETE_REQUESTED_AT'], new \DateTimeZone('UTC')))
					: null,
				'SYNC_STATUS' => 'pending',
				'ATTEMPT_COUNT' => 0,
				'FIRST_PENDING_AT' => $now,
				'NEXT_ATTEMPT_AT' => $now,
				'LEASE_UNTIL' => $row['LEASE_UNTIL']
					? DateTime::createFromPhp(new \DateTime($row['LEASE_UNTIL'], new \DateTimeZone('UTC')))
					: null,
				'LAST_ERROR_CODE' => $effectiveTraceId ? null : 'TRACE_NOT_AVAILABLE',
			],
		);

		return $result->isSuccess();
	}
}
