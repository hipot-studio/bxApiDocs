<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Sender\Avatar;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internals\SenderAvatarMessageTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

/**
 * Reads and fills the index of the incoming messages that ground the shared photo of an address in a mailbox.
 * Every method does nothing while the shared sender photo is off.
 */
final class SenderAvatarMessageIndex
{
	private const UNIQUE_FIELDS = ['EMAIL_NORMALIZED', 'MAILBOX_ID'];
	private const SCAN_FIELDS = ['MESSAGE_ID', 'STATE', 'SCANNED_TO_ID', 'SCAN_TOP', 'SCAN_CURSOR', 'DATE_CHECK'];
	private const RESET_FIELDS = [
		'MESSAGE_ID' => 0,
		'SCANNED_TO_ID' => 0,
		'SCAN_TOP' => 0,
		'SCAN_CURSOR' => 0,
	];

	/**
	 * @param string[] $emails Normalized addresses.
	 * @param int[] $mailboxIds
	 * @return list<array{
	 *     email: string,
	 *     mailboxId: int,
	 *     messageId: int,
	 *     state: string,
	 *     dateRequest: ?DateTime,
	 *     dateCheck: ?DateTime,
	 * }>
	 */
	public function find(array $emails, array $mailboxIds): array
	{
		$emails = $this->normalizeEmails($emails);
		$mailboxIds = $this->normalizeIds($mailboxIds);
		if ($emails === [] || $mailboxIds === [] || !Feature::isSenderAvatarAvailable())
		{
			return [];
		}

		$rows = SenderAvatarMessageTable::query()
			->setSelect(['EMAIL_NORMALIZED', 'MAILBOX_ID', 'MESSAGE_ID', 'STATE', 'DATE_REQUEST', 'DATE_CHECK'])
			->whereIn('EMAIL_NORMALIZED', $emails)
			->whereIn('MAILBOX_ID', $mailboxIds)
			->fetchAll()
		;

		$result = [];
		foreach ($rows as $row)
		{
			$result[] = [
				'email' => (string)$row['EMAIL_NORMALIZED'],
				'mailboxId' => (int)$row['MAILBOX_ID'],
				'messageId' => (int)$row['MESSAGE_ID'],
				'state' => (string)$row['STATE'],
				'dateRequest' => $row['DATE_REQUEST'] instanceof DateTime ? $row['DATE_REQUEST'] : null,
				'dateCheck' => $row['DATE_CHECK'] instanceof DateTime ? $row['DATE_CHECK'] : null,
			];
		}

		return $result;
	}

	/**
	 * Puts the pairs in the queue of the agent. A reset pair also forgets its grounding message and the scanned
	 * range, so the mailbox is walked again from its newest message.
	 *
	 * Pairs with and without reset need different update clauses, so a mixed batch costs one statement per kind.
	 *
	 * @param list<array{email: string, mailboxId: int, reset: bool}> $pairs
	 */
	public function request(array $pairs): void
	{
		$byKind = [false => [], true => []];
		foreach ($pairs as $pair)
		{
			$key = $this->pairKey($pair);
			if ($key === null)
			{
				continue;
			}

			$reset = !empty($pair['reset']) || isset($byKind[true][$key]);
			unset($byKind[false][$key]);
			$byKind[$reset][$key] = [
				'EMAIL_NORMALIZED' => trim((string)$pair['email']),
				'MAILBOX_ID' => (int)$pair['mailboxId'],
			];
		}

		if (($byKind[false] === [] && $byKind[true] === []) || !Feature::isSenderAvatarAvailable())
		{
			return;
		}

		$now = new DateTime();
		foreach ($byKind as $reset => $rows)
		{
			if ($rows === [])
			{
				continue;
			}

			$update = [
				'STATE' => SenderAvatarMessageTable::STATE_PENDING,
				'DATE_REQUEST' => $now,
			];
			if ($reset)
			{
				$update += self::RESET_FIELDS;
			}

			$insertRows = [];
			foreach ($rows as $row)
			{
				$insertRows[] = $row + [
					'STATE' => SenderAvatarMessageTable::STATE_PENDING,
					'DATE_REQUEST' => $now,
				];
			}

			$this->merge($insertRows, $update);
		}
	}

	/**
	 * Stores the grounding messages that are known for sure, for example the message the photo was uploaded from.
	 *
	 * @param list<array{email: string, mailboxId: int, messageId: int}> $witnesses
	 */
	public function remember(array $witnesses): void
	{
		$rows = [];
		foreach ($witnesses as $witness)
		{
			$key = $this->pairKey($witness);
			$messageId = (int)($witness['messageId'] ?? 0);
			if ($key === null || $messageId <= 0)
			{
				continue;
			}

			if (isset($rows[$key]) && $rows[$key]['MESSAGE_ID'] >= $messageId)
			{
				continue;
			}

			$rows[$key] = [
				'EMAIL_NORMALIZED' => trim((string)$witness['email']),
				'MAILBOX_ID' => (int)$witness['mailboxId'],
				'MESSAGE_ID' => $messageId,
			];
		}

		if ($rows === [] || !Feature::isSenderAvatarAvailable())
		{
			return;
		}

		$now = new DateTime();
		$insertRows = [];
		foreach ($rows as $row)
		{
			$insertRows[] = $row + [
				'STATE' => SenderAvatarMessageTable::STATE_READY,
				'DATE_REQUEST' => $now,
				'DATE_CHECK' => $now,
				'SCAN_CURSOR' => 0,
			];
		}

		$this->merge($insertRows, [
			'STATE' => SenderAvatarMessageTable::STATE_READY,
			'MESSAGE_ID' => new SqlExpression('?v', 'MESSAGE_ID'),
			'DATE_CHECK' => $now,
			'SCAN_CURSOR' => 0,
		]);
	}

	/**
	 * @return list<array{ID: int, EMAIL_NORMALIZED: string, MAILBOX_ID: int, MESSAGE_ID: int, STATE: string,
	 *     SCANNED_TO_ID: int, SCAN_TOP: int, SCAN_CURSOR: int}> The oldest requests first.
	 */
	public function fetchPending(int $limit): array
	{
		if ($limit <= 0 || !Feature::isSenderAvatarAvailable())
		{
			return [];
		}

		return $this->fetchQueue(
			SenderAvatarMessageTable::query()
				->where('STATE', SenderAvatarMessageTable::STATE_PENDING)
				->setOrder(['DATE_REQUEST' => 'ASC', 'ID' => 'ASC'])
				->setLimit($limit)
		);
	}

	/**
	 * The pending pairs of one mailbox, so that one walk over the mailbox serves all of its waiting addresses.
	 * Ordered by id: the mailbox index gives that order without sorting. Read page by page, the id of the last
	 * pair of a page being the cursor of the next one.
	 *
	 * @param int $afterId Only the pairs with a greater id.
	 * @return list<array{ID: int, EMAIL_NORMALIZED: string, MAILBOX_ID: int, MESSAGE_ID: int, STATE: string,
	 *     SCANNED_TO_ID: int, SCAN_TOP: int, SCAN_CURSOR: int}>
	 */
	public function fetchPendingOfMailbox(int $mailboxId, int $limit, int $afterId = 0): array
	{
		if ($mailboxId <= 0 || $limit <= 0 || !Feature::isSenderAvatarAvailable())
		{
			return [];
		}

		return $this->fetchQueue(
			SenderAvatarMessageTable::query()
				->where('MAILBOX_ID', $mailboxId)
				->where('STATE', SenderAvatarMessageTable::STATE_PENDING)
				->where('ID', '>', max(0, $afterId))
				->setOrder(['ID' => 'ASC'])
				->setLimit($limit)
		);
	}

	/**
	 * A step that leaves the pair pending moves it to the end of the queue, so a long first pass over a big
	 * mailbox does not hold back the pairs requested after it.
	 *
	 * @param array $fields Result of a scanner step; only the scan fields are written.
	 */
	public function saveScan(int $id, array $fields): void
	{
		$fields = array_intersect_key($fields, array_flip(self::SCAN_FIELDS));
		if ($id <= 0 || $fields === [] || !Feature::isSenderAvatarAvailable())
		{
			return;
		}

		if (($fields['STATE'] ?? null) === SenderAvatarMessageTable::STATE_PENDING)
		{
			$fields['DATE_REQUEST'] = new DateTime();
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = SenderAvatarMessageTable::getTableName();
		[$set] = $helper->prepareUpdate($tableName, $fields);

		$connection->queryExecute(sprintf(
			'UPDATE %s SET %s WHERE ID = %d',
			$helper->quote($tableName),
			$set,
			$id,
		));
	}

	/**
	 * @param int[] $ids
	 */
	public function delete(array $ids): void
	{
		$ids = $this->normalizeIds($ids);
		if ($ids === [] || !Feature::isSenderAvatarAvailable())
		{
			return;
		}

		$connection = Application::getConnection();
		$connection->queryExecute(sprintf(
			'DELETE FROM %s WHERE ID IN (%s)',
			$connection->getSqlHelper()->quote(SenderAvatarMessageTable::getTableName()),
			implode(',', $ids),
		));
	}

	private function fetchQueue(Query $query): array
	{
		$rows = $query
			->setSelect([
				'ID',
				'EMAIL_NORMALIZED',
				'MAILBOX_ID',
				'MESSAGE_ID',
				'STATE',
				'SCANNED_TO_ID',
				'SCAN_TOP',
				'SCAN_CURSOR',
			])
			->fetchAll()
		;

		$result = [];
		foreach ($rows as $row)
		{
			$result[] = [
				'ID' => (int)$row['ID'],
				'EMAIL_NORMALIZED' => (string)$row['EMAIL_NORMALIZED'],
				'MAILBOX_ID' => (int)$row['MAILBOX_ID'],
				'MESSAGE_ID' => (int)$row['MESSAGE_ID'],
				'STATE' => (string)$row['STATE'],
				'SCANNED_TO_ID' => (int)$row['SCANNED_TO_ID'],
				'SCAN_TOP' => (int)$row['SCAN_TOP'],
				'SCAN_CURSOR' => (int)$row['SCAN_CURSOR'],
			];
		}

		return $result;
	}

	private function merge(array $insertRows, array $update): void
	{
		$connection = Application::getConnection();
		$sql = $connection->getSqlHelper()->prepareMergeValues(
			SenderAvatarMessageTable::getTableName(),
			self::UNIQUE_FIELDS,
			$insertRows,
			$update,
		);

		$connection->queryExecute($sql);
	}

	private function pairKey(array $pair): ?string
	{
		$email = trim((string)($pair['email'] ?? ''));
		$mailboxId = (int)($pair['mailboxId'] ?? 0);
		if ($email === '' || $mailboxId <= 0)
		{
			return null;
		}

		return $mailboxId . '|' . $email;
	}

	/**
	 * @return string[]
	 */
	private function normalizeEmails(array $emails): array
	{
		$emails = array_map(static fn($email): string => trim((string)$email), $emails);

		return array_values(array_unique(array_filter($emails, static fn(string $email): bool => $email !== '')));
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$ids = array_map(static fn($id): int => (int)$id, $ids);

		return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
	}
}
