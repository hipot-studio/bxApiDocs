<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

final class ProblemMailboxStateService
{
	private const PROBLEM_STATUS_VALUE = 'Y';
	private const SYNC_STATUS_SUCCESS_VALUE = '1';
	private const SYNC_STATUS_FAILURE_VALUE = '0';

	/**
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	public function setDefaultSyncData(int $mailboxId): array
	{
		return $this->setSyncStatus($mailboxId, true, 0);
	}

	public function setSyncStartedData(int $mailboxId, ?int $time = null): void
	{
		$this->saveSyncStatus($mailboxId, true, $this->normalizeTimestamp($time));
	}

	/**
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	public function setSyncStatus(int $mailboxId, bool $isSuccess, ?int $time = null): array
	{
		$this->saveSyncStatus($mailboxId, $isSuccess, $this->normalizeTimestamp($time));

		if ($isSuccess)
		{
			return $this->markConnectionRecovered($mailboxId);
		}

		return $this->getCurrentTransitionResult($mailboxId);
	}

	/**
	 * The outcome of a synchronization pass, recorded only while the mailbox has recorded no state since the
	 * pass started. A pass that lost its lease may finish after the new holder has recorded a failure: that
	 * record is newer than the start of the pass, and nothing of it is touched. The check is the condition
	 * of the update itself, not a read before it, so there is no gap between the two.
	 *
	 * @param int $startedAt When the pass recorded its start ({@see setSyncStartedData()}).
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}|null Null when a newer state
	 *     of the mailbox exists and nothing was recorded.
	 */
	public function setSyncStatusOfPass(int $mailboxId, bool $isSuccess, int $startedAt, ?int $time = null): ?array
	{
		$since = DateTime::createFromTimestamp($startedAt);

		if (!$this->saveSyncStatusRecordedBy($mailboxId, $isSuccess, $this->normalizeTimestamp($time), $since))
		{
			return null;
		}

		if (!$isSuccess)
		{
			return $this->getCurrentTransitionResult($mailboxId);
		}

		$wasProblem = $this->isProblemMailbox($mailboxId);
		foreach ([
			MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
			MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME,
		] as $propertyName)
		{
			MailEntityOptionsTable::deleteList(
				$this->getMailboxOptionFilter($mailboxId, $propertyName) + ['<DATE_INSERT' => $since],
			);
		}

		return self::buildTransitionResult($wasProblem, $this->isProblemMailbox($mailboxId));
	}

	/**
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	public function registerFailedConnectionAttempt(int $mailboxId, ?DateTime $attemptDate = null): array
	{
		$attemptDate ??= new DateTime();

		$previousAttempt = $this->getMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
		);
		$attemptCount = (int)($previousAttempt['VALUE'] ?? 0);
		$wasProblem = $this->isProblemMailbox($mailboxId);

		if ($attemptCount === 0)
		{
			$attemptCount = 1;
			$this->saveMailboxOption(
				$mailboxId,
				MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
				(string)$attemptCount,
				$attemptDate,
			);
		}
		elseif ($this->shouldIncreaseAttemptCount($previousAttempt['DATE_INSERT'] ?? null, $attemptDate))
		{
			$attemptCount++;
			$this->saveMailboxOption(
				$mailboxId,
				MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
				(string)$attemptCount,
				$attemptDate,
			);
		}

		if ($wasProblem && $attemptCount < MailboxSyncManager::MAX_CONNECTION_ATTEMPTS_BEFORE_UNAVAILABLE)
		{
			$attemptCount = MailboxSyncManager::MAX_CONNECTION_ATTEMPTS_BEFORE_UNAVAILABLE;
			$this->saveMailboxOption(
				$mailboxId,
				MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
				(string)$attemptCount,
				$attemptDate,
			);
		}

		$isProblem = $wasProblem || $attemptCount >= MailboxSyncManager::MAX_CONNECTION_ATTEMPTS_BEFORE_UNAVAILABLE;
		$this->syncProblemStatus($mailboxId, $isProblem, $attemptDate);

		return self::buildTransitionResult($wasProblem, $isProblem);
	}

	/**
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	public function markConnectionRecovered(int $mailboxId): array
	{
		$wasProblem = $this->isProblemMailbox($mailboxId);

		$this->deleteMailboxOption($mailboxId, MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME);
		$this->deleteMailboxOption($mailboxId, MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME);

		return self::buildTransitionResult($wasProblem, false);
	}

	/**
	 * Puts the mailbox into the problem status at once, as three failed synchronizations would: the
	 * source is known to refuse it, so there is nothing to wait for.
	 *
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	public function markConnectionUnavailable(int $mailboxId): array
	{
		$wasProblem = $this->isProblemMailbox($mailboxId);
		$now = new DateTime();

		$this->saveSyncStatus($mailboxId, false, $now->getTimestamp());
		$this->saveMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
			(string)MailboxSyncManager::MAX_CONNECTION_ATTEMPTS_BEFORE_UNAVAILABLE,
			$now,
		);
		$this->syncProblemStatus($mailboxId, true, $now);

		return self::buildTransitionResult($wasProblem, true);
	}

	/**
	 * Takes away the failed connection attempts and the problem status of the mailbox, and only
	 * them: the state of its synchronization stays for the next pass to write. Unlike
	 * markConnectionRecovered() the result says whether the state is really gone.
	 *
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool, cleared: bool}
	 */
	public function clearConnectionProblem(int $mailboxId): array
	{
		$transitionResult = $this->markConnectionRecovered($mailboxId);
		$cleared = !$this->hasProblemStatus($mailboxId) && $this->getConnectErrorAttemptCount($mailboxId) === 0;

		return $transitionResult + ['cleared' => $cleared];
	}

	/**
	 * When the mailbox last recorded a state of its synchronization: the mark a started
	 * and a finished pass both move. A pure read, so a caller may take a snapshot of it
	 * before a pass and tell a pass that ran from one that refused to start.
	 *
	 * @return int|null Null when the mailbox has never recorded such a state.
	 */
	public function getSyncStatusTime(int $mailboxId): ?int
	{
		$syncStatus = $this->getMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::SYNC_STATUS_PROPERTY_NAME,
			['DATE_INSERT'],
		);

		$recordedAt = $syncStatus['DATE_INSERT'] ?? null;

		return $recordedAt instanceof DateTime ? $recordedAt->getTimestamp() : null;
	}

	public function isProblemMailbox(int $mailboxId): bool
	{
		if ($this->hasProblemStatus($mailboxId))
		{
			return true;
		}

		return $this->getConnectErrorAttemptCount($mailboxId)
			>= MailboxSyncManager::MAX_CONNECTION_ATTEMPTS_BEFORE_UNAVAILABLE;
	}

	/**
	 * Both answers a live check of the connection needs, from one read of the attempt row: whether the
	 * mailbox is already known to be unavailable, and whether it is time to try again. The count of the
	 * attempts and the moment of the last one share a row, so asking the two questions apart read that
	 * row twice. A mailbox already known to be unavailable is never due: only an explicit sync clears
	 * a raised problem status, so the attempt row is not even read for it.
	 *
	 * @return array{isProblem: bool, isAttemptDue: bool}
	 */
	public function getConnectionCheckState(int $mailboxId, ?DateTime $checkedAt = null): array
	{
		if ($this->hasProblemStatus($mailboxId))
		{
			return [
				'isProblem' => true,
				'isAttemptDue' => false,
			];
		}

		$lastAttempt = $this->getMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
		);

		return [
			'isProblem' => (int)($lastAttempt['VALUE'] ?? 0)
				>= MailboxSyncManager::MAX_CONNECTION_ATTEMPTS_BEFORE_UNAVAILABLE,
			'isAttemptDue' => $this->shouldIncreaseAttemptCount(
				$lastAttempt['DATE_INSERT'] ?? null,
				$checkedAt ?? new DateTime(),
			),
		];
	}

	private function hasProblemStatus(int $mailboxId): bool
	{
		$problemStatus = $this->getMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME,
		);

		return ($problemStatus['VALUE'] ?? null) === self::PROBLEM_STATUS_VALUE;
	}

	/**
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	private function getCurrentTransitionResult(int $mailboxId): array
	{
		$isProblem = $this->isProblemMailbox($mailboxId);

		return self::buildTransitionResult($isProblem, $isProblem);
	}

	private function getConnectErrorAttemptCount(int $mailboxId): int
	{
		$connectError = $this->getMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::CONNECT_ERROR_ATTEMPT_COUNT_PROPERTY_NAME,
			['VALUE'],
		);

		return (int)($connectError['VALUE'] ?? 0);
	}

	private function saveSyncStatus(int $mailboxId, bool $isSuccess, int $timestamp): void
	{
		$this->saveMailboxOption(
			$mailboxId,
			MailEntityOptionsTable::SYNC_STATUS_PROPERTY_NAME,
			$isSuccess ? self::SYNC_STATUS_SUCCESS_VALUE : self::SYNC_STATUS_FAILURE_VALUE,
			DateTime::createFromTimestamp($timestamp),
		);
	}

	private function syncProblemStatus(int $mailboxId, bool $isProblem, DateTime $attemptDate): void
	{
		if ($isProblem)
		{
			$this->saveMailboxOption(
				$mailboxId,
				MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME,
				self::PROBLEM_STATUS_VALUE,
				$attemptDate,
			);

			return;
		}

		$this->deleteMailboxOption($mailboxId, MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME);
	}

	private function saveMailboxOption(
		int $mailboxId,
		string $propertyName,
		string $value,
		DateTime $dateInsert,
	): void
	{
		$primary = [
			'MAILBOX_ID' => $mailboxId,
			'ENTITY_TYPE' => MailEntityOptionsTable::MAILBOX_TYPE_NAME,
			'ENTITY_ID' => $mailboxId,
			'PROPERTY_NAME' => $propertyName,
		];

		if (MailEntityOptionsTable::getCount($this->getMailboxOptionFilter($mailboxId, $propertyName)) > 0)
		{
			MailEntityOptionsTable::update(
				$primary,
				[
					'DATE_INSERT' => $dateInsert,
					'VALUE' => $value,
				],
			);

			return;
		}

		MailEntityOptionsTable::insertIgnore(
			$mailboxId,
			$mailboxId,
			MailEntityOptionsTable::MAILBOX_TYPE_NAME,
			$propertyName,
			$value,
			$dateInsert,
		);
	}

	/**
	 * Writes the status unless the stored one was recorded after $since: one conditional update, its
	 * affected rows tell the outcome. A mailbox without a stored status gets its first one.
	 */
	private function saveSyncStatusRecordedBy(int $mailboxId, bool $isSuccess, int $timestamp, DateTime $since): bool
	{
		$propertyName = MailEntityOptionsTable::SYNC_STATUS_PROPERTY_NAME;
		$entity = MailEntityOptionsTable::getEntity();
		$connection = $entity->getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$connection->queryExecute(sprintf(
			"UPDATE %s SET VALUE = '%s', DATE_INSERT = %s WHERE %s",
			$sqlHelper->quote($entity->getDbTableName()),
			$isSuccess ? self::SYNC_STATUS_SUCCESS_VALUE : self::SYNC_STATUS_FAILURE_VALUE,
			$sqlHelper->convertToDbDateTime(DateTime::createFromTimestamp($timestamp)),
			Query::buildFilterSql(
				$entity,
				$this->getMailboxOptionFilter($mailboxId, $propertyName) + [$this->getReplaceableStatusFilter($since)],
			),
		));
		$written = $connection->getAffectedRowsCount() > 0;
		MailEntityOptionsTable::invalidateMailboxOptionCache($mailboxId, $propertyName);

		if ($written)
		{
			return true;
		}

		// Zero rows: a newer status, no status at all, or the very same values (MySQL counts changed rows)
		$stored = $this->getMailboxOption($mailboxId, $propertyName);
		if ($stored === null)
		{
			$this->saveSyncStatus($mailboxId, $isSuccess, $timestamp);

			return true;
		}

		$storedAt = $stored['DATE_INSERT'] ?? null;
		if (!$storedAt instanceof DateTime)
		{
			return false;
		}

		return $storedAt->getTimestamp() < $since->getTimestamp()
			|| ($storedAt->getTimestamp() === $since->getTimestamp() && $stored['VALUE'] === self::SYNC_STATUS_SUCCESS_VALUE);
	}

	/**
	 * A status older than the start of the pass, or the one of its own second that only says a pass started.
	 * A failure stamped with that second came from another pass after this one started: seconds cannot order
	 * the two, and the failure is the one not to lose.
	 */
	private function getReplaceableStatusFilter(DateTime $since): array
	{
		return [
			'LOGIC' => 'OR',
			['<DATE_INSERT' => $since],
			['=DATE_INSERT' => $since, '=VALUE' => self::SYNC_STATUS_SUCCESS_VALUE],
		];
	}

	private function deleteMailboxOption(int $mailboxId, string $propertyName): void
	{
		MailEntityOptionsTable::deleteList($this->getMailboxOptionFilter($mailboxId, $propertyName));
	}

	private function getMailboxOption(
		int $mailboxId,
		string $propertyName,
		array $select = ['DATE_INSERT', 'VALUE'],
	): ?array
	{
		return MailEntityOptionsTable::getRow([
			'select' => $select,
			'filter' => $this->getMailboxOptionFilter($mailboxId, $propertyName),
		]);
	}

	private function getMailboxOptionFilter(int $mailboxId, string $propertyName): array
	{
		return [
			'=MAILBOX_ID' => $mailboxId,
			'=ENTITY_TYPE' => MailEntityOptionsTable::MAILBOX_TYPE_NAME,
			'=ENTITY_ID' => $mailboxId,
			'=PROPERTY_NAME' => $propertyName,
		];
	}

	private function normalizeTimestamp(?int $time): int
	{
		return $time !== null && $time >= 0
			? $time
			: time();
	}

	private function shouldIncreaseAttemptCount(?DateTime $lastAttempt, DateTime $currentAttempt): bool
	{
		if ($lastAttempt === null)
		{
			return true;
		}

		return ($currentAttempt->getTimestamp() - $lastAttempt->getTimestamp())
			>= MailboxSyncManager::MIN_INTERVAL_BETWEEN_CONNECTION_ATTEMPTS;
	}

	/**
	 * @return array{wasProblem: bool, isProblem: bool, stateChanged: bool}
	 */
	private static function buildTransitionResult(bool $wasProblem, bool $isProblem): array
	{
		return [
			'wasProblem' => $wasProblem,
			'isProblem' => $isProblem,
			'stateChanged' => $wasProblem !== $isProblem,
		];
	}
}
