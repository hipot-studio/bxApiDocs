<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Mail\Helper\MailboxAccess;
use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internals\MessageLabelTable;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\MailMessageUidTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

class LabelService
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_NOT_FOUND = 'LABEL_NOT_FOUND';
	public const ERROR_MAILBOX_MISMATCH = 'LABEL_MAILBOX_MISMATCH';
	public const ERROR_NAME_EMPTY = 'LABEL_NAME_EMPTY';
	public const ERROR_NAME_TOO_LONG = 'LABEL_NAME_TOO_LONG';
	public const ERROR_NAME_NOT_UNIQUE = 'LABEL_NAME_NOT_UNIQUE';
	public const ERROR_MAILBOX_ACCESS_DENIED = 'LABEL_MAILBOX_ACCESS_DENIED';
	public const ERROR_LIMIT_EXCEEDED = 'LABEL_LIMIT_EXCEEDED';
	public const ERROR_BATCH_TOO_LARGE = 'LABEL_BATCH_TOO_LARGE';
	public const ERROR_COLOR_INVALID = 'LABEL_COLOR_INVALID';
	public const ERROR_BINDINGS_FAILED = 'LABEL_BINDINGS_FAILED';

	private const DEFAULT_LIMIT = 30;
	private const NAME_MAX_LENGTH = LabelNameStorage::MAX_LENGTH;

	/**
	 * Checked before any query: the write path materializes labels x messages per mailbox.
	 */
	private const MAX_LABELS_PER_REQUEST = 50;
	private const MAX_MESSAGES_PER_REQUEST = 500;
	private const MAX_MAILBOXES_PER_REQUEST = 50;
	private const BINDINGS_INSERT_CHUNK_SIZE = 1000;
	private const BINDINGS_READ_CHUNK_SIZE = 1000;

	private ?LabelCountersService $countersService = null;
	private ?LabelRuleService $ruleService = null;
	private bool $deferRuleCounters = false;

	/** @var array<int, array<int, bool>> */
	private array $pendingRuleCounters = [];
	/** @var array<int, array<int, bool>> */
	private array $pendingRuleMessages = [];

	/**
	 * @return array{limit: int, count: int}
	 */
	public function getLimitState(int $userId): array
	{
		return [
			'limit' => max(0, (int)Option::get('mail', 'user_labels_limit', self::DEFAULT_LIMIT)),
			'count' => UserLabelTable::getCount(['=USER_ID' => $userId]),
		];
	}

	/**
	 * Not gated on LabelsFeature: the flag guards writes and onboarding, not the own label listing.
	 * Unread is always summed across mailboxes; mailboxUnread additionally scopes a mailbox listing.
	 */
	public function getList(int $userId, ?int $mailboxId = null): Result
	{
		return $this->readList($userId, $mailboxId, $mailboxId === null ? null : [$mailboxId]);
	}

	/**
	 * @param int[]|null $mailboxIds Mailboxes already resolved by the message list component, if available.
	 */
	public function getListForAllMail(int $userId, ?array $mailboxIds = null): Result
	{
		$mailboxIds ??= array_keys(MailboxTable::getUserMailboxes($userId));

		return $this->readList($userId, null, $mailboxIds);
	}

	public function getListForMailboxGrid(int $userId, int $mailboxId): Result
	{
		if ($mailboxId !== 0 && !isset(MailboxTable::getUserMailboxes($userId)[$mailboxId]))
		{
			$mailboxId = 0;
		}

		return $this->getList($userId, $mailboxId);
	}

	private function readList(int $userId, ?int $mailboxId, ?array $mailboxIds): Result
	{
		$result = new Result();

		$filter = ['=USER_ID' => $userId];
		if ($mailboxIds !== null)
		{
			$filter['@MAILBOX_ID'] = array_values(array_unique([0, ...$mailboxIds]));
		}

		$rows = UserLabelTable::getList([
			'select' => ['ID', 'USER_ID', 'NAME', 'MAILBOX_ID', 'SORT', 'COLOR'],
			'filter' => $filter,
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();

		$labelIds = array_map(static fn (array $row): int => (int)$row['ID'], $rows);
		$counters = $this->getCountersService()->getCountersForLabelIds($labelIds);
		$mailboxCounters = $mailboxId > 0
			? $this->getCountersService()->getCountersForLabelIds($labelIds, $mailboxId)
			: [];

		$labels = [];
		foreach ($rows as $row)
		{
			$dto = $this->toDto($row);
			$dto['unread'] = $counters[(int)$row['ID']] ?? 0;
			if ($mailboxId > 0)
			{
				$dto['mailboxUnread'] = $mailboxCounters[(int)$row['ID']] ?? 0;
			}
			$labels[] = $dto;
		}

		$result->setData(['labels' => $labels]);

		return $result;
	}

	/**
	 * Only the caller's own labels: a shared mailbox never exposes other users' bindings.
	 *
	 * @return int[]
	 */
	public function getMessageLabelIds(int $userId, int $mailboxId, int $messageId): array
	{
		if ($userId <= 0 || $mailboxId <= 0 || $messageId <= 0)
		{
			return [];
		}

		$boundLabelIds = array_map(
			static fn (array $row): int => (int)$row['LABEL_ID'],
			MessageLabelTable::getList([
				'select' => ['LABEL_ID'],
				'filter' => [
					'=MAILBOX_ID' => $mailboxId,
					'=MESSAGE_ID' => $messageId,
				],
			])->fetchAll(),
		);
		return $this->filterOwnLabelIds($userId, $boundLabelIds);
	}

	/**
	 * Labels of a whole page of messages at once: the list draws them on every row, and asking per
	 * row would put one query behind each message.
	 *
	 * @param int[] $messageIds
	 * @return array<int, int[]> Label ids of the caller, by message id; a message without them is absent.
	 */
	public function getLabelIdsByMessages(int $userId, int $mailboxId, array $messageIds): array
	{
		return $this->getLabelIdsByMailboxMessages($userId, [$mailboxId => $messageIds])[$mailboxId] ?? [];
	}

	/**
	 * Ownership is read once for a page spanning several mailboxes; it is never cached between pages.
	 *
	 * @param array<int, int[]> $messageIdsByMailbox
	 * @return array<int, array<int, int[]>>
	 */
	public function getLabelIdsByMailboxMessages(int $userId, array $messageIdsByMailbox): array
	{
		if ($userId <= 0 || $messageIdsByMailbox === [])
		{
			return [];
		}

		$ownLabelIds = $this->findLabelIds(['=USER_ID' => $userId]);
		if ($ownLabelIds === [])
		{
			return [];
		}

		$byMailbox = [];
		foreach ($messageIdsByMailbox as $mailboxId => $messageIds)
		{
			$mailboxId = (int)$mailboxId;
			$messageIds = array_values(array_filter(array_map('intval', $messageIds)));
			if ($mailboxId <= 0 || $messageIds === [])
			{
				continue;
			}

			$rows = MessageLabelTable::getList([
				'select' => ['LABEL_ID', 'MESSAGE_ID'],
				'filter' => [
					'=MAILBOX_ID' => $mailboxId,
					'@MESSAGE_ID' => $messageIds,
					'@LABEL_ID' => $ownLabelIds,
				],
			]);
			while ($row = $rows->fetch())
			{
				$byMailbox[$mailboxId][(int)$row['MESSAGE_ID']][] = (int)$row['LABEL_ID'];
			}
		}

		return $byMailbox;
	}

	/**
	 * Label ids of the caller attached to every message of the set. The group selector shows this as
	 * its current state, so a partially present label starts unchecked.
	 *
	 * @param string[] $ids
	 * @return int[]
	 */
	public function getCommonMessageLabelIds(int $userId, array $ids): array
	{
		if ($userId <= 0 || $ids === [] || count($ids) > self::MAX_MESSAGES_PER_REQUEST)
		{
			return [];
		}

		$groups = $this->groupIdsByMailbox($ids);
		if (count($groups) > self::MAX_MAILBOXES_PER_REQUEST)
		{
			return [];
		}

		$ownLabelIds = $this->findLabelIds(['=USER_ID' => $userId]);
		if ($ownLabelIds === [])
		{
			return [];
		}

		$messagesTotal = 0;
		$countByLabel = [];

		foreach ($groups as $mailboxId => $group)
		{
			$mailboxId = (int)$mailboxId;
			// A foreign mailbox stays indistinguishable from a nonexistent one.
			if (!MailboxAccess::hasUserAccessToMailbox($mailboxId, $userId, true))
			{
				continue;
			}

			$messageIds = $this->resolveMessageIds($mailboxId, $group['uidIds']);
			if ($messageIds === [])
			{
				continue;
			}

			$messagesTotal += count($messageIds);

			$rows = MessageLabelTable::getList([
				'select' => ['LABEL_ID'],
				'filter' => [
					'=MAILBOX_ID' => $mailboxId,
					'@MESSAGE_ID' => $messageIds,
					'@LABEL_ID' => $ownLabelIds,
				],
			]);
			while ($row = $rows->fetch())
			{
				$labelId = (int)$row['LABEL_ID'];
				$countByLabel[$labelId] = ($countByLabel[$labelId] ?? 0) + 1;
			}
		}

		if ($messagesTotal === 0)
		{
			return [];
		}

		return array_keys(array_filter(
			$countByLabel,
			static fn (int $count): bool => $count === $messagesTotal,
		));
	}

	/**
	 * @param int[] $labelIds
	 * @return int[]
	 */
	private function filterOwnLabelIds(int $userId, array $labelIds): array
	{
		if ($labelIds === [])
		{
			return [];
		}

		return array_map(
			static fn (array $row): int => (int)$row['ID'],
			UserLabelTable::getList([
				'select' => ['ID'],
				'filter' => [
					'=USER_ID' => $userId,
					'@ID' => $labelIds,
				],
			])->fetchAll(),
		);
	}

	/**
	 * @return int[]
	 */
	public function getMessageLabelIdsByCompositeId(int $userId, string $id): array
	{
		$grouped = $this->groupIdsByMailbox([$id]);
		if ($grouped === [])
		{
			return [];
		}

		$mailboxId = (int)array_key_first($grouped);
		// A foreign mailbox stays indistinguishable from a nonexistent one, as in the batch path.
		if (!MailboxAccess::hasUserAccessToMailbox($mailboxId, $userId, true))
		{
			return [];
		}

		$messageIds = $this->resolveMessageIds($mailboxId, $grouped[$mailboxId]['uidIds']);
		if ($messageIds === [])
		{
			return [];
		}

		return $this->getMessageLabelIds($userId, $mailboxId, $messageIds[0]);
	}

	/**
	 * Idempotent; a label pinned to a mailbox is rejected for messages of any other mailbox.
	 *
	 * @param int[] $labelIds
	 * @param string[] $ids Composite "{uidId}-{mailboxId}" identifiers of mail.message.* actions.
	 */
	public function assign(int $userId, array $labelIds, array $ids): Result
	{
		return $this->applyBindings($userId, $labelIds, $ids, true);
	}

	/**
	 * @param int[] $labelIds
	 * @param string[] $ids
	 */
	public function unassign(int $userId, array $labelIds, array $ids): Result
	{
		return $this->applyBindings($userId, $labelIds, $ids, false);
	}

	/**
	 * Same checks as assign(), for in-module callers holding a stored b_mail_message.ID. Idempotent.
	 *
	 * @param int[] $labelIds
	 */
	public function assignToMessage(int $userId, int $mailboxId, int $messageId, array $labelIds): Result
	{
		return $this->writeSingleMessageBindings($userId, $mailboxId, $messageId, $labelIds, true);
	}

	/**
	 * @param int[] $labelIds
	 */
	public function unassignFromMessage(int $userId, int $mailboxId, int $messageId, array $labelIds): Result
	{
		return $this->writeSingleMessageBindings($userId, $mailboxId, $messageId, $labelIds, false);
	}

	/**
	 * @internal Rule engine only. Attaches labels to a message WITHOUT any ownership or mailbox-access
	 * check - the caller (RuleApplier) has already established both. Label scope is still enforced, but
	 * a label pinned to another mailbox is dropped silently instead of failing the call: the set comes
	 * from rule matching rather than from an explicit user request, so the labels that do fit the
	 * mailbox must still be applied. The checked entry points are assign()/assignToMessage().
	 * Idempotent; counters are recomputed authoritatively for the affected labels, at the end of a
	 * receiver batch when beginRuleCounterBatch() was called, immediately otherwise.
	 *
	 * Runs behind the same lock as the removal cascade, and for the same reason: this one is applied
	 * from the queue while the user removes a label from his browser, so the two meet in the ordinary
	 * course of things rather than by coincidence. Without the lock a removal committed between the
	 * scope check and the write leaves a binding of a label nobody owns any more. Immediate recounts
	 * hold this lock too; deferred ones re-acquire it and skip removed labels before writing counters.
	 *
	 * @param int[] $labelIds
	 */
	public function assignByRules(int $mailboxId, int $messageId, array $labelIds): void
	{
		$labelIds = $this->normalizeLabelIds($labelIds);
		if ($mailboxId <= 0 || $messageId <= 0 || $labelIds === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$this->lockLabelRows($labelIds);

			// A label removed by now holds no row, so it has no scope and does not fit any mailbox.
			$fittingLabelIds = $this->filterLabelsFittingMailbox($labelIds, $mailboxId);
			if ($fittingLabelIds !== [])
			{
				$this->insertBindings($mailboxId, $fittingLabelIds, [$messageId]);
				if ($this->deferRuleCounters)
				{
					foreach ($fittingLabelIds as $labelId)
					{
						$this->pendingRuleCounters[$mailboxId][$labelId] = true;
					}
				}
				else
				{
					$this->getCountersService()->recalculateForLabels($mailboxId, $fittingLabelIds);
				}
			}
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}

		$connection->commitTransaction();
	}

	/**
	 * @internal Receiver only: acknowledgements must wait for flushRuleCounterBatch().
	 */
	public function beginRuleCounterBatch(): void
	{
		$this->pendingRuleCounters = [];
		$this->pendingRuleMessages = [];
		$this->deferRuleCounters = true;
	}

	/**
	 * @internal Receiver only. A retry must recover persisted bindings even if its rule no longer matches.
	 */
	public function includeMessageInRuleCounterBatch(int $mailboxId, int $messageId): void
	{
		if ($this->deferRuleCounters && $mailboxId > 0 && $messageId > 0)
		{
			$this->pendingRuleMessages[$mailboxId][$messageId] = true;
		}
	}

	/**
	 * @internal Re-lock labels before recounting: a removal after the binding write must not recreate
	 * its counter. Failure is propagated so that the receiver leaves the jobs available for retry.
	 */
	public function flushRuleCounterBatch(): void
	{
		$pending = $this->pendingRuleCounters;
		$messages = $this->pendingRuleMessages;
		$this->pendingRuleCounters = [];
		$this->pendingRuleMessages = [];
		$this->deferRuleCounters = false;
		$connection = Application::getConnection();

		foreach ($messages as $mailboxId => $messageIds)
		{
			foreach (array_chunk(array_keys($messageIds), self::BINDINGS_READ_CHUNK_SIZE) as $messageChunk)
			{
				$bindings = MessageLabelTable::query()
					->setSelect(['LABEL_ID'])
					->where('MAILBOX_ID', $mailboxId)
					->whereIn('MESSAGE_ID', $messageChunk)
					->exec()
				;
				while ($binding = $bindings->fetch())
				{
					$pending[$mailboxId][(int)$binding['LABEL_ID']] = true;
				}
			}
		}

		foreach ($pending as $mailboxId => $labels)
		{
			$labelIds = array_keys($labels);
			sort($labelIds, SORT_NUMERIC);
			$connection->startTransaction();
			try
			{
				$existingLabelIds = $this->lockLabelRows($labelIds);
				GenerationScope::invalidateActivePointerCache($mailboxId);
				$this->getCountersService()->recalculateForLabels($mailboxId, $existingLabelIds);
			}
			catch (\Throwable $exception)
			{
				$this->rollback($connection);

				throw $exception;
			}

			$connection->commitTransaction();
		}
	}

	/**
	 * $mailboxId 0 creates a global label, visible in every mailbox of the user. An empty $color
	 * stores no color, which reads back as the default one.
	 *
	 * $rules are the auto-label rules the label is created with, each one a set of conditions joined
	 * by AND. They are written together with the label in one transaction, so a label that carries
	 * rules never exists without them: the form offers both at once, and a half-saved outcome would
	 * leave the user with a label that silently labels nothing. Errors about a rule name it in
	 * `ruleIndex` of their custom data.
	 *
	 * @param array<int, mixed> $rules
	 */
	public function add(int $userId, string $name, int $mailboxId = 0, string $color = '', array $rules = []): Result
	{
		$result = new Result();

		$name = $this->normalizeName($name);
		if ($name === '')
		{
			$result->addError($this->error(self::ERROR_NAME_EMPTY, 'Label name is empty'));

			return $result;
		}
		if (mb_strlen($name) > self::NAME_MAX_LENGTH)
		{
			$result->addError($this->error(self::ERROR_NAME_TOO_LONG, 'Label name is too long'));

			return $result;
		}
		$encodeName = LabelNameStorage::requiresEncoding();
		if (($storageError = $this->validateStoredName($name, $encodeName)) !== null)
		{
			$result->addError($storageError);

			return $result;
		}

		$color = $this->normalizeColor($color);
		if ($color === null)
		{
			$result->addError($this->error(self::ERROR_COLOR_INVALID, 'Label color is outside the palette'));

			return $result;
		}

		if ($mailboxId < 0)
		{
			$result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));

			return $result;
		}
		if ($mailboxId > 0 && !MailboxAccess::hasUserAccessToMailbox($mailboxId, $userId, true))
		{
			$result->addError($this->error(self::ERROR_MAILBOX_ACCESS_DENIED, 'Mailbox access denied'));

			return $result;
		}

		// The rules are checked before the label is written: a rejected rule must not cost a rollback,
		// and the answer about it is the same whether the label would have been created or not.
		$normalizedRules = $rules === [] ? [] : $this->getRuleService()->normalizeRulesOfNewLabel($rules, $result);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$labelId = $this->writeLabelWithRules($userId, $mailboxId, $name, $color, $normalizedRules, $result, $encodeName);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$result->setData(['label' => $this->getDto($labelId)]);

		return $result;
	}

	/**
	 * The label and the rules it was created with go in one transaction: separately, a failed rule
	 * would leave behind a label that looks configured and labels nothing.
	 *
	 * @param array<int, array<int, array{TYPE: string, VALUE: string}>> $normalizedRules
	 * @return int Id of the label, 0 when $result failed.
	 */
	private function writeLabelWithRules(
		int $userId,
		int $mailboxId,
		string $name,
		string $color,
		array $normalizedRules,
		Result $result,
		bool $encodeName,
	): int
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$this->lockUserRow($userId);

			if (($reachedLimit = $this->getReachedLimit($userId)) !== null)
			{
				$result->addError(new Error('Labels limit exceeded', self::ERROR_LIMIT_EXCEEDED, ['limit' => $reachedLimit]));
				$connection->commitTransaction();

				return 0;
			}

			if ($this->nameExists($userId, $mailboxId, $name, $encodeName))
			{
				$result->addError($this->error(self::ERROR_NAME_NOT_UNIQUE, 'Label name is not unique'));
				$connection->commitTransaction();

				return 0;
			}

			$addResult = UserLabelTable::add([
				'USER_ID' => $userId,
				'MAILBOX_ID' => $mailboxId,
				'NAME' => $name,
				'COLOR' => $color,
				'DATE_INSERT' => new DateTime(),
			]);
		}
		catch (DuplicateEntryException)
		{
			$this->rollback($connection);
			$result->addError($this->error(self::ERROR_NAME_NOT_UNIQUE, 'Label name is not unique'));

			return 0;
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}

		if (!$addResult->isSuccess())
		{
			$this->rollback($connection);
			$result->addErrors($addResult->getErrors());

			return 0;
		}

		$labelId = (int)$addResult->getId();

		if ($normalizedRules !== [])
		{
			try
			{
				$rulesResult = $this->getRuleService()->writeRulesOfNewLabel($labelId, $normalizedRules);
			}
			catch (\Throwable $exception)
			{
				$this->rollback($connection);

				throw $exception;
			}

			if (!$rulesResult->isSuccess())
			{
				$this->rollback($connection);
				$result->addErrors($rulesResult->getErrors());

				return 0;
			}
		}

		$connection->commitTransaction();

		return $labelId;
	}

	/**
	 * A null $color keeps the color the label has now; an empty string clears it to the default one.
	 */
	public function rename(int $userId, int $labelId, string $name, ?string $color = null): Result
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$this->lockUserRow($userId);
			$result = $this->writeRename($userId, $labelId, $name, $color);
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$this->rollback($connection);

			return $result;
		}

		$connection->commitTransaction();

		return $result;
	}

	/**
	 * Saves a label and its rule changes atomically, preserving the standalone rename contract.
	 * Lock order: user, label, existing rules by id, conditions, then rule generation.
	 */
	public function saveForm(
		int $userId,
		int $labelId,
		string $name,
		?string $color = null,
		array $deletedRuleIds = [],
		array $rules = [],
	): Result
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->lockUserRow($userId);
			$result = $this->writeRename($userId, $labelId, $name, $color);
			if ($result->isSuccess())
			{
				$rulesResult = $this->getRuleService()->writeFormChanges($userId, $labelId, $deletedRuleIds, $rules);
				if ($rulesResult->isSuccess())
				{
					$result->setData($result->getData() + $rulesResult->getData());
				}
				else
				{
					$result->addErrors($rulesResult->getErrors());
				}
			}
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$this->rollback($connection);

			return $result;
		}
		$connection->commitTransaction();

		return $result;
	}

	/**
	 * The label row is locked before it is checked for existence: read without the lock, it can be
	 * dropped by the removal cascade between that check and the update, and the rename then reports
	 * success for a label that is gone.
	 */
	private function writeRename(int $userId, int $labelId, string $name, ?string $color): Result
	{
		$result = new Result();

		$label = $this->lockLabelRow($labelId);
		$accessError = $this->checkOwnedLabel($label, $userId);
		if ($accessError !== null)
		{
			$result->addError($accessError);

			return $result;
		}

		$name = $this->normalizeName($name);
		if ($name === '')
		{
			$result->addError($this->error(self::ERROR_NAME_EMPTY, 'Label name is empty'));

			return $result;
		}
		$encodeName = LabelNameStorage::requiresEncoding();
		$fields = [];
		if ($name !== ($this->findLabelRow($labelId)['NAME'] ?? null))
		{
			if (mb_strlen($name) > self::NAME_MAX_LENGTH)
			{
				$result->addError($this->error(self::ERROR_NAME_TOO_LONG, 'Label name is too long'));

				return $result;
			}
			if (($storageError = $this->validateStoredName($name, $encodeName)) !== null)
			{
				$result->addError($storageError);

				return $result;
			}

			$fields['NAME'] = $name;
		}
		if ($color !== null)
		{
			$color = $this->normalizeColor($color);
			if ($color === null)
			{
				$result->addError($this->error(self::ERROR_COLOR_INVALID, 'Label color is outside the palette'));

				return $result;
			}

			$fields['COLOR'] = $color;
		}

		if (isset($fields['NAME']) && $this->nameExists($userId, (int)$label['MAILBOX_ID'], $name, $encodeName, $labelId))
		{
			$result->addError($this->error(self::ERROR_NAME_NOT_UNIQUE, 'Label name is not unique'));

			return $result;
		}

		try
		{
			$updateResult = UserLabelTable::update($labelId, $fields);
		}
		catch (DuplicateEntryException)
		{
			$result->addError($this->error(self::ERROR_NAME_NOT_UNIQUE, 'Label name is not unique'));

			return $result;
		}

		if (!$updateResult->isSuccess())
		{
			$result->addErrors($updateResult->getErrors());

			return $result;
		}

		$dto = $this->getDto($labelId);
		$dto['unread'] = $this->getCountersService()->getCountersForLabelIds([$labelId])[$labelId] ?? 0;

		$result->setData(['label' => $dto]);

		return $result;
	}

	public function delete(int $userId, int $labelId): Result
	{
		$result = new Result();

		$label = $this->findLabelRow($labelId);
		$accessError = $this->checkOwnedLabel($label, $userId);
		if ($accessError !== null)
		{
			$result->addError($accessError);

			return $result;
		}

		$this->deleteLabels([$labelId]);

		return $result;
	}

	/**
	 * Bindings of every user in the mailbox and labels pinned to it go away; global labels only lose
	 * their bindings. Counter removal queues a push that reads the totals after the transaction.
	 */
	public function deleteByMailbox(int $mailboxId): void
	{
		if ($mailboxId <= 0)
		{
			return;
		}

		MessageLabelTable::deleteByFilter(['=MAILBOX_ID' => $mailboxId]);

		$this->deleteLabels($this->findLabelIds(['=MAILBOX_ID' => $mailboxId]));
		$this->getCountersService()->deleteForMailbox($mailboxId);
	}

	public function deleteByUser(int $userId): void
	{
		if ($userId <= 0)
		{
			return;
		}

		$this->deleteLabels($this->findLabelIds(['=USER_ID' => $userId]));
	}

	/**
	 * Owner change: the previous owner loses his bindings here and his labels pinned to the mailbox.
	 * Bindings of other users in the same mailbox are untouched.
	 * The caller is responsible for handling exceptions, including counter recalculation failures.
	 */
	public function detachUserFromMailbox(int $userId, int $mailboxId): void
	{
		if ($userId <= 0 || $mailboxId <= 0)
		{
			return;
		}

		$pinnedLabelIds = $this->findLabelIds(['=USER_ID' => $userId, '=MAILBOX_ID' => $mailboxId]);
		$globalLabelIds = $this->findLabelIds(['=USER_ID' => $userId, '=MAILBOX_ID' => 0]);

		// Read before the bindings go away: only labels that had one here need a recount.
		$boundLabelIds = $globalLabelIds === [] ? [] : $this->findBoundLabelIds($mailboxId);

		$ownLabelIds = array_merge($pinnedLabelIds, $globalLabelIds);
		if ($ownLabelIds !== [])
		{
			MessageLabelTable::deleteByFilter([
				'=MAILBOX_ID' => $mailboxId,
				'@LABEL_ID' => $ownLabelIds,
			]);
		}

		$this->deleteLabels($pinnedLabelIds);
		$this->getCountersService()->recalculateForLabels(
			$mailboxId,
			array_values(array_intersect($globalLabelIds, $boundLabelIds)),
		);
	}

	/**
	 * Everything hanging off a label goes before the label itself, and the whole cascade is one
	 * transaction: split into separate ones, a removal that has already dropped the rules of a label
	 * still drops the label afterwards, so a save committed in between leaves rows nobody owns.
	 *
	 * The rules go last before the labels: their removal ends on the rule generation counter, and
	 * that lock comes after every other one, as on the write path of a rule.
	 *
	 * @param int[] $labelIds
	 */
	private function deleteLabels(array $labelIds): void
	{
		$labelIds = $this->normalizeLabelIds($labelIds);
		if ($labelIds === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$this->lockLabelRows($labelIds);

			MessageLabelTable::deleteByFilter(['@LABEL_ID' => $labelIds]);
			$this->getCountersService()->deleteForLabels($labelIds);
			$this->getRuleService()->deleteByLabels($labelIds);
			UserLabelTable::deleteByFilter(['@ID' => $labelIds]);
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			throw $exception;
		}

		$connection->commitTransaction();
	}

	/**
	 * The lock comes first because a save of a rule takes this very row as its own first step, so
	 * removal and save queue up on one resource instead of interleaving. It is taken by primary key
	 * because a locking read over a secondary index locks the gaps around the rows it finds, and two
	 * writes for different labels sharing a gap would wait for each other. Ascending order of the
	 * identifier keeps two mass removals with intersecting sets from meeting head-on.
	 *
	 * @param int[] $labelIds
	 * @return int[] Labels still present in the locking read.
	 */
	private function lockLabelRows(array $labelIds): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$rows = $connection->query(sprintf(
			'SELECT %1$s FROM %2$s WHERE %1$s IN (%3$s) ORDER BY %1$s ASC FOR UPDATE',
			$sqlHelper->quote('ID'),
			$sqlHelper->quote(UserLabelTable::getTableName()),
			implode(', ', $labelIds),
		))->fetchAll();

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * A locking read by primary key, the single-row counterpart of lockLabelRows(): unlike a plain
	 * read it answers with the latest committed row and holds it until the transaction ends.
	 */
	private function lockLabelRow(int $labelId): ?array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$row = $connection->query(sprintf(
			'SELECT %1$s, %2$s, %3$s FROM %4$s WHERE %1$s = %5$u FOR UPDATE',
			$sqlHelper->quote('ID'),
			$sqlHelper->quote('USER_ID'),
			$sqlHelper->quote('MAILBOX_ID'),
			$sqlHelper->quote(UserLabelTable::getTableName()),
			$labelId,
		))->fetch();

		return $row === false ? null : $row;
	}

	/**
	 * A nested rollback reports its own failure on top of the one being handled, and that one is the
	 * cause worth keeping.
	 */
	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}

	/**
	 * @return int[]
	 */
	private function findLabelIds(array $filter): array
	{
		return array_map(
			static fn (array $row): int => (int)$row['ID'],
			UserLabelTable::getList(['select' => ['ID'], 'filter' => $filter])->fetchAll(),
		);
	}

	/**
	 * Distinct labels of any user with a binding in the mailbox.
	 *
	 * @return int[]
	 */
	private function findBoundLabelIds(int $mailboxId): array
	{
		return array_map(
			static fn (array $row): int => (int)$row['LABEL_ID'],
			MessageLabelTable::getList([
				'select' => ['LABEL_ID'],
				'filter' => ['=MAILBOX_ID' => $mailboxId],
				'group' => ['LABEL_ID'],
			])->fetchAll(),
		);
	}

	private function applyBindings(int $userId, array $labelIds, array $ids, bool $assign): Result
	{
		$batchError = $this->checkBatchLimits($labelIds, $ids);
		if ($batchError !== null)
		{
			return (new Result())->addError($batchError);
		}

		$grouped = $this->groupIdsByMailbox($ids);
		if (count($grouped) > self::MAX_MAILBOXES_PER_REQUEST)
		{
			return (new Result())->addError($this->error(self::ERROR_BATCH_TOO_LARGE, 'Batch is too large'));
		}

		$groups = [];
		foreach ($grouped as $mailboxId => $group)
		{
			$messageIdsByUid = $this->resolveMessageIdsByUid($mailboxId, $group['uidIds']);
			$messageIds = [];
			$compositeIds = [];
			foreach ($group['uidIds'] as $index => $uidId)
			{
				if (isset($messageIdsByUid[$uidId]))
				{
					$messageIds[$messageIdsByUid[$uidId]] = true;
					$compositeIds[] = $group['compositeIds'][$index];
				}
			}

			$groups[$mailboxId] = [
				'messageIds' => array_keys($messageIds),
				'compositeIds' => $compositeIds,
			];
		}

		return $this->writeMessageBindings($userId, $labelIds, $groups, $assign);
	}

	/**
	 * A message outside the mailbox answers access-denied, indistinguishable from no mailbox access.
	 *
	 * @param int[] $labelIds
	 */
	private function writeSingleMessageBindings(int $userId, int $mailboxId, int $messageId, array $labelIds, bool $assign): Result
	{
		$batchError = $this->checkBatchLimits($labelIds, []);
		if ($batchError !== null)
		{
			return (new Result())->addError($batchError);
		}

		if ($mailboxId <= 0 || $messageId <= 0)
		{
			return (new Result())->addError($this->error(self::ERROR_NOT_FOUND, 'Invalid mailbox or message id'));
		}

		if (!$this->messageBelongsToMailbox($mailboxId, $messageId))
		{
			return (new Result())->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));
		}

		return $this->writeMessageBindings($userId, $labelIds, $this->singleMessageGroup($mailboxId, $messageId), $assign);
	}

	/**
	 * @return array<int, array{messageIds: int[], compositeIds: string[]}>
	 */
	private function singleMessageGroup(int $mailboxId, int $messageId): array
	{
		if ($mailboxId <= 0 || $messageId <= 0)
		{
			return [];
		}

		return [$mailboxId => ['messageIds' => [$messageId], 'compositeIds' => []]];
	}

	private function messageBelongsToMailbox(int $mailboxId, int $messageId): bool
	{
		return MailMessageTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=ID' => $messageId,
				'=MAILBOX_ID' => $mailboxId,
			],
		]) !== null;
	}

	/**
	 * Shared write path of both entry points. Every group is checked before the first write.
	 * The entire batch is written in one transaction under label locks; a failure rolls back every
	 * mailbox. processedIds echoes visible composite ids (empty for the message-id path).
	 *
	 * @param int[] $labelIds
	 * @param array<int, array{messageIds: int[], compositeIds: string[]}> $groups
	 */
	private function writeMessageBindings(int $userId, array $labelIds, array $groups, bool $assign): Result
	{
		$result = new Result();

		$labelIds = $this->normalizeLabelIds($labelIds);
		if ($labelIds === [] || $groups === [])
		{
			return $result->setData(['processedIds' => []]);
		}

		$labelRows = $this->findLabelRows($labelIds);

		$ownershipError = $this->validateOwnedLabels($userId, $labelIds, $labelRows);
		if ($ownershipError !== null)
		{
			$result->addError($ownershipError);

			return $result;
		}

		$labelScopes = $assign ? $this->getLabelScopes($labelIds, $labelRows) : [];

		foreach ($groups as $mailboxId => $group)
		{
			$mailboxId = (int)$mailboxId;
			if (!MailboxAccess::hasUserAccessToMailbox($mailboxId, $userId, true))
			{
				$result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));

				continue;
			}

			if ($assign && !$this->labelsFitMailbox($labelScopes, $mailboxId))
			{
				$result->addError($this->error(self::ERROR_MAILBOX_MISMATCH, 'Label is pinned to another mailbox'));
			}
		}

		if (!$result->isSuccess())
		{
			return $result->setData(['processedIds' => []]);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		$processedIds = [];
		try
		{
			if (count($this->lockLabelRows($labelIds)) !== count($labelIds))
			{
				$this->rollback($connection);

				return $result->addError($this->error(self::ERROR_NOT_FOUND, 'Label not found'))
					->setData(['processedIds' => []]);
			}

			foreach ($groups as $mailboxId => $group)
			{
				if ($group['messageIds'] === [])
				{
					continue;
				}

				$this->writeBindings((int)$mailboxId, $group['messageIds'], $labelIds, $assign);
				$this->getCountersService()->recalculateForLabels((int)$mailboxId, $labelIds);
				$processedIds = array_merge($processedIds, $group['compositeIds']);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $result->addError($this->error(self::ERROR_BINDINGS_FAILED, 'Failed to update label bindings'))
				->setData(['processedIds' => []]);
		}

		return $result->setData(['processedIds' => $processedIds]);
	}

	/**
	 * @param int[] $messageIds
	 * @param int[] $labelIds
	 */
	private function writeBindings(int $mailboxId, array $messageIds, array $labelIds, bool $assign): void
	{
		if ($assign)
		{
			$this->insertBindings($mailboxId, $labelIds, $messageIds);

			return;
		}

		MessageLabelTable::deleteByFilter([
			'@LABEL_ID' => $labelIds,
			'=MAILBOX_ID' => $mailboxId,
			'@MESSAGE_ID' => $messageIds,
		]);
	}

	/**
	 * @param int[] $labelIds
	 * @param string[] $ids
	 */
	private function checkBatchLimits(array $labelIds, array $ids): ?Error
	{
		if (count($labelIds) > self::MAX_LABELS_PER_REQUEST || count($ids) > self::MAX_MESSAGES_PER_REQUEST)
		{
			return $this->error(self::ERROR_BATCH_TOO_LARGE, 'Batch is too large');
		}

		return null;
	}

	/**
	 * @param int[] $labelIds
	 * @return array<int, array> Label id => row.
	 */
	private function findLabelRows(array $labelIds): array
	{
		$labelRows = [];
		$rows = UserLabelTable::getList([
			'select' => ['ID', 'USER_ID', 'MAILBOX_ID'],
			'filter' => ['@ID' => $labelIds],
		]);
		while ($row = $rows->fetch())
		{
			$labelRows[(int)$row['ID']] = $row;
		}

		return $labelRows;
	}

	/**
	 * @param int[] $labelIds
	 * @param array<int, array> $labelRows
	 */
	private function validateOwnedLabels(int $userId, array $labelIds, array $labelRows): ?Error
	{
		foreach ($labelIds as $labelId)
		{
			$error = $this->checkOwnedLabel($labelRows[(int)$labelId] ?? null, $userId);
			if ($error !== null)
			{
				return $error;
			}
		}

		return null;
	}

	/**
	 * @param int[] $labelIds
	 * @param array<int, array> $labelRows
	 * @return array<int, int> Label id => scope (MAILBOX_ID).
	 */
	private function getLabelScopes(array $labelIds, array $labelRows): array
	{
		$scopes = [];
		foreach ($labelIds as $labelId)
		{
			$labelId = (int)$labelId;
			if (isset($labelRows[$labelId]))
			{
				$scopes[$labelId] = (int)$labelRows[$labelId]['MAILBOX_ID'];
			}
		}

		return $scopes;
	}

	/**
	 * Scope 0 fits every mailbox of the owner; a null scope is a gone label and fits nothing.
	 */
	private function labelFitsMailbox(?int $labelScope, int $mailboxId): bool
	{
		return $labelScope === 0 || $labelScope === $mailboxId;
	}

	/**
	 * @param array<int, int> $labelScopes
	 */
	private function labelsFitMailbox(array $labelScopes, int $mailboxId): bool
	{
		foreach ($labelScopes as $labelScope)
		{
			if (!$this->labelFitsMailbox($labelScope, $mailboxId))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param int[] $labelIds
	 * @return int[]
	 */
	private function filterLabelsFittingMailbox(array $labelIds, int $mailboxId): array
	{
		$labelScopes = $this->getLabelScopes($labelIds, $this->findLabelRows($labelIds));

		$fitting = [];
		foreach ($labelIds as $labelId)
		{
			if ($this->labelFitsMailbox($labelScopes[$labelId] ?? null, $mailboxId))
			{
				$fitting[] = $labelId;
			}
		}

		return $fitting;
	}

	/**
	 * @param string[] $ids Composite "{uidId}-{mailboxId}" identifiers.
	 * @return array<int, array{compositeIds: string[], uidIds: string[]}>
	 */
	private function groupIdsByMailbox(array $ids): array
	{
		$grouped = [];
		foreach ($ids as $id)
		{
			if (!is_scalar($id))
			{
				continue;
			}

			$parts = explode('-', (string)$id, 2);
			if (count($parts) !== 2)
			{
				continue;
			}

			[$uidId, $mailboxId] = $parts;
			$mailboxId = (int)$mailboxId;
			if ($mailboxId <= 0 || $uidId === '')
			{
				continue;
			}

			$grouped[$mailboxId]['compositeIds'][] = (string)$id;
			$grouped[$mailboxId]['uidIds'][] = $uidId;
		}

		return $grouped;
	}

	/**
	 * @param string[] $uidIds
	 * @return int[]
	 */
	private function resolveMessageIds(int $mailboxId, array $uidIds): array
	{
		return array_values(array_unique($this->resolveMessageIdsByUid($mailboxId, $uidIds)));
	}

	/**
	 * @param string[] $uidIds
	 * @return array<string, int>
	 */
	private function resolveMessageIdsByUid(int $mailboxId, array $uidIds): array
	{
		$rows = MailMessageUidTable::getList([
			'select' => ['ID', 'MESSAGE_ID'],
			/*
				The scope belongs here as it does in every other command over a placement: a request
				from a page opened before the source of the mailbox changed names a placement of the
				retained generation, and without it the labels of an invisible letter would change
				while every other command over the same row is refused.
			*/
			'filter' => GenerationScope::forMailbox($mailboxId)->apply([
				'=MAILBOX_ID' => $mailboxId,
				'@ID' => $uidIds,
				...QueryBuilder::VISIBLE_UID_FILTERS_DRIVER,
			]),
		])->fetchAll();

		return array_map('intval', array_column($rows, 'MESSAGE_ID', 'ID'));
	}

	/**
	 * @param int[] $labelIds
	 * @param int[] $messageIds
	 */
	private function insertBindings(int $mailboxId, array $labelIds, array $messageIds): void
	{
		$existing = MessageLabelTable::getList([
			'select' => ['LABEL_ID', 'MESSAGE_ID'],
			'filter' => [
				'=MAILBOX_ID' => $mailboxId,
				'@LABEL_ID' => $labelIds,
				'@MESSAGE_ID' => $messageIds,
			],
		])->fetchAll();

		$existingKeys = [];
		foreach ($existing as $row)
		{
			$existingKeys[(int)$row['LABEL_ID'] . ':' . (int)$row['MESSAGE_ID']] = true;
		}

		$rows = [];
		foreach ($labelIds as $labelId)
		{
			foreach ($messageIds as $messageId)
			{
				if (isset($existingKeys[$labelId . ':' . $messageId]))
				{
					continue;
				}

				$rows[] = [
					'LABEL_ID' => $labelId,
					'MAILBOX_ID' => $mailboxId,
					'MESSAGE_ID' => $messageId,
				];
			}
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		foreach (array_chunk($rows, self::BINDINGS_INSERT_CHUNK_SIZE) as $chunk)
		{
			$values = [];
			foreach ($chunk as $row)
			{
				[$fields, $value] = $sqlHelper->prepareInsert(MessageLabelTable::getTableName(), $row);
				$values[] = '(' . $value . ')';
			}

			// A duplicate must not abort the transaction on PostgreSQL.
			$connection->queryExecute($sqlHelper->getInsertIgnore(
				MessageLabelTable::getTableName(),
				' (' . $fields . ') ',
				' VALUES ' . implode(', ', $values),
			));
		}
	}

	/**
	 * @param int[] $labelIds
	 * @return int[]
	 */
	private function normalizeLabelIds(array $labelIds): array
	{
		$labelIds = array_filter(array_map('intval', $labelIds), static fn (int $id): bool => $id > 0);

		return array_values(array_unique($labelIds));
	}

	private function getCountersService(): LabelCountersService
	{
		return $this->countersService ??= new LabelCountersService();
	}

	private function getRuleService(): LabelRuleService
	{
		return $this->ruleService ??= new LabelRuleService();
	}

	private function checkOwnedLabel(?array $label, int $userId): ?Error
	{
		if ($label === null)
		{
			return $this->error(self::ERROR_NOT_FOUND, 'Label not found');
		}

		if ((int)$label['USER_ID'] !== $userId)
		{
			return $this->error(self::ERROR_ACCESS_DENIED, 'Access denied');
		}

		return null;
	}

	private function findLabelRow(int $labelId): ?array
	{
		return UserLabelTable::getRow([
			'select' => ['ID', 'USER_ID', 'MAILBOX_ID', 'NAME', 'SORT', 'COLOR'],
			'filter' => ['=ID' => $labelId],
		]);
	}

	private function getDto(int $labelId): array
	{
		return $this->toDto($this->findLabelRow($labelId) ?? []);
	}

	private function toDto(array $row): array
	{
		return [
			'id' => (int)($row['ID'] ?? 0),
			'name' => (string)($row['NAME'] ?? ''),
			'mailboxId' => (int)($row['MAILBOX_ID'] ?? 0),
			'sort' => (int)($row['SORT'] ?? 0),
			'unread' => 0,
			'color' => LabelColor::resolve($row['COLOR'] ?? null)->value,
		];
	}

	/**
	 * @return ?string Code of the palette, an empty string for a label without a color, null when
	 *   the value is outside the palette.
	 */
	private function normalizeColor(string $color): ?string
	{
		$color = trim($color);

		return $color === '' ? '' : LabelColor::tryFrom($color)?->value;
	}

	private function normalizeName(string $name): string
	{
		return preg_replace(
			'/^[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+$/u',
			'',
			$name,
		) ?? '';
	}

	private function getReachedLimit(int $userId): ?int
	{
		['limit' => $limit, 'count' => $count] = $this->getLimitState($userId);

		return $limit > 0 && $count >= $limit ? $limit : null;
	}

	/**
	 * Uniqueness spans {global, target mailbox}: both are visible together in that mailbox. The unique
	 * key guards a single (USER_ID, MAILBOX_ID), so the cross-scope check lives here.
	 */
	private function nameExists(int $userId, int $mailboxId, string $name, bool $encodeName, ?int $excludeId = null): bool
	{
		$storedName = LabelNameStorage::encode($name, $encodeName);
		$name = mb_strtolower(LabelNameStorage::decode($storedName, $encodeName));
		$query = [
			'select' => ['ID', 'MAILBOX_ID', $encodeName ? 'NAME_HEX' : 'NAME'],
			'filter' => ['=USER_ID' => $userId],
		];
		if ($encodeName)
		{
			// Read legacy raw emoji without conversion by character_set_results.
			$query['runtime'] = [new ExpressionField('NAME_HEX', 'HEX(%s)', 'NAME')];
		}

		foreach (UserLabelTable::getList($query)->fetchAll() as $label)
		{
			if ((int)$label['ID'] === $excludeId)
			{
				continue;
			}
			if ($mailboxId > 0 && !in_array((int)$label['MAILBOX_ID'], [0, $mailboxId], true))
			{
				continue;
			}

			$labelName = $encodeName
				? LabelNameStorage::decode(hex2bin($label['NAME_HEX']), true)
				: $label['NAME']
			;
			if (mb_strtolower($labelName) === $name)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A stable row exists before the first label. The guard precedes the transaction's first
	 * consistent read so a waiting creator sees the labels committed by the previous creator.
	 */
	private function lockUserRow(int $userId): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$connection->query(sprintf(
			'SELECT %1$s FROM %2$s WHERE %1$s = %3$u FOR UPDATE',
			$sqlHelper->quote('ID'),
			$sqlHelper->quote(\Bitrix\Main\UserTable::getTableName()),
			$userId,
		))->fetch();
	}

	private function error(string $code, string $message): Error
	{
		return new Error($message, $code);
	}

	private function validateStoredName(string $name, bool $encodeName): ?Error
	{
		if ($encodeName && !LabelNameStorage::fitsColumn($name, true))
		{
			return new Error('Encoded label name is too long', self::ERROR_NAME_TOO_LONG, ['reason' => 'emoji']);
		}

		return null;
	}
}
