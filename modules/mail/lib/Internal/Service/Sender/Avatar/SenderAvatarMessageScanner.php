<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Sender\Avatar;

use Bitrix\Mail\Internals\SenderAvatarMessageTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Main\Type\DateTime;

/**
 * Walks a mailbox from its newest message down, one portion per step, looking for a live incoming message
 * from the address of an index row. A pass is bounded below by the range already scanned without result,
 * so a repeated check of a negative answer reads only the messages that came after it. The pairs of one mailbox
 * share the portions: a portion read once serves every pair whose range it reaches.
 */
final class SenderAvatarMessageScanner
{
	public const CHUNK = 1000;

	private IncomingPlacementCheck $placements;
	private \Closure $loadChunk;
	private \Closure $loadTopId;
	/** @var array<int, array> Fields computed by prepare(), by index row id. */
	private array $prepared = [];

	/**
	 * @param \Closure|null $loadChunk fn(int $mailboxId, int $lowerExclusive, int $upperExclusive, int $limit):
	 *                                 list<array{ID, FIELD_FROM}>, newest first.
	 * @param \Closure|null $loadTopId fn(int $mailboxId): int - the newest message id, 0 for an empty mailbox.
	 */
	public function __construct(
		IncomingPlacementCheck $placements = new IncomingPlacementCheck(),
		?\Closure $loadChunk = null,
		?\Closure $loadTopId = null,
	)
	{
		$this->placements = $placements;
		$this->loadChunk = $loadChunk ?? self::loadChunk(...);
		$this->loadTopId = $loadTopId ?? self::loadTopId(...);
	}

	/**
	 * Takes the step of each of the rows at once, so that the rows of one mailbox read its portions together;
	 * step() then hands out the prepared fields of a row. Once the time is out, the preparation stops between
	 * portions: the rows it has not reached are left to their own steps with their stored cursors.
	 *
	 * @param array[] $rows Index rows with ID.
	 * @param \Closure|null $isOutOfTime fn(): bool - asked before every portion but the first one.
	 * @return int[] Ids of the prepared rows.
	 */
	public function prepare(array $rows, ?\Closure $isOutOfTime = null): array
	{
		$byMailbox = [];
		foreach ($rows as $row)
		{
			$id = (int)($row['ID'] ?? 0);
			if ($id > 0)
			{
				$byMailbox[(int)($row['MAILBOX_ID'] ?? 0)][$id] = $row;
			}
		}

		$this->prepared = [];
		$portionRead = false;
		foreach ($byMailbox as $mailboxRows)
		{
			if ($portionRead && $isOutOfTime !== null && $isOutOfTime())
			{
				break;
			}

			$this->prepared = $this->stepMailbox($mailboxRows, $isOutOfTime, $portionRead) + $this->prepared;
		}

		return array_keys($this->prepared);
	}

	/**
	 * @param array $row Index row: MAILBOX_ID, EMAIL_NORMALIZED, SCANNED_TO_ID, SCAN_TOP, SCAN_CURSOR.
	 * @return array Fields of the row to save after the step.
	 */
	public function step(array $row): array
	{
		$id = (int)($row['ID'] ?? 0);
		if ($id > 0 && isset($this->prepared[$id]))
		{
			$fields = $this->prepared[$id];
			unset($this->prepared[$id]);

			return $fields;
		}

		return $this->stepMailbox([$row])[0];
	}

	/**
	 * @param array<array-key, array> $rows Index rows of one mailbox.
	 * @param \Closure|null $isOutOfTime fn(): bool - stops the walk between portions; the rows still open
	 *                                   then get no fields.
	 * @param bool $portionRead Whether a portion has been read already, so the next one may be cut by the time.
	 * @return array<array-key, array> Fields to save, by the keys of the rows.
	 */
	private function stepMailbox(array $rows, ?\Closure $isOutOfTime = null, bool &$portionRead = false): array
	{
		$results = [];
		$open = [];
		$top = null;
		foreach ($rows as $key => $row)
		{
			$pair = [
				'mailboxId' => (int)($row['MAILBOX_ID'] ?? 0),
				'email' => (string)($row['EMAIL_NORMALIZED'] ?? ''),
				'scannedTo' => (int)($row['SCANNED_TO_ID'] ?? 0),
				'top' => (int)($row['SCAN_TOP'] ?? 0),
				'cursor' => (int)($row['SCAN_CURSOR'] ?? 0),
			];
			if ($pair['cursor'] <= 0)
			{
				$top ??= $pair['mailboxId'] > 0 ? (int)($this->loadTopId)($pair['mailboxId']) : 0;
				$pair['top'] = $top;
				$pair['cursor'] = $top + 1;
			}

			if ($pair['mailboxId'] <= 0 || $pair['email'] === '' || $pair['cursor'] - 1 <= $pair['scannedTo'])
			{
				$results[$key] = $this->finish(0, $pair);

				continue;
			}

			$open[$key] = $pair;
		}

		while ($open !== [])
		{
			if ($portionRead && $isOutOfTime !== null && $isOutOfTime())
			{
				break;
			}

			$results = $this->stepPortion($open) + $results;
			$portionRead = true;
		}

		return $results;
	}

	/**
	 * Reads the portion below the highest cursor of the open pairs and takes the step of every pair whose range
	 * it reaches; those pairs leave $open. A pair with a lower cursor waits for a portion read below it.
	 *
	 * @param array<array-key, array> $open
	 * @return array<array-key, array>
	 */
	private function stepPortion(array &$open): array
	{
		$mailboxId = reset($open)['mailboxId'];
		$upper = max(array_column($open, 'cursor'));
		$lower = min(array_column($open, 'scannedTo'));
		$chunk = ($this->loadChunk)($mailboxId, $lower, $upper, self::CHUNK);

		$lowestId = $upper;
		$idsBySender = [];
		foreach ($chunk as $message)
		{
			$messageId = (int)($message['ID'] ?? 0);
			$lowestId = min($lowestId, $messageId);
			$sender = $messageId > 0 ? SenderAddress::normalize((string)($message['FIELD_FROM'] ?? '')) : null;
			if ($sender !== null)
			{
				$idsBySender[$sender][] = $messageId;
			}
		}

		// A portion that does not go below the cursor cannot move it: the range counts as read through.
		$exhausted = count($chunk) < self::CHUNK || $lowestId >= $upper;

		$reached = [];
		$matched = [];
		foreach ($open as $key => $pair)
		{
			if (!$exhausted && $pair['cursor'] <= $lowestId)
			{
				continue;
			}

			$reached[$key] = [];
			foreach ($idsBySender[$pair['email']] ?? [] as $messageId)
			{
				if ($messageId > $pair['scannedTo'] && $messageId < $pair['cursor'])
				{
					$reached[$key][] = $messageId;
					$matched[$messageId] = $mailboxId;
				}
			}
		}

		$live = $matched !== [] ? array_fill_keys($this->placements->filterLive($matched), true) : [];
		$results = [];
		foreach ($reached as $key => $messageIds)
		{
			$pair = $open[$key];
			unset($open[$key]);
			$found = array_filter($messageIds, static fn(int $messageId): bool => isset($live[$messageId]));
			if ($found !== [])
			{
				$results[$key] = $this->finish(max($found), $pair);
			}
			elseif ($exhausted || $lowestId - 1 <= $pair['scannedTo'])
			{
				$results[$key] = $this->finish(0, $pair);
			}
			else
			{
				$results[$key] = [
					'STATE' => SenderAvatarMessageTable::STATE_PENDING,
					'SCAN_TOP' => $pair['top'],
					'SCAN_CURSOR' => $lowestId,
				];
			}
		}

		return $results;
	}

	private function finish(int $messageId, array $pair): array
	{
		$fields = [
			'STATE' => SenderAvatarMessageTable::STATE_READY,
			'MESSAGE_ID' => $messageId,
			'SCANNED_TO_ID' => max($pair['top'], $pair['scannedTo']),
			'SCAN_TOP' => $pair['top'],
			'SCAN_CURSOR' => 0,
		];
		// The check date belongs to a pass over the whole mailbox: an incremental one leaves unread the older
		// messages that may have turned incoming since, so it does not put off the next full pass.
		if ($pair['scannedTo'] <= 0)
		{
			$fields['DATE_CHECK'] = new DateTime();
		}

		return $fields;
	}

	private static function loadChunk(int $mailboxId, int $lowerExclusive, int $upperExclusive, int $limit): array
	{
		return MailMessageTable::query()
			->setSelect(['ID', 'FIELD_FROM'])
			->where('MAILBOX_ID', $mailboxId)
			->where('ID', '>', $lowerExclusive)
			->where('ID', '<', $upperExclusive)
			->setOrder(['ID' => 'DESC'])
			->setLimit($limit)
			->fetchAll()
		;
	}

	private static function loadTopId(int $mailboxId): int
	{
		$row = MailMessageTable::query()
			->setSelect(['ID'])
			->where('MAILBOX_ID', $mailboxId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return (int)($row['ID'] ?? 0);
	}
}
