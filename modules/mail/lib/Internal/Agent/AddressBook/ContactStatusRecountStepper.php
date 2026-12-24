<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Agent\AddressBook;

use Bitrix\Mail\Internal\Repository\AddressBook\ContactMailboxLinkRepository;
use Bitrix\Mail\Internal\Service\AddressBook\SentHistoryCollector;
use Bitrix\Mail\Internals\MailContactMailboxTable;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Features\AddressBookRecountFeature;
use Bitrix\Mail\Public\Features\AddressBookTouchesFeature;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Update\Stepper;

/**
 * One-time recalculation of the address book visibility over the history, mailbox owner by owner, as a mark and
 * sweep in the contacts table itself: the visible contacts of the owner, except the ones added by hand, are marked
 * RECOUNTING; the addressees of the letters the owner has sent from own mailboxes are made ACTIVE again portion by
 * portion, and every contact of the owner found among them is linked with the mailbox the letter left from; the
 * contacts still marked at the end become COLLECTED. A touch until the end makes a contact TOUCHED,
 * which the mark spares: the letter of the touch may lie outside the history read, e.g. in a shared mailbox. A marked
 * contact stays visible, so an interrupted recalculation hides nothing by mistake. The state holds
 * cursors only. The contacts of an owner are walked up to the last id the book had when the owner was started:
 * a contact added later is visible or hidden by the way it came, and the cursor never scans past the book.
 *
 * After the last owner the contacts left marked by an earlier, interrupted pass (their owners have no mailbox any
 * more) and the touched ones are made ACTIVE portion by portion, so that the readers may filter by the ACTIVE status
 * alone once the recalculation is done. A touch that read the recalculation unfinished may still write TOUCHED behind
 * that pass, so one more pass over the touched contacts follows the done mark, and only its end sets the settled mark.
 * A done mark without the settled one always resumes with that pass.
 *
 * The update binds it on all the portals at once, so the pace is bounded per portal, see
 * {@see ContactRecountSettings}: one agent call makes one step that writes a limited number of rows of the contacts
 * and of their links with the mailboxes together, the next call
 * waits a pause long enough to keep the rate of the window, and every portal starts at its own moment spread over
 * the window of the start by the identifier of the portal. While {@see AddressBookRecountFeature} is off nothing is
 * written, the cursors stay, and the agent looks again in an hour; the time closed before the start moves the start.
 */
final class ContactStatusRecountStepper extends Stepper
{
	public const DONE_OPTION = 'contact_status_recount_done';
	/** Set when the pass after the done mark is over: no TOUCHED contact is left to the recalculation. */
	public const SETTLED_OPTION = 'contact_status_recount_settled';
	public const EMAIL_BATCH = 500;
	/** Rows of the contacts table read by one query of the final release of the marks. */
	public const RELEASE_BATCH = 5000;
	/**
	 * Contacts of each status one query compares ignoring the case looks at: no index serves the folded address,
	 * so the book of the owner is read window by window.
	 */
	public const FOLD_WINDOW = 5000;
	/** Time one step may take besides its limits of rows and letters. */
	private const STEP_SECONDS = 1.0;
	private const START_SALT = 'mail.contact_recount|';
	private const CRC32_RANGE = 4294967296;

	/**
	 * An addressee of a sent letter is shown again, and so is one the automatic collection hid: e.g. a letter sent
	 * from another mail client was synchronized after the update and collected its addressees hidden.
	 */
	private const REACTIVATED_STATUSES = [MailContactTable::STATUS_RECOUNTING, MailContactTable::STATUS_COLLECTED];
	/** Any contact of the owner the sent letters name is linked with their mailbox, a hand-made one included. */
	private const LINKED_STATUSES = [
		MailContactTable::STATUS_ACTIVE,
		MailContactTable::STATUS_TOUCHED,
		MailContactTable::STATUS_RECOUNTING,
		MailContactTable::STATUS_COLLECTED,
	];

	private const PHASE_MARK = 'mark';
	private const PHASE_COLLECT = 'collect';
	private const PHASE_SWEEP = 'sweep';
	private const PHASE_RELEASE = 'release';
	private const PHASE_SETTLE = 'settle';

	protected static $moduleId = 'mail';

	private readonly SentHistoryCollector $collector;
	private readonly ContactMailboxLinkRepository $linkRepository;
	private readonly bool $caseFoldedByCollation;
	private readonly int $foldWindow;
	private int $lastDelay = 0;
	/** Rows of the contacts and their links the current step may write. */
	private int $stepRows = 0;
	/** Rows of the contacts and their links the current step has written. */
	private int $rows = 0;
	private float $deadline = 0.0;
	/** Sent letters the current step has read. */
	private int $read = 0;

	/**
	 * @param ContactRecountSettings|null $settings By default read from the options on each step.
	 * @param bool|null $caseFoldedByCollation Whether the engine compares the addresses ignoring the case; by
	 *                                         default it is told by the connection.
	 * @param \Closure(): int|null $clock Current Unix time.
	 * @param string|null $portalId The identifier that places the portal within the window of the start.
	 * @param int|null $foldWindow Contacts of each status one query compares ignoring the case looks at.
	 */
	public function __construct(
		?SentHistoryCollector $collector = null,
		private readonly ?ContactRecountSettings $settings = null,
		?bool $caseFoldedByCollation = null,
		private readonly ?\Closure $clock = null,
		private readonly ?string $portalId = null,
		?int $foldWindow = null,
		?ContactMailboxLinkRepository $linkRepository = null,
	)
	{
		$this->collector = $collector ?? new SentHistoryCollector();
		$this->linkRepository = $linkRepository ?? new ContactMailboxLinkRepository();
		$this->caseFoldedByCollation = $caseFoldedByCollation
			?? Application::getConnection() instanceof MysqlCommonConnection
		;
		$this->foldWindow = max(1, $foldWindow ?? self::FOLD_WINDOW);
	}

	/** Seconds the last call put off the next one by. */
	public function lastDelay(): int
	{
		return $this->lastDelay;
	}

	/**
	 * The touches written while the recalculation runs lock the row of the done mark, and setting the mark waits for
	 * them: the row has to exist before the mark is set. Only a missing row is stored: a cached absence of the mark
	 * may be stale, and the mark set by another hit is kept.
	 */
	public static function storeDoneMarkRow(): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$connection->queryExecute($sqlHelper->getInsertIgnore(
			'b_option',
			' (MODULE_ID, NAME, VALUE)',
			" VALUES ('" . self::$moduleId . "', '" . $sqlHelper->forSql(self::DONE_OPTION) . "', 'N')",
		));
	}

	public function execute(array &$option)
	{
		if (AddressBookTouchesFeature::isRecountSettled())
		{
			return self::FINISH_EXECUTION;
		}

		$settings = $this->settings ?? ContactRecountSettings::read();
		$now = $this->now();
		if (Feature::isDisabled(AddressBookRecountFeature::class))
		{
			if (empty($option['started']) && isset($option['anchor']))
			{
				$option['closedSince'] ??= $now;
			}

			return $this->delay(ContactRecountSettings::CHECK_INTERVAL);
		}

		if (isset($option['closedSince']))
		{
			$option['shift'] = (int)($option['shift'] ?? 0) + max(0, $now - (int)$option['closedSince']);
			unset($option['closedSince']);
		}

		if (empty($option['started']))
		{
			$option['anchor'] = (int)($option['anchor'] ?? $now);
			$untilStart = $this->startAt($option, $settings) - $now;
			if ($untilStart > 0)
			{
				return $this->delay(min($untilStart, ContactRecountSettings::CHECK_INTERVAL));
			}
			$option['started'] = true;
		}

		$pauseLeft = (int)($option['notBefore'] ?? 0) - $now;
		if ($pauseLeft > 0)
		{
			// The agent is periodic: after a gap of the agents it comes back sooner than the pause asks.
			return $this->delay($pauseLeft);
		}

		if (Option::get(self::$moduleId, self::DONE_OPTION, '') === '')
		{
			self::storeDoneMarkRow();
		}
		$this->initState($option);
		if (AddressBookTouchesFeature::isRecountDone() && $option['phase'] !== self::PHASE_SETTLE)
		{
			// The done mark outlived the state of the stepper: the flag was off or the hit broke off before the pass
			// after the mark was over.
			$option['phase'] = self::PHASE_SETTLE;
			$option['contactId'] = 0;
		}

		$startedAt = microtime(true);
		$finished = $this->step($option, $settings);
		$delay = $settings->nextDelay(microtime(true) - $startedAt, $this->rows);
		if ($finished)
		{
			$this->lastDelay = $delay;

			return self::FINISH_EXECUTION;
		}
		$option['notBefore'] = $now + $delay;

		return $this->delay($delay);
	}

	/**
	 * One step of the pass within the limits of rows, letters and time.
	 *
	 * @return bool Whether the recalculation is settled.
	 */
	private function step(array &$option, ContactRecountSettings $settings): bool
	{
		$this->stepRows = $settings->stepRows;
		$this->rows = 0;
		$this->read = 0;
		$this->deadline = microtime(true) + self::STEP_SECONDS;

		do
		{
			$rowLimit = $settings->stepRows - $this->rows;
			if ($option['phase'] === self::PHASE_SETTLE)
			{
				if ($this->releaseStep($option, [MailContactTable::STATUS_TOUCHED], $rowLimit))
				{
					Option::set(self::$moduleId, self::SETTLED_OPTION, 'Y');

					return true;
				}

				// One read of the table by the primary key per step: the pass over it is not hurried.
				return false;
			}

			if ($option['phase'] === self::PHASE_RELEASE)
			{
				$released = $this->releaseStep(
					$option,
					[MailContactTable::STATUS_RECOUNTING, MailContactTable::STATUS_TOUCHED],
					$rowLimit,
				);
				if ($released)
				{
					Option::set(self::$moduleId, self::DONE_OPTION, 'Y');
					$option['phase'] = self::PHASE_SETTLE;
					$option['contactId'] = 0;
				}

				return false;
			}

			if ($option['owner'] === 0 && !$this->startNextOwner($option))
			{
				$option['phase'] = self::PHASE_RELEASE;
				$option['contactId'] = 0;

				continue;
			}

			match ($option['phase'])
			{
				self::PHASE_MARK => $this->markStep($option, $rowLimit),
				self::PHASE_COLLECT => $this->collectStep($option, $settings->stepMessages - $this->read),
				default => $this->sweepStep($option, $rowLimit),
			};
		}
		while (
			$this->rows < $settings->stepRows
			&& $this->read < $settings->stepMessages
			&& microtime(true) < $this->deadline
		);

		return false;
	}

	/**
	 * The moment of the start of the portal: its share of the window after the anchor, moved by the time closed.
	 */
	private function startAt(array $option, ContactRecountSettings $settings): int
	{
		$share = crc32(self::START_SALT . $this->portalId()) / self::CRC32_RANGE;

		return (int)$option['anchor'] + (int)($option['shift'] ?? 0) + (int)floor($share * $settings->windowSeconds());
	}

	private function portalId(): string
	{
		if ($this->portalId !== null)
		{
			return $this->portalId;
		}

		if (Loader::includeModule('bitrix24') && class_exists(\CBitrix24::class))
		{
			$memberId = (string)\CBitrix24::getMemberId();
			if ($memberId !== '')
			{
				return $memberId;
			}
		}

		return (string)\CMain::GetServerUniqID();
	}

	private function delay(int $seconds): bool
	{
		$this->lastDelay = $seconds;
		// CAgent takes the delay of the next run from this global, as Main\Update\Stepper does.
		$GLOBALS['pPERIOD'] = $seconds;

		return self::CONTINUE_EXECUTION;
	}

	private function now(): int
	{
		return $this->clock === null ? time() : ($this->clock)();
	}

	private function initState(array &$option): void
	{
		$option['ownerId'] = (int)($option['ownerId'] ?? 0);
		$option['owner'] = (int)($option['owner'] ?? 0);
		$option['phase'] = (string)($option['phase'] ?? self::PHASE_MARK);
		$option['mailboxId'] = (int)($option['mailboxId'] ?? 0);
		$option['messageId'] = (int)($option['messageId'] ?? 0);
		$option['portion'] = (int)($option['portion'] ?? 0);
		$option['foldId'] = (int)($option['foldId'] ?? 0);
		$option['contactId'] = (int)($option['contactId'] ?? 0);
		$option['maxContactId'] = (int)($option['maxContactId'] ?? 0);
		$option['steps'] = (int)($option['steps'] ?? 0);
		if (!isset($option['lastOwnerId']))
		{
			// Users who get their first mailbox later have no history to recount.
			$option['lastOwnerId'] = $this->findLastOwnerId();
			$option['count'] = $this->countOwners($option['ownerId'], $option['lastOwnerId']);
		}
		$option['lastOwnerId'] = (int)$option['lastOwnerId'];
		$option['count'] = (int)($option['count'] ?? 0);
	}

	private function startNextOwner(array &$option): bool
	{
		$row = MailboxTable::query()
			->setSelect(['USER_ID'])
			->where('USER_ID', '>', $option['ownerId'])
			->where('USER_ID', '<=', $option['lastOwnerId'])
			->setOrder(['USER_ID' => 'ASC'])
			->setLimit(1)
			->exec()
			->fetch()
		;
		if (!$row)
		{
			return false;
		}

		$option['owner'] = (int)$row['USER_ID'];
		$this->resetOwnerCursors($option);

		return true;
	}

	/**
	 * Marks a portion of the visible contacts of the owner; contacts added by hand are never hidden.
	 */
	private function markStep(array &$option, int $limit): void
	{
		$this->rememberLastContactId($option);
		$ids = $this->findContactIds(
			$option['owner'],
			MailContactTable::STATUS_ACTIVE,
			$option['contactId'],
			$option['maxContactId'],
			true,
			$limit,
		);
		if ($ids === [])
		{
			$option['phase'] = self::PHASE_COLLECT;
			$option['mailboxId'] = $this->findNextMailboxId($option['owner'], 0);
			$option['messageId'] = 0;
			$option['contactId'] = 0;

			return;
		}

		$option['contactId'] = max($ids);
		$this->updateStatus(
			$option['owner'],
			MailContactTable::STATUS_ACTIVE,
			MailContactTable::STATUS_RECOUNTING,
			'ID IN (' . implode(', ', $ids) . ')'
			. " AND (ADDED_FROM IS NULL OR ADDED_FROM <> '"
			. $this->forSql(MailContactTable::ADDED_TYPE_MANUAL) . "')",
		);
	}

	/**
	 * Reads a portion of the sent letters of the current mailbox, makes their addressees visible again and links them
	 * with the mailbox. A portion whose addressees take more rows than the step may write is read again by the next
	 * step, with the same number of letters, until none of them is left hidden or unlinked.
	 */
	private function collectStep(array &$option, int $limit): void
	{
		if ($option['mailboxId'] === 0)
		{
			$option['phase'] = self::PHASE_SWEEP;
			$option['contactId'] = 0;

			return;
		}

		$limit = $option['portion'] > 0 ? $option['portion'] : $limit;
		$portion = $this->collector->collect($option['mailboxId'], $option['messageId'], $limit);
		$this->read += $limit;
		if ($portion['lastId'] <= $option['messageId'])
		{
			$option['mailboxId'] = $this->findNextMailboxId($option['owner'], $option['mailboxId']);
			$option['messageId'] = 0;
			$this->resetPortionCursors($option);

			return;
		}

		if (!$this->processAddressees($option, $portion['emails']))
		{
			$option['portion'] = $limit;

			return;
		}

		$option['messageId'] = (int)$portion['lastId'];
		$this->resetPortionCursors($option);
	}

	private function resetPortionCursors(array &$option): void
	{
		$option['portion'] = 0;
		$option['foldId'] = 0;
	}

	/**
	 * Hides a portion of the contacts still marked: the owner never sent to them and nobody touched them meanwhile.
	 */
	private function sweepStep(array &$option, int $limit): void
	{
		// The marks are set by the mark phase only, so none of them lies past the book the owner was started with.
		$this->rememberLastContactId($option);
		$ids = $this->findContactIds(
			$option['owner'],
			MailContactTable::STATUS_RECOUNTING,
			$option['contactId'],
			$option['maxContactId'],
			false,
			$limit,
		);
		if ($ids === [])
		{
			$this->finishOwner($option);

			return;
		}

		$option['contactId'] = max($ids);
		$this->updateStatus(
			$option['owner'],
			MailContactTable::STATUS_RECOUNTING,
			MailContactTable::STATUS_COLLECTED,
			'ID IN (' . implode(', ', $ids) . ')',
		);
	}

	/**
	 * Makes the contacts of the statuses ACTIVE, a portion of the table rows by the id at a time: the marked ones
	 * belong to the owners an earlier pass marked, but this one did not reach, and the touched ones need the mark no
	 * more. No contact is marked any more, so the rows added meanwhile need no check for the mark.
	 *
	 * At most $limit rows are written: the cursor stops at the last row the step has taken.
	 *
	 * @param string[] $statuses
	 * @return bool Whether the whole table is passed.
	 */
	private function releaseStep(array &$option, array $statuses, int $limit): bool
	{
		$rows = MailContactTable::query()
			->setSelect(['ID', 'STATUS'])
			->where('ID', '>', $option['contactId'])
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::RELEASE_BATCH)
			->exec()
			->fetchAll()
		;
		if ($rows === [])
		{
			return true;
		}

		$ids = [];
		$lastId = $option['contactId'];
		$passed = 0;
		foreach ($rows as $row)
		{
			if (count($ids) >= $limit)
			{
				break;
			}
			$lastId = (int)$row['ID'];
			$passed++;
			if (in_array($row['STATUS'], $statuses, true))
			{
				$ids[] = $lastId;
			}
		}
		if ($ids !== [])
		{
			$quoted = array_map(fn(string $status): string => "'" . $this->forSql($status) . "'", $statuses);
			$connection = Application::getConnection();
			$connection->queryExecute(
				'UPDATE ' . $connection->getSqlHelper()->quote(MailContactTable::getTableName())
				. " SET STATUS = '" . $this->forSql(MailContactTable::STATUS_ACTIVE) . "'"
				. ' WHERE STATUS IN (' . implode(', ', $quoted) . ')'
				. ' AND ID IN (' . implode(', ', $ids) . ')'
			);
			$this->rows += $connection->getAffectedRowsCount();
		}

		$option['contactId'] = $lastId;

		return $passed === count($rows) && count($rows) < self::RELEASE_BATCH;
	}

	/**
	 * Bounds the walk over the contacts of the owner by the last id of the book, read once per owner: without
	 * the bound the last portion of the owner reads the table by the primary key up to its very end.
	 */
	private function rememberLastContactId(array &$option): void
	{
		if ($option['maxContactId'] > 0)
		{
			return;
		}

		$row = MailContactTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $option['owner'])
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->exec()
			->fetch()
		;
		$option['maxContactId'] = (int)($row['ID'] ?? 0);
	}

	/**
	 * Makes the hidden addressees ACTIVE and links the addressees with the mailbox of the portion within the rows
	 * the step may still write, in the order of the contact id.
	 *
	 * @param string[] $emails
	 * @return bool Whether none of the addressees is left hidden or unlinked.
	 */
	private function processAddressees(array &$option, array $emails): bool
	{
		$emails = array_values(array_unique(array_filter(
			$emails,
			static fn(string $email): bool => $email !== '' && mb_strlen($email) <= 255,
		)));
		if ($emails === [])
		{
			return true;
		}

		$quoted = array_map(fn(string $email): string => "'" . $this->forSql($email) . "'", $emails);
		if ($this->processMatching($option['owner'], $option['mailboxId'], '%s IN', $quoted, 0, null) !== null)
		{
			return false;
		}

		if (
			$this->caseFoldedByCollation
			|| Option::get(self::$moduleId, ContactEmailLowerCaseStepper::PENDING_OPTION) !== 'Y'
		)
		{
			return true;
		}

		// The old code kept an address as it was written, and until such rows are converted to the lower case
		// (ContactEmailLowerCaseStepper) a case-sensitive engine misses a contact stored
		// in another case than the letter wrote it. The engine folds both sides itself, UPPER first: LOWER alone
		// keeps the final sigma apart from the sigma, and PHP folds it by its own rules.
		$folded = array_map(static fn(string $email): string => 'LOWER(UPPER(' . $email . '))', $quoted);
		while ($this->stepRows > $this->rows && microtime(true) < $this->deadline)
		{
			$upToId = $this->findFoldWindowEnd($option['owner'], $option['foldId']);
			$stoppedAt = $this->processMatching(
				$option['owner'],
				$option['mailboxId'],
				'LOWER(UPPER(%s)) IN',
				$folded,
				$option['foldId'],
				$upToId,
			);
			if ($stoppedAt !== null)
			{
				$option['foldId'] = $stoppedAt;

				return false;
			}
			if ($upToId === null)
			{
				return true;
			}
			$option['foldId'] = $upToId;
		}

		return false;
	}

	/**
	 * Takes the contacts of the owner the condition finds after the id and up to the other one that are hidden or
	 * have no link with the mailbox: makes them ACTIVE and links them, no more rows than the step may still write.
	 * A contact may be left half done, visible but unlinked: it is found again.
	 *
	 * @param string $condition The left part of the condition on the address, %s standing for the column.
	 * @param string[] $values The SQL values the condition compares with.
	 * @return int|null Null when every contact the condition finds is ACTIVE and linked, else the id the next call
	 *                  goes on after: the rows of the step ran out.
	 */
	private function processMatching(
		int $ownerId,
		int $mailboxId,
		string $condition,
		array $values,
		int $afterId,
		?int $upToId,
	): ?int
	{
		$limit = max(0, $this->stepRows - $this->rows);
		$found = [];
		foreach (array_chunk($values, self::EMAIL_BATCH) as $chunk)
		{
			$query = MailContactTable::query()
				->registerRuntimeField(new Reference(
					'MAILBOX_LINK',
					MailContactMailboxTable::class,
					Join::on('this.ID', 'ref.CONTACT_ID')->where('ref.MAILBOX_ID', $mailboxId),
					['join_type' => Join::TYPE_LEFT],
				))
				->setSelect(['ID', 'STATUS', 'LINKED_ID' => 'MAILBOX_LINK.CONTACT_ID'])
				->where('USER_ID', $ownerId)
				->whereIn('STATUS', self::LINKED_STATUSES)
				->where(
					Query::filter()
						->logic('or')
						->whereIn('STATUS', self::REACTIVATED_STATUSES)
						->whereNull('MAILBOX_LINK.CONTACT_ID')
				)
				// the condition is built by sprintf
				->whereExpr($condition . ' (' . str_replace('%', '%%', implode(', ', $chunk)) . ')', ['EMAIL'])
				->setOrder(['ID' => 'ASC'])
				// Every contact found takes a row at least; one more row tells the portion is not over.
				->setLimit($limit + 1)
			;
			if ($afterId > 0)
			{
				$query->where('ID', '>', $afterId);
			}
			if ($upToId !== null)
			{
				$query->where('ID', '<=', $upToId);
			}
			foreach ($query->exec()->fetchAll() as $row)
			{
				$found[(int)$row['ID']] = [
					'hidden' => in_array($row['STATUS'], self::REACTIVATED_STATUSES, true),
					'unlinked' => $row['LINKED_ID'] === null,
				];
			}
		}
		ksort($found);

		$reactivated = [];
		$linked = [];
		$budget = $limit;
		$doneUpTo = null;
		foreach ($found as $id => $contact)
		{
			if ($contact['hidden'] && $budget > 0)
			{
				$reactivated[] = $id;
				$budget--;
				$contact['hidden'] = false;
			}
			if ($contact['unlinked'] && $budget > 0)
			{
				$linked[] = $id;
				$budget--;
				$contact['unlinked'] = false;
			}
			if ($contact['hidden'] || $contact['unlinked'])
			{
				break;
			}
			$doneUpTo = $id;
		}

		if ($reactivated !== [])
		{
			$this->updateStatus(
				$ownerId,
				self::REACTIVATED_STATUSES,
				MailContactTable::STATUS_ACTIVE,
				'ID IN (' . implode(', ', $reactivated) . ')',
			);
		}
		if ($linked !== [])
		{
			$this->rows += $this->linkRepository->link($ownerId, $linked, $mailboxId);
		}

		if ($doneUpTo === array_key_last($found))
		{
			return null;
		}

		return $doneUpTo ?? $afterId;
	}
	/**
	 * The last id of the window after the cursor: it holds no more than the window of each status.
	 *
	 * @return int|null Null when the rest of the book fits the window.
	 */
	private function findFoldWindowEnd(int $ownerId, int $afterId): ?int
	{
		$upToId = null;
		foreach (self::LINKED_STATUSES as $status)
		{
			$row = MailContactTable::query()
				->setSelect(['ID'])
				->where('USER_ID', $ownerId)
				->where('STATUS', $status)
				->where('ID', '>', $afterId)
				->setOrder(['ID' => 'ASC'])
				->setOffset($this->foldWindow - 1)
				->setLimit(1)
				->exec()
				->fetch()
			;
			if ($row)
			{
				$upToId = min($upToId ?? PHP_INT_MAX, (int)$row['ID']);
			}
		}

		return $upToId;
	}

	/**
	 * @return int[]
	 */
	private function findContactIds(
		int $ownerId,
		string $status,
		int $afterId,
		int $upToId,
		bool $skipManual,
		int $limit,
	): array
	{
		$query = MailContactTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $ownerId)
			->where('STATUS', $status)
			->where('ID', '>', $afterId)
			->where('ID', '<=', $upToId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(max(1, $limit))
		;
		if ($skipManual)
		{
			$query->where(
				Query::filter()
					->logic('or')
					->whereNull('ADDED_FROM')
					->whereNot('ADDED_FROM', MailContactTable::ADDED_TYPE_MANUAL)
			);
		}

		return array_map('intval', array_column($query->exec()->fetchAll(), 'ID'));
	}

	/**
	 * The owner and the current status are repeated in the update, so a contact touched meanwhile is not changed.
	 */
	/**
	 * @param string|string[] $fromStatus
	 */
	private function updateStatus(int $ownerId, string|array $fromStatus, string $toStatus, string $condition): void
	{
		$quoted = array_map(fn(string $status): string => "'" . $this->forSql($status) . "'", (array)$fromStatus);
		$connection = Application::getConnection();
		$connection->queryExecute(
			'UPDATE ' . $connection->getSqlHelper()->quote(MailContactTable::getTableName())
			. " SET STATUS = '" . $this->forSql($toStatus) . "'"
			. ' WHERE USER_ID = ' . $ownerId
			. ' AND STATUS IN (' . implode(', ', $quoted) . ')'
			. ' AND ' . $condition
		);
		$this->rows += $connection->getAffectedRowsCount();
	}

	private function forSql(string $value): string
	{
		return Application::getConnection()->getSqlHelper()->forSql($value);
	}

	private function findNextMailboxId(int $ownerId, int $afterMailboxId): int
	{
		$row = MailboxTable::query()
			->setSelect(['ID'])
			->where('USER_ID', $ownerId)
			->where('ID', '>', $afterMailboxId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		return (int)($row['ID'] ?? 0);
	}

	private function finishOwner(array &$option): void
	{
		$option['ownerId'] = $option['owner'];
		$option['owner'] = 0;
		$this->resetOwnerCursors($option);
		$option['steps']++;
	}

	private function resetOwnerCursors(array &$option): void
	{
		$option['phase'] = self::PHASE_MARK;
		$option['mailboxId'] = 0;
		$option['messageId'] = 0;
		$option['contactId'] = 0;
		$option['maxContactId'] = 0;
	}

	private function findLastOwnerId(): int
	{
		$row = MailboxTable::query()
			->setSelect(['USER_ID'])
			->setOrder(['USER_ID' => 'DESC'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		return (int)($row['USER_ID'] ?? 0);
	}

	private function countOwners(int $afterOwnerId, int $lastOwnerId): int
	{
		$row = MailboxTable::query()
			->registerRuntimeField(new ExpressionField('OWNERS', 'COUNT(DISTINCT %s)', ['USER_ID']))
			->setSelect(['OWNERS'])
			->where('USER_ID', '>', $afterOwnerId)
			->where('USER_ID', '<=', $lastOwnerId)
			->exec()
			->fetch()
		;

		return (int)($row['OWNERS'] ?? 0);
	}
}
