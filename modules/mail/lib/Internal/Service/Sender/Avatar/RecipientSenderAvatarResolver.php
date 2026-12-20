<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Sender\Avatar;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internal\Agent\SenderAvatarMessageIndexAgent;
use Bitrix\Mail\Internals\SenderAvatarMessageTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Type\DateTime;

/**
 * Finds, for addresses with a shared photo, a live incoming message from the address in a mailbox the user reads:
 * the message through which the photo of a recipient may be shown. Works per batch with a fixed number of queries,
 * whatever the number of addresses, and asks the index agent for the pairs it does not know yet.
 */
final class RecipientSenderAvatarResolver
{
	public const NEGATIVE_TTL = 3600;
	public const FULL_RECHECK_TTL = 86400;
	public const REQUEST_LIMIT = 50;

	private \Closure $userMailboxIds;
	private \Closure $scheduleIndexing;
	private \Closure $now;

	/**
	 * @param \Closure|null $userMailboxIds fn(int $userId): int[] - mailboxes the user reads.
	 * @param \Closure|null $scheduleIndexing fn(): void - makes sure the index agent runs.
	 * @param \Closure|null $now fn(): int - current timestamp.
	 */
	public function __construct(
		private readonly SenderAvatarMessageIndex $index = new SenderAvatarMessageIndex(),
		private readonly IncomingPlacementCheck $placements = new IncomingPlacementCheck(),
		?\Closure $userMailboxIds = null,
		?\Closure $scheduleIndexing = null,
		?\Closure $now = null,
	)
	{
		$this->userMailboxIds = $userMailboxIds
			?? static fn(int $userId): array => array_keys(MailboxTable::getUserMailboxes($userId, true))
		;
		$this->scheduleIndexing = $scheduleIndexing ?? SenderAvatarMessageIndexAgent::ensureScheduled(...);
		$this->now = $now ?? static fn(): int => time();
	}

	/**
	 * @param int $userId
	 * @param string[] $emails Normalized addresses with a shared photo that do not belong to employees.
	 * @param int[] $preferredMailboxIds Mailboxes of the rows of the batch; their pairs are requested first.
	 * @param array<string, array<int, int>> $knownWitnesses Checked incoming messages of the batch:
	 *                                                      address => [mailboxId => messageId].
	 * @return array<string, int> Address => grounding message id.
	 */
	public function resolve(int $userId, array $emails, array $preferredMailboxIds, array $knownWitnesses): array
	{
		if ($userId <= 0 || !Feature::isSenderAvatarAvailable())
		{
			return [];
		}

		$emails = array_values(array_unique(array_filter(
			array_map(static fn($email): string => trim((string)$email), $emails),
			static fn(string $email): bool => $email !== '',
		)));
		if ($emails === [])
		{
			return [];
		}

		$mailboxIds = $this->accessibleMailboxIds($userId);
		if ($mailboxIds === [])
		{
			return [];
		}

		$accessible = array_fill_keys($mailboxIds, true);
		$requested = array_fill_keys($emails, true);
		$witnesses = $this->filterWitnesses($knownWitnesses, $requested, $accessible);

		$indexed = [];
		$hasPending = false;
		foreach ($this->index->find($emails, $mailboxIds) as $row)
		{
			if (isset($accessible[$row['mailboxId']], $requested[$row['email']]))
			{
				$indexed[$row['email']][$row['mailboxId']] = $row;
				$hasPending = $hasPending || $row['state'] === SenderAvatarMessageTable::STATE_PENDING;
			}
		}

		$live = $this->checkLive($indexed, $witnesses);

		$result = [];
		$remember = [];
		foreach ($emails as $email)
		{
			foreach ($indexed[$email] ?? [] as $row)
			{
				if ($row['messageId'] > 0 && isset($live[$row['messageId']]))
				{
					$result[$email] = min($result[$email] ?? PHP_INT_MAX, $row['messageId']);
				}
			}

			foreach ($witnesses[$email] ?? [] as $mailboxId => $messageId)
			{
				if (!isset($live[$messageId]))
				{
					continue;
				}

				$result[$email] = min($result[$email] ?? PHP_INT_MAX, $messageId);
				$row = $indexed[$email][$mailboxId] ?? null;
				if ($row === null || $row['messageId'] <= 0 || !isset($live[$row['messageId']]))
				{
					$remember[$email][$mailboxId] = $messageId;
				}
			}
		}

		if ($remember !== [])
		{
			$this->index->remember($this->witnessList($remember));
		}

		// An address that already has a grounding message needs no scan of the other mailboxes of the user.
		$unresolved = array_values(array_filter($emails, static fn(string $email): bool => !isset($result[$email])));
		$requests = $this->collectRequests($unresolved, $mailboxIds, $preferredMailboxIds, $indexed, $live, $remember);
		if ($requests !== [])
		{
			$this->index->request($requests);
		}
		// A pending pair is not requested again, yet the agent may have removed itself meanwhile: it drops out
		// once it sees an empty queue or the feature off.
		if ($requests !== [] || $hasPending)
		{
			($this->scheduleIndexing)();
		}

		return $result;
	}

	/**
	 * @return int[]
	 */
	private function accessibleMailboxIds(int $userId): array
	{
		$ids = array_map(static fn($id): int => (int)$id, ($this->userMailboxIds)($userId));

		return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
	}

	/**
	 * @return array<string, array<int, int>>
	 */
	private function filterWitnesses(array $knownWitnesses, array $requested, array $accessible): array
	{
		$witnesses = [];
		foreach ($knownWitnesses as $email => $byMailbox)
		{
			$email = trim((string)$email);
			if (!isset($requested[$email]) || !is_array($byMailbox))
			{
				continue;
			}

			foreach ($byMailbox as $mailboxId => $messageId)
			{
				$mailboxId = (int)$mailboxId;
				$messageId = (int)$messageId;
				if ($messageId > 0 && isset($accessible[$mailboxId]))
				{
					$witnesses[$email][$mailboxId] = $messageId;
				}
			}
		}

		return $witnesses;
	}

	/**
	 * One check for the grounding messages of the index and the incoming messages of the batch. A message counts
	 * only while it is from the address it grounds; one claimed by two addresses grounds neither.
	 *
	 * @return array<int, true>
	 */
	private function checkLive(array $indexed, array $witnesses): array
	{
		$mailboxIdByMessageId = [];
		$senderByMessageId = [];
		$claim = static function (int $messageId, int $mailboxId, string $email) use (
			&$mailboxIdByMessageId,
			&$senderByMessageId,
		): void {
			$sender = $senderByMessageId[$messageId] ?? $email;
			$mailboxIdByMessageId[$messageId] = $mailboxId;
			$senderByMessageId[$messageId] = $sender === $email ? $email : '';
		};
		foreach ($indexed as $email => $rows)
		{
			foreach ($rows as $row)
			{
				if ($row['messageId'] > 0)
				{
					$claim($row['messageId'], $row['mailboxId'], (string)$email);
				}
			}
		}
		foreach ($witnesses as $email => $byMailbox)
		{
			foreach ($byMailbox as $mailboxId => $messageId)
			{
				$claim($messageId, $mailboxId, (string)$email);
			}
		}

		return array_fill_keys($this->placements->filterLive($mailboxIdByMessageId, $senderByMessageId), true);
	}

	/**
	 * Pairs the index has to (re)check: missing ones, dead grounding messages (from scratch) and negative answers
	 * older than the TTL. Pending pairs are already queued.
	 *
	 * A negative answer is checked again above its scanned bound once its request is older than NEGATIVE_TTL,
	 * and from scratch once its last full pass is older than FULL_RECHECK_TTL: a message below the bound keeps its
	 * id when it turns incoming, for example moved from the sent folder to the inbox.
	 *
	 * @return list<array{email: string, mailboxId: int, reset: bool}>
	 */
	private function collectRequests(
		array $emails,
		array $mailboxIds,
		array $preferredMailboxIds,
		array $indexed,
		array $live,
		array $remembered,
	): array
	{
		$accessible = array_fill_keys($mailboxIds, true);
		$ordered = [];
		foreach ($preferredMailboxIds as $mailboxId)
		{
			$mailboxId = (int)$mailboxId;
			if (isset($accessible[$mailboxId]))
			{
				$ordered[$mailboxId] = $mailboxId;
			}
		}
		$ordered += array_combine($mailboxIds, $mailboxIds);

		$now = ($this->now)();
		$staleBefore = $now - self::NEGATIVE_TTL;
		$fullBefore = $now - self::FULL_RECHECK_TTL;
		$requests = [];
		foreach ($ordered as $mailboxId)
		{
			foreach ($emails as $email)
			{
				if (isset($remembered[$email][$mailboxId]))
				{
					continue;
				}

				$reset = $this->requestKind($indexed[$email][$mailboxId] ?? null, $live, $staleBefore, $fullBefore);
				if ($reset === null)
				{
					continue;
				}

				$requests[] = ['email' => $email, 'mailboxId' => $mailboxId, 'reset' => $reset];
				if (count($requests) >= self::REQUEST_LIMIT)
				{
					return $requests;
				}
			}
		}

		return $requests;
	}

	/**
	 * @return bool|null Whether the pair is requested with reset; null - it is not requested.
	 */
	private function requestKind(?array $row, array $live, int $staleBefore, int $fullBefore): ?bool
	{
		if ($row === null)
		{
			return false;
		}

		if ($row['messageId'] > 0)
		{
			// A dead grounding message is forgotten: an incremental pass above the scanned bound would never
			// find the older live messages of the address.
			return isset($live[$row['messageId']]) ? null : true;
		}

		if ($row['state'] === SenderAvatarMessageTable::STATE_PENDING)
		{
			return null;
		}

		// The check date is that of the last full pass, the request date that of the last check of any kind.
		$fullCheck = $row['dateCheck'] ?? null;
		if (!$fullCheck instanceof DateTime || $fullCheck->getTimestamp() < $fullBefore)
		{
			return true;
		}

		$request = $row['dateRequest'] ?? null;

		return !$request instanceof DateTime || $request->getTimestamp() < $staleBefore ? false : null;
	}

	/**
	 * @return list<array{email: string, mailboxId: int, messageId: int}>
	 */
	private function witnessList(array $witnesses): array
	{
		$list = [];
		foreach ($witnesses as $email => $byMailbox)
		{
			foreach ($byMailbox as $mailboxId => $messageId)
			{
				$list[] = ['email' => $email, 'mailboxId' => $mailboxId, 'messageId' => $messageId];
			}
		}

		return $list;
	}
}
