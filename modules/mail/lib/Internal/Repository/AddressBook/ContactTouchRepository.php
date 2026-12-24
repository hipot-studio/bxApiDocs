<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Repository\AddressBook;

use Bitrix\Mail\Internal\Agent\AddressBook\ContactEmailLowerCaseStepper;
use Bitrix\Mail\Internal\Agent\AddressBook\ContactStatusRecountStepper;
use Bitrix\Mail\Internal\Repository\SqlRowLock;
use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Mail\Public\Features\AddressBookTouchesFeature;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\MysqlCommonConnection;

/**
 * Writes touches into the personal address book by the unique key USER_ID, EMAIL: a missing contact is
 * inserted visible, an existing one keeps its ID and becomes visible.
 *
 * The book keeps an address as it was written by the old autocollect. MySQL compares the addresses by its
 * case-insensitive collation; on a case-sensitive engine an address not found exactly is looked up once more with
 * the case folded by the engine, and the touch writes the stored row under its spelling.
 */
final class ContactTouchRepository
{
	/** Rows written by one multi-row statement. */
	private const MERGE_PORTION_ROWS = 500;
	/** Addresses looked up with the case folded by one query. */
	private const FOLD_PORTION_ADDRESSES = 500;

	/**
	 * @param list<array{EMAIL: string, NAME: string, ICON: array|null, ADDED_FROM: string, KEEP_NAME?: bool}> $rows
	 *        Normalized rows: lower-cased valid addresses, no repeats. KEEP_NAME leaves NAME and ICON of an existing
	 *        contact as they are even when the data is overwritten.
	 * @param bool $overwriteData Write NAME, ICON and ADDED_FROM over an existing contact as well, not only STATUS.
	 * @param bool $isSafeFromRecount The mark of the history recalculation cannot reach the contacts, so they are
	 *                                written ACTIVE while it runs as well.
	 * @return array<string, array{ID: int, NAME: string}> Lower-cased address => the written contact.
	 */
	public function upsert(int $userId, array $rows, bool $overwriteData, bool $isSafeFromRecount = false): array
	{
		if ($userId <= 0 || $rows === [])
		{
			return [];
		}

		$emails = array_column($rows, 'EMAIL');
		if (self::isCaseFoldedByCollation())
		{
			$this->write($userId, $rows, $overwriteData, $isSafeFromRecount);

			return $this->findByEmails($userId, $emails);
		}

		// The contacts found before the write are not read again: only the inserted ones are.
		$known = $this->findStored($userId, $emails);
		$this->write($userId, self::withStoredSpelling($rows, $known), $overwriteData, $isSafeFromRecount);

		$contacts = [];
		foreach ($rows as $row)
		{
			$contact = $known[$row['EMAIL']] ?? null;
			if ($contact !== null)
			{
				$contacts[$row['EMAIL']] = [
					'ID' => $contact['ID'],
					'NAME' => $overwriteData && empty($row['KEEP_NAME']) ? (string)$row['NAME'] : $contact['NAME'],
				];
			}
		}

		$inserted = array_values(array_diff($emails, array_keys($known)));
		if ($inserted !== [])
		{
			foreach ($this->findExact($userId, $inserted) as $email => $contact)
			{
				$contacts[$email] = ['ID' => $contact['ID'], 'NAME' => $contact['NAME']];
			}
		}

		return $contacts;
	}

	private function write(int $userId, array $rows, bool $overwriteData, bool $isSafeFromRecount): void
	{

		// A done mark once read stays set: such a touch needs no lock.
		if ($isSafeFromRecount || AddressBookTouchesFeature::isRecountDone())
		{
			$this->merge($userId, $rows, $overwriteData, MailContactTable::STATUS_ACTIVE);

			return;
		}

		// With no recalculation running the done mark cannot be set, and the next one releases the TOUCHED contacts.
		if (!AddressBookTouchesFeature::isRecountBound())
		{
			$this->merge($userId, $rows, $overwriteData, MailContactTable::STATUS_TOUCHED);

			return;
		}

		// The cached mark may be stale. The stored one is read under a shared lock of its row, which setting the mark
		// waits for: a contact written TOUCHED here is committed before the mark, so the pass after the mark sees it.
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			// The shared lock lets the touches run side by side, and the engine may take two spellings of an address
			// for one key: the touches of one book go one by one, so their contact rows are never locked crosswise.
			$this->lockUserRow($userId);
			$status = $this->readDoneMarkLocked() === 'Y'
				? MailContactTable::STATUS_ACTIVE
				: MailContactTable::STATUS_TOUCHED
			;
			$this->merge($userId, $rows, $overwriteData, $status);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * Rows are written by multi-row INSERT ... ON DUPLICATE KEY UPDATE / ON CONFLICT DO UPDATE statements, grouped
	 * by the set of the updated fields. The multi-row merge of the SQL helper is not used: on MySQL it is REPLACE INTO,
	 * which deletes the existing row, gives the contact a new ID and overwrites all its fields.
	 */
	private function merge(int $userId, array $rows, bool $overwriteData, string $status): void
	{
		$groups = [];
		foreach ($rows as $row)
		{
			$updateColumns = ['STATUS'];
			if ($overwriteData)
			{
				if (empty($row['KEEP_NAME']))
				{
					$updateColumns[] = 'NAME';
					$updateColumns[] = 'ICON';
				}
				$updateColumns[] = 'ADDED_FROM';
			}

			$key = implode(',', $updateColumns);
			$groups[$key]['columns'] = $updateColumns;
			$groups[$key]['rows'][] = [
				'USER_ID' => $userId,
				'EMAIL' => $row['EMAIL'],
				'NAME' => $row['NAME'],
				'ICON' => is_array($row['ICON']) ? serialize($row['ICON']) : '',
				'ADDED_FROM' => $row['ADDED_FROM'],
				'STATUS' => $status,
			];
		}

		foreach ($groups as $group)
		{
			foreach (array_chunk($group['rows'], self::MERGE_PORTION_ROWS) as $portion)
			{
				$this->mergePortion($portion, $group['columns']);
			}
		}
	}

	/**
	 * @param list<array<string, mixed>> $insertRows Rows with the same set of columns, unique by USER_ID, EMAIL.
	 * @param string[] $updateColumns Columns written over an existing contact.
	 */
	private function mergePortion(array $insertRows, array $updateColumns): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$tableName = MailContactTable::getTableName();

		$columns = [];
		$values = [];
		foreach ($insertRows as $insertFields)
		{
			[$columns, $rowValues] = $sqlHelper->prepareInsert($tableName, $insertFields, true);
			$values[] = '(' . implode(', ', $rowValues) . ')';
		}

		if ($columns === [] || $values === [])
		{
			return;
		}

		$isMysql = $connection instanceof MysqlCommonConnection;
		$updates = [];
		foreach ($updateColumns as $column)
		{
			$quoted = $sqlHelper->quote($column);
			$updates[] = $isMysql
				? $quoted . ' = VALUES(' . $quoted . ')'
				: $quoted . ' = EXCLUDED.' . $quoted
			;
		}

		$onConflict = $isMysql
			? ' ON DUPLICATE KEY UPDATE '
			: ' ON CONFLICT (' . $sqlHelper->quote('USER_ID') . ', ' . $sqlHelper->quote('EMAIL') . ') DO UPDATE SET '
		;
		$sql = 'INSERT INTO ' . $sqlHelper->quote($tableName)
			. ' (' . implode(', ', $columns) . ') VALUES ' . implode(', ', $values)
			. $onConflict . implode(', ', $updates)
		;

		$connection->queryExecute($sql);
	}

	private function lockUserRow(int $userId): void
	{
		$connection = Application::getConnection();
		$databaseType = $connection->getType();
		$connection->query(
			'SELECT ID FROM ' . SqlRowLock::table('b_user', $databaseType)
			. ' WHERE ID = ' . $userId
			. SqlRowLock::suffix($databaseType)
		)->fetch();
	}

	/**
	 * The binding of the recalculation stores the row of the done mark; the touches lock it shared, so they do not
	 * wait for each other.
	 *
	 * @return string|null The stored done mark, its row locked till the end of the transaction; null with no row.
	 */
	private function readDoneMarkLocked(): ?string
	{
		$connection = Application::getConnection();
		$sharedLock = $connection instanceof MysqlCommonConnection ? ' LOCK IN SHARE MODE' : ' FOR SHARE';
		$row = $connection->query(
			"SELECT VALUE FROM b_option WHERE MODULE_ID = 'mail' AND NAME = '"
			. $connection->getSqlHelper()->forSql(ContactStatusRecountStepper::DONE_OPTION) . "'"
			. $sharedLock
		)->fetch();

		return is_array($row) ? (string)$row['VALUE'] : null;
	}

	/**
	 * @param string[] $emails Lower-cased addresses.
	 * @return array<string, array{ID: int, NAME: string}> Address => the stored contact of the user, whatever the
	 *         case of its stored address.
	 */
	public function findByEmails(int $userId, array $emails): array
	{
		return array_map(
			static fn(array $contact): array => ['ID' => $contact['ID'], 'NAME' => $contact['NAME']],
			$this->findStored($userId, $emails),
		);
	}

	/**
	 * Engines that compare by a case-insensitive collation find an address in any case by the plain comparison.
	 */
	public static function isCaseFoldedByCollation(): bool
	{
		return Application::getConnection() instanceof MysqlCommonConnection;
	}

	/**
	 * The book keeps an address in the lower case and is searched exactly; on a case-sensitive engine the rows the old
	 * code stored as written are converted in the background, and until then an address not found exactly may be
	 * stored in another case.
	 */
	public static function isFoldedLookupNeeded(): bool
	{
		return !self::isCaseFoldedByCollation()
			&& Option::get('mail', ContactEmailLowerCaseStepper::PENDING_OPTION) === 'Y'
		;
	}

	/**
	 * The engine folds both sides itself, UPPER first: LOWER alone keeps the final sigma apart from the sigma.
	 *
	 * @param string[] $emails
	 * @return string The condition on the column given by %s, ready for Query::whereExpr().
	 */
	/**
	 * The fold of foldedEmailCondition() done in PHP: LOWER(UPPER()) turns a final sigma into σ, mb_strtolower()
	 * alone keeps ς, so the rows the SQL finds are matched with this one.
	 */
	public static function foldEmail(string $email): string
	{
		return mb_strtolower(mb_strtoupper($email));
	}

	public static function foldedEmailCondition(array $emails): string
	{
		$sqlHelper = Application::getConnection()->getSqlHelper();
		$folded = array_map(
			static fn(string $email): string => "LOWER(UPPER('" . $sqlHelper->forSql($email) . "'))",
			$emails,
		);

		// the condition is built by sprintf
		return 'LOWER(UPPER(%s)) IN (' . str_replace('%', '%%', implode(', ', $folded)) . ')';
	}

	/**
	 * Exact lookup first; on a case-sensitive engine the addresses not found are looked up with the case folded,
	 * and of the rows that differ by the case only the smallest ID is taken.
	 *
	 * @param string[] $emails Lower-cased addresses.
	 * @return array<string, array{ID: int, NAME: string, EMAIL: string}> Address => the stored contact, its EMAIL
	 *         as stored.
	 */
	private function findStored(int $userId, array $emails): array
	{
		if ($userId <= 0 || $emails === [])
		{
			return [];
		}

		$contacts = $this->findExact($userId, $emails);
		if (!self::isFoldedLookupNeeded())
		{
			return $contacts;
		}

		$missing = array_values(array_diff($emails, array_keys($contacts)));
		foreach (array_chunk($missing, self::FOLD_PORTION_ADDRESSES) as $chunk)
		{
			$wanted = [];
			foreach ($chunk as $email)
			{
				$wanted[self::foldEmail($email)] ??= $email;
			}
			$rows = MailContactTable::query()
				->setSelect(['ID', 'NAME', 'EMAIL'])
				->where('USER_ID', $userId)
				->whereExpr(self::foldedEmailCondition($chunk), ['EMAIL'])
				->setOrder(['ID' => 'ASC'])
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$email = $wanted[self::foldEmail((string)$row['EMAIL'])] ?? null;
				if ($email !== null && !isset($contacts[$email]))
				{
					$contacts[$email] = [
						'ID' => (int)$row['ID'],
						'NAME' => (string)$row['NAME'],
						'EMAIL' => (string)$row['EMAIL'],
					];
				}
			}
		}

		return $contacts;
	}

	/**
	 * @param string[] $emails Lower-cased addresses.
	 * @return array<string, array{ID: int, NAME: string, EMAIL: string}> Address => the stored contact.
	 */
	private function findExact(int $userId, array $emails): array
	{
		$rows = MailContactTable::query()
			->setSelect(['ID', 'NAME', 'EMAIL'])
			->where('USER_ID', $userId)
			->whereIn('EMAIL', array_values($emails))
			->fetchAll()
		;

		$contacts = [];
		foreach ($rows as $row)
		{
			$contacts[mb_strtolower((string)$row['EMAIL'])] ??= [
				'ID' => (int)$row['ID'],
				'NAME' => (string)$row['NAME'],
				'EMAIL' => (string)$row['EMAIL'],
			];
		}

		return $contacts;
	}

	/**
	 * A row of an address stored in another case takes the stored spelling, so the write lands on that row by the
	 * unique key. The rows stay unique by the key: distinct lower-cased addresses map to distinct stored rows.
	 *
	 * @param array<string, array{EMAIL: string}> $known
	 */
	private static function withStoredSpelling(array $rows, array $known): array
	{
		foreach ($rows as $index => $row)
		{
			$stored = $known[$row['EMAIL']]['EMAIL'] ?? null;
			if ($stored !== null)
			{
				$rows[$index]['EMAIL'] = $stored;
			}
		}

		return $rows;
	}

	/**
	 * @return array{ID: int, USER_ID: int, NAME: string, EMAIL: string}|null
	 */
	public function findById(int $contactId): ?array
	{
		if ($contactId <= 0)
		{
			return null;
		}

		$row = MailContactTable::getRow([
			'select' => ['ID', 'USER_ID', 'NAME', 'EMAIL'],
			'filter' => ['=ID' => $contactId],
		]);

		if (!is_array($row))
		{
			return null;
		}

		return [
			'ID' => (int)$row['ID'],
			'USER_ID' => (int)$row['USER_ID'],
			'NAME' => (string)$row['NAME'],
			'EMAIL' => (string)$row['EMAIL'],
		];
	}

	/**
	 * @return array{ID: int, NAME: string, EMAIL: string}|null The other contact of the user with this address.
	 */
	public function findOtherByEmail(int $userId, string $email, int $exceptContactId): ?array
	{
		$row = MailContactTable::query()
			->setSelect(['ID', 'NAME', 'EMAIL'])
			->where('USER_ID', $userId)
			->where('EMAIL', $email)
			->whereNot('ID', $exceptContactId)
			->setLimit(1)
			->fetch()
		;
		if (!is_array($row) && self::isFoldedLookupNeeded())
		{
			$row = MailContactTable::query()
				->setSelect(['ID', 'NAME', 'EMAIL'])
				->where('USER_ID', $userId)
				->whereExpr(self::foldedEmailCondition([$email]), ['EMAIL'])
				->whereNot('ID', $exceptContactId)
				->setOrder(['ID' => 'ASC'])
				->setLimit(1)
				->fetch()
			;
		}

		if (!is_array($row))
		{
			return null;
		}

		return [
			'ID' => (int)$row['ID'],
			'NAME' => (string)$row['NAME'],
			'EMAIL' => (string)$row['EMAIL'],
		];
	}

	/**
	 * Saves the data the user typed into an existing contact, the address included, and makes it visible.
	 *
	 * @param array{EMAIL: string, NAME: string, ICON: array|null} $data
	 */
	public function updateManual(int $contactId, array $data): bool
	{
		$fields = [
			'EMAIL' => $data['EMAIL'],
			'NAME' => $data['NAME'],
			'STATUS' => MailContactTable::STATUS_ACTIVE,
			'ADDED_FROM' => MailContactTable::ADDED_TYPE_MANUAL,
		];
		if (is_array($data['ICON']))
		{
			$fields['ICON'] = $data['ICON'];
		}

		return MailContactTable::update($contactId, $fields)->isSuccess();
	}
}
