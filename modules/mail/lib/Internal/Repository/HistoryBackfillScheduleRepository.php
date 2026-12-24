<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Repository;

use Bitrix\Mail\Internal\Service\HistoryBackfill\ScheduleState;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;

/**
 * Stored schedule of the stretched start of the history processing: one option of the module.
 */
class HistoryBackfillScheduleRepository
{
	private const MODULE_ID = 'mail';
	private const OPTION_NAME = 'history_backfill_schedule';
	private const LOCK_NAME = 'mail_history_backfill_anchor';
	private const LOCK_TIMEOUT = 10;

	public function load(): ?ScheduleState
	{
		return $this->decode((string)Option::get(self::MODULE_ID, self::OPTION_NAME, ''));
	}

	public function save(ScheduleState $state): void
	{
		Option::set(self::MODULE_ID, self::OPTION_NAME, $state->toJson());
	}

	/**
	 * Fixes the anchor, the mark «portal without mailboxes» and W of the anchor once; a stored schedule is
	 * returned untouched. The mark depends only on active IMAP mailboxes.
	 *
	 * @param \Closure(ScheduleState): ScheduleState|null $beforeSave what the caller observes at once, so the
	 *     anchor and that observation are one write
	 */
	public function fixAnchorIfAbsent(int $now, int $wSeconds, ?\Closure $beforeSave = null): ScheduleState
	{
		$stored = $this->load();
		if ($stored !== null)
		{
			return $stored;
		}

		$connection = Application::getConnection();
		if (!$connection->lock(self::LOCK_NAME, self::LOCK_TIMEOUT))
		{
			// Another process is fixing the anchor right now: the next call reads what it has written.
			return $this->readStoredBypassingCache() ?? $this->build($now, $wSeconds);
		}

		try
		{
			$stored = $this->readStoredBypassingCache();
			if ($stored !== null)
			{
				return $stored;
			}

			$state = $this->build($now, $wSeconds);
			if ($beforeSave !== null)
			{
				$state = $beforeSave($state);
			}
			$this->save($state);

			return $state;
		}
		finally
		{
			$connection->unlock(self::LOCK_NAME);
		}
	}

	public function hasActiveImapMailbox(): bool
	{
		$row = MailboxTable::query()
			->setSelect(['ID'])
			->where('ACTIVE', 'Y')
			->where('SERVER_TYPE', 'imap')
			->setLimit(1)
			->fetch()
		;

		return $row !== false && $row !== null;
	}

	private function build(int $now, int $wSeconds): ScheduleState
	{
		return new ScheduleState(
			anchor: $now,
			noMailboxes: !$this->hasActiveImapMailbox(),
			wAnchor: max(1, $wSeconds),
		);
	}

	private function readStoredBypassingCache(): ?ScheduleState
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$row = $connection->query(
			'SELECT VALUE FROM b_option'
			. " WHERE MODULE_ID = '" . $sqlHelper->forSql(self::MODULE_ID) . "'"
			. " AND NAME = '" . $sqlHelper->forSql(self::OPTION_NAME) . "'"
		)->fetch();

		return $row ? $this->decode((string)$row['VALUE']) : null;
	}

	private function decode(string $value): ?ScheduleState
	{
		return $value === '' ? null : ScheduleState::fromJson($value);
	}
}
