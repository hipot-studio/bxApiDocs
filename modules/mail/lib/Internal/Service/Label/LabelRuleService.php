<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Mail\Helper\MailboxAccess;
use Bitrix\Mail\Internals\UserLabelRuleConditionTable;
use Bitrix\Mail\Internals\UserLabelRuleTable;
use Bitrix\Mail\Internals\UserLabelTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Auto-label rules of a user label: what a rule may be and what happens to it. A rule belongs to a
 * label and a label belongs to a user, so every entry point starts with the label of the caller -
 * a foreign label is served neither for reading nor for writing.
 *
 * The service owns the product limits of a rule (how many rules a label may carry, that a rule
 * without conditions is not a rule) and returns domain error codes; the phrases behind them belong
 * to the controller. Everything a condition knows about itself - which types exist, how a value is
 * validated and normalized - stays in RuleConditionRegistry.
 */
class LabelRuleService
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const ERROR_RULE_NOT_FOUND = 'RULE_NOT_FOUND';
	public const ERROR_RULE_EMPTY = 'RULE_EMPTY';
	public const ERROR_RULE_LIMIT_EXCEEDED = 'RULE_LIMIT_EXCEEDED';
	public const ERROR_CONDITION_UNKNOWN = 'RULE_CONDITION_UNKNOWN';
	public const ERROR_CONDITION_INVALID = 'RULE_CONDITION_INVALID';
	public const ERROR_CONDITION_LIMIT_EXCEEDED = 'RULE_CONDITION_LIMIT_EXCEEDED';

	private const DEFAULT_RULES_LIMIT = 10;

	/**
	 * Checked before any query: the conditions of a request are written in a single insert.
	 */
	private const MAX_CONDITIONS_PER_RULE = 20;

	protected const RULE_IDS_CHUNK_SIZE = 1000;

	private RuleConditionRegistry $registry;
	private RuleGenerationCounter $generationCounter;

	public function __construct(
		?RuleConditionRegistry $registry = null,
		?RuleGenerationCounter $generationCounter = null,
	)
	{
		$this->registry = $registry ?? new RuleConditionRegistry();
		$this->generationCounter = $generationCounter ?? new RuleGenerationCounter();
	}

	/**
	 * @return Result Data on success: ['rules' => rule[]], a rule as toDto() builds it.
	 */
	public function listRules(int $userId, int $labelId): Result
	{
		$result = new Result();

		// A read tells a foreign label from a missing one no more than a write does: an answer that
		// separates them turns a walk over the identifiers into a list of the labels of the portal.
		if (!$this->ownsLabel($labelId, $userId))
		{
			$result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));

			return $result;
		}

		$result->setData([
			'rules' => array_map(fn (array $rule): array => $this->toDto($rule), $this->loadRules(['=LABEL_ID' => $labelId])),
		]);

		return $result;
	}

	/**
	 * Creates a rule, or rewrites an existing one whole together with its set of conditions when
	 * $ruleId is given. The order of the checks is normative: access first, then the conditions
	 * themselves, and the limit last. The checks that decide what ends up in the tables are answered
	 * here to fail fast and asked again inside the write transaction - see checkWriteAllowed().
	 *
	 * @param array<int, array{type?: mixed, value?: mixed}> $conditions Joined by AND when matched.
	 * @return Result Data on success: ['rule' => rule], a rule as toDto() builds it.
	 */
	public function saveRule(int $userId, int $labelId, array $conditions, ?int $ruleId = null): Result
	{
		$result = new Result();

		// A write never tells a foreign label from a missing one: neither is the caller's to write to.
		if (!$this->ownsLabel($labelId, $userId) || !$this->labelHoldsRule($labelId, $ruleId))
		{
			$result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));

			return $result;
		}

		$rows = $this->normalizeRuleConditions($conditions, $result);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($this->isRulesLimitReached($labelId, $ruleId))
		{
			$result->addError($this->error(self::ERROR_RULE_LIMIT_EXCEEDED, 'Rules limit exceeded'));

			return $result;
		}

		$writeResult = $this->writeRule($userId, $labelId, $ruleId, $rows);
		if (!$writeResult->isSuccess())
		{
			$result->addErrors($writeResult->getErrors());

			return $result;
		}

		$result->setData(['rule' => $this->getRuleDto((int)$writeResult->getData()['ruleId'])]);

		return $result;
	}

	/**
	 * Saves a form's rule changes inside LabelService's transaction, with its label already locked.
	 * All existing rule locks precede condition writes; the generation lock is taken only once, last.
	 *
	 * @internal LabelService only.
	 * @param int[] $deletedRuleIds
	 * @param array<int, array{id?: int, conditions?: array}> $rules Changed rules, in request order.
	 * @return Result Data on success: ['rules' => rule[]], in request order, including assigned ids.
	 */
	public function writeFormChanges(int $userId, int $labelId, array $deletedRuleIds, array $rules): Result
	{
		$result = new Result();
		$label = $this->lockLabelRow($labelId);
		if ($label === null || !$this->canAccessLabel($label, $userId))
		{
			return $result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));
		}

		$deletedRuleIds = $this->normalizeIds($deletedRuleIds);
		$existingRuleIds = $deletedRuleIds;
		foreach ($rules as $index => $rule)
		{
			if (!is_array($rule) || !is_array($rule['conditions'] ?? null))
			{
				return $result->addError($this->error(
					self::ERROR_CONDITION_INVALID, 'Invalid rule', ['ruleIndex' => $index],
				));
			}

			$ruleId = (int)($rule['id'] ?? 0);
			if ($ruleId > 0)
			{
				if (in_array($ruleId, $existingRuleIds, true))
				{
					return $result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Repeated rule'));
				}
				$existingRuleIds[] = $ruleId;
			}
		}
		sort($existingRuleIds, SORT_NUMERIC);
		foreach ($existingRuleIds as $ruleId)
		{
			if (!$this->lockRuleRow($ruleId, $labelId))
			{
				return $result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));
			}
		}

		if ($deletedRuleIds !== [])
		{
			UserLabelRuleConditionTable::deleteByFilter(['@RULE_ID' => $deletedRuleIds]);
			UserLabelRuleTable::deleteByFilter(['@ID' => $deletedRuleIds]);
		}

		$savedRuleIds = [];
		$countDelta = -count($deletedRuleIds);
		foreach (array_values($rules) as $index => $rule)
		{
			$ruleResult = new Result();
			$conditions = $this->normalizeRuleConditions($rule['conditions'], $ruleResult);
			$ruleId = (int)($rule['id'] ?? 0);
			if ($ruleResult->isSuccess())
			{
				$ruleResult = $this->writeRuleWithConditions(
					$userId, $labelId, $ruleId > 0 ? $ruleId : null, $conditions, false,
				);
			}
			if (!$ruleResult->isSuccess())
			{
				foreach ($ruleResult->getErrors() as $error)
				{
					$result->addError($this->error(
						(string)$error->getCode(), $error->getMessage(), ['ruleIndex' => $index],
					));
				}

				return $result;
			}

			$savedRuleIds[] = (int)$ruleResult->getData()['ruleId'];
			$countDelta += $ruleId > 0 ? 0 : 1;
		}

		if ($deletedRuleIds !== [] || $savedRuleIds !== [])
		{
			$generation = $this->generationCounter->advance($countDelta);
			if ($savedRuleIds !== [])
			{
				$this->writeGeneration($savedRuleIds, $generation);
			}
		}

		$savedRules = [];
		if ($savedRuleIds !== [])
		{
			foreach ($this->loadRules(['@ID' => $savedRuleIds]) as $rule)
			{
				$savedRules[$rule['ID']] = $this->toDto($rule);
			}
		}

		return $result->setData([
			'rules' => array_map(static fn (int $id): array => $savedRules[$id], $savedRuleIds),
		]);
	}

	public function deleteRule(int $userId, int $ruleId): Result
	{
		$result = new Result();

		$rule = UserLabelRuleTable::getRow([
			'select' => ['ID', 'LABEL_ID'],
			'filter' => ['=ID' => $ruleId],
		]);
		if ($rule === null || !$this->ownsLabel((int)$rule['LABEL_ID'], $userId))
		{
			$result->addError($this->error(self::ERROR_ACCESS_DENIED, 'Access denied'));

			return $result;
		}

		$this->deleteRules([$ruleId]);

		return $result;
	}

	/**
	 * Rules die with their label: a rule belongs to a label and without it can assign nothing.
	 * Called from the one label removal cascade, which is already gated on the feature flag.
	 *
	 * @param int[] $labelIds
	 */
	public function deleteByLabels(array $labelIds): void
	{
		$labelIds = $this->normalizeIds($labelIds);
		if ($labelIds === [])
		{
			return;
		}

		$ruleIds = $this->normalizeIds(array_column(
			UserLabelRuleTable::getList([
				'select' => ['ID'],
				'filter' => ['@LABEL_ID' => $labelIds],
			])->fetchAll(),
			'ID',
		));

		if ($ruleIds !== [])
		{
			$this->deleteRules($ruleIds);
		}
	}

	/**
	 * Whether the portal holds a rule at all - the gate a job queued before rule generations walks
	 * before it resolves anything about the message or the mailbox. Reads one row, never counts them.
	 */
	public function hasAnyRule(): bool
	{
		return UserLabelRuleTable::query()
			->setSelect(['ID'])
			->setLimit(1)
			->fetch() !== false
		;
	}

	/**
	 * Whether one of the given readers owns a rule applicable to the mailbox at this generation.
	 * The user-first unique label index keeps this lookup independent of labels of other users.
	 *
	 * @param int[] $ownerIds
	 */
	public function hasRuleForOwners(int $mailboxId, int $ruleGeneration, array $ownerIds): bool
	{
		$ownerIds = $this->normalizeIds($ownerIds);
		if ($mailboxId <= 0 || $ruleGeneration < 0 || $ownerIds === [])
		{
			return false;
		}

		return UserLabelTable::query()
			->registerRuntimeField(new Reference(
				'RULE',
				UserLabelRuleTable::class,
				Join::on('this.ID', 'ref.LABEL_ID'),
				['join_type' => Join::TYPE_INNER],
			))
			->setSelect(['ID'])
			->whereIn('USER_ID', $ownerIds)
			->whereIn('MAILBOX_ID', [0, $mailboxId])
			->where('RULE.GENERATION', '<=', $ruleGeneration)
			->setLimit(1)
			->fetch() !== false
		;
	}

	/**
	 * Labels with rules that can belong to this mailbox and satisfy the queue boundary. The condition
	 * version is deliberately left for getRulesByLabelIds(): this read only bounds the owners whose
	 * current access has to be checked, while the final read decides whether the exact rule survived.
	 *
	 * @param int[]|null $ruleIds
	 * @param array<int, int>|null $ruleVersions
	 * @param int[]|null $ownerIds Restricts personal and directly shared mailboxes before reading rules.
	 * @return \Generator<array<int, int>> Pages of labelId => userId.
	 */
	public function iterateApplicableLabelOwners(
		int $mailboxId,
		?int $maxRuleId = null,
		?DateTime $arrivedAt = null,
		?array $ruleIds = null,
		?array $ruleVersions = null,
		?int $ruleGeneration = null,
		int $pageSize = 100,
		?array $ownerIds = null,
	): \Generator
	{
		if ($ownerIds !== null)
		{
			$ownerIds = $this->normalizeIds($ownerIds);
			if ($ownerIds === [])
			{
				return;
			}
		}

		$pageSize = min(100, max(1, $pageSize));
		$lastLabelId = 0;
		if ($ruleGeneration === null && $ruleIds !== null)
		{
			$ruleIds = $this->normalizeIds($ruleIds);
			if ($ruleIds === [])
			{
				return;
			}
		}

		do
		{
			$query = UserLabelTable::query()
				->registerRuntimeField(new Reference(
					'RULE',
					UserLabelRuleTable::class,
					Join::on('this.ID', 'ref.LABEL_ID'),
					['join_type' => Join::TYPE_INNER],
				))
				->setSelect(['ID', 'USER_ID'])
				->setDistinct()
				->where('ID', '>', $lastLabelId)
				->whereIn('MAILBOX_ID', [0, $mailboxId])
				->setOrder(['ID' => 'ASC'])
				->setLimit($pageSize)
			;

			if ($ownerIds !== null)
			{
				$query->whereIn('USER_ID', $ownerIds);
			}

			if ($ruleGeneration !== null)
			{
				$query->where('RULE.GENERATION', '<=', $ruleGeneration);
			}
			elseif ($ruleIds !== null)
			{
				$query->whereIn('RULE.ID', $ruleIds);
			}
			elseif ($maxRuleId !== null)
			{
				$query->where('RULE.ID', '<=', $maxRuleId);
			}
			elseif ($arrivedAt !== null)
			{
				$query->where('RULE.DATE_INSERT', '<=', $arrivedAt);
			}

			$page = [];
			$rows = $query->exec();
			while ($row = $rows->fetch())
			{
				$labelId = (int)$row['ID'];
				$page[$labelId] = (int)$row['USER_ID'];
				$lastLabelId = $labelId;
			}

			if ($page !== [])
			{
				yield $page;
			}
		}
		while (count($page) === $pageSize);
	}

	/**
	 * Rules of the given labels with their conditions, in the shape RuleMatcher::matches() expects:
	 * rows of b_mail_user_label_rule carrying the rows of their own conditions. Ownership is the
	 * caller's business - this is the read the rule engine needs, not a user-facing listing.
	 *
	 * The set of labels is the caller's to keep bounded; the conditions of the rules found are read in
	 * chunks of rules regardless.
	 *
	 * The boundary is the first one present. A generation takes the rules written up to it, and nothing
	 * else narrows them: a rule rewritten later carries a higher generation. Jobs queued before
	 * generations keep theirs - an exact snapshot restricts rule identities and accepts only unchanged
	 * condition versions, then the identifier boundary or, without it, the stored message arrival date.
	 *
	 * @param int[] $labelIds
	 * @param int[]|null $ruleIds
	 * @param array<int, int>|null $ruleVersions
	 * @return array<int, array{ID: int, LABEL_ID: int, CONDITIONS: array<int, array{TYPE: string, VALUE: string}>}>
	 */
	public function getRulesByLabelIds(
		array $labelIds,
		?int $maxRuleId = null,
		?DateTime $arrivedAt = null,
		?array $ruleIds = null,
		?array $ruleVersions = null,
		?int $ruleGeneration = null,
	): array
	{
		$labelIds = $this->normalizeIds($labelIds);
		$filter = ['@LABEL_ID' => $labelIds];
		if ($ruleGeneration !== null)
		{
			return $labelIds === [] ? [] : $this->loadRulesOfGeneration($labelIds, $ruleGeneration);
		}

		if ($ruleIds !== null)
		{
			$ruleIds = $this->normalizeIds($ruleIds);
			if ($ruleIds === [])
			{
				return [];
			}
			$filter['@ID'] = $ruleIds;
		}
		elseif ($maxRuleId !== null)
		{
			$filter['<=ID'] = $maxRuleId;
		}
		elseif ($arrivedAt !== null)
		{
			// Older queue payloads carry no rule boundary; the stored arrival date is their fallback.
			$filter['<=DATE_INSERT'] = $arrivedAt;
		}

		return $labelIds === [] ? [] : $this->loadRules($filter, false, $ruleVersions);
	}

	/**
	 * A generation and the conditions behind it are one snapshot. Reading rule rows first and their
	 * conditions afterwards would let a rewrite commit between the statements and attach its newer
	 * conditions to a rule that passed the older generation boundary.
	 *
	 * @param int[] $labelIds
	 * @return array<int, array{ID: int, LABEL_ID: int, CONDITIONS: array<int, array{TYPE: string, VALUE: string}>}>
	 */
	private function loadRulesOfGeneration(array $labelIds, int $generation): array
	{
		$rows = UserLabelRuleTable::query()
			->registerRuntimeField(new Reference(
				'CONDITION',
				UserLabelRuleConditionTable::class,
				Join::on('this.ID', 'ref.RULE_ID'),
				['join_type' => Join::TYPE_INNER],
			))
			->setSelect([
				'ID',
				'LABEL_ID',
				'CONDITION_ID' => 'CONDITION.ID',
				'CONDITION_TYPE' => 'CONDITION.TYPE',
				'CONDITION_VALUE' => 'CONDITION.VALUE',
			])
			->whereIn('LABEL_ID', $labelIds)
			->where('GENERATION', '<=', $generation)
			->setOrder(['CONDITION_ID' => 'ASC'])
			->exec()
		;

		$rules = [];
		while ($row = $rows->fetch())
		{
			$ruleId = (int)$row['ID'];
			$rules[$ruleId] ??= [
				'ID' => $ruleId,
				'LABEL_ID' => (int)$row['LABEL_ID'],
				'CONDITIONS' => [],
			];
			$rules[$ruleId]['CONDITIONS'][] = [
				'TYPE' => (string)$row['CONDITION_TYPE'],
				'VALUE' => (string)$row['CONDITION_VALUE'],
			];
		}

		return array_values($rules);
	}

	/**
	 * @param array<string, mixed> $filter
	 * @param array<int, int>|null $ruleVersions Condition-row identities captured at arrival.
	 * @param bool $ordered The order of the rules and of their conditions is what the author of the label
	 *        sees in the listing. The rule engine takes rules as a set and joins the conditions of one
	 *        rule by AND, and sorting by SORT costs it a filesort: the index is the one by LABEL_ID.
	 * @return array<int, array{ID: int, LABEL_ID: int, CONDITIONS: array<int, array{TYPE: string, VALUE: string}>}>
	 */
	private function loadRules(array $filter, bool $ordered = true, ?array $ruleVersions = null): array
	{
		$rules = [];
		$ruleRows = UserLabelRuleTable::getList([
			'select' => ['ID', 'LABEL_ID'],
			'filter' => $filter,
			'order' => $ordered ? ['SORT' => 'ASC', 'ID' => 'ASC'] : [],
		]);
		while ($row = $ruleRows->fetch())
		{
			$rules[(int)$row['ID']] = [
				'ID' => (int)$row['ID'],
				'LABEL_ID' => (int)$row['LABEL_ID'],
				'CONDITIONS' => [],
			];
		}

		if ($rules === [])
		{
			return [];
		}

		// A rewrite replaces every condition row; compare the identities of the rows actually matched.
		$versions = [];

		// Chunked by rule, so the conditions of one rule always arrive together and keep their order.
		foreach (array_chunk(array_keys($rules), static::RULE_IDS_CHUNK_SIZE) as $ruleIdsChunk)
		{
			$conditionRows = UserLabelRuleConditionTable::getList([
				'select' => ['ID', 'RULE_ID', 'TYPE', 'VALUE'],
				'filter' => ['@RULE_ID' => $ruleIdsChunk],
				'order' => $ordered ? ['ID' => 'ASC'] : [],
			]);
			while ($row = $conditionRows->fetch())
			{
				$ruleId = (int)$row['RULE_ID'];
				$versions[$ruleId] = max($versions[$ruleId] ?? 0, (int)$row['ID']);
				$rules[$ruleId]['CONDITIONS'][] = [
					'TYPE' => (string)$row['TYPE'],
					'VALUE' => (string)$row['VALUE'],
				];
			}
		}

		if ($ruleVersions !== null)
		{
			foreach ($rules as $ruleId => $rule)
			{
				if (!isset($ruleVersions[$ruleId]) || (int)$ruleVersions[$ruleId] !== ($versions[$ruleId] ?? 0))
				{
					unset($rules[$ruleId]);
				}
			}
		}

		return array_values($rules);
	}

	/**
	 * A partly saved rule must not exist: a rule that lost a condition on the way matches wider than
	 * its author asked for, so the rule and its conditions are written in one transaction.
	 *
	 * @param array<int, array{TYPE: string, VALUE: string}> $conditions
	 * @return Result Data on success: ['ruleId' => int].
	 */
	private function writeRule(int $userId, int $labelId, ?int $ruleId, array $conditions): Result
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$result = $this->writeRuleWithConditions($userId, $labelId, $ruleId, $conditions);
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
	 * @param array<int, array{TYPE: string, VALUE: string}> $conditions
	 */
	private function writeRuleWithConditions(
		int $userId,
		int $labelId,
		?int $ruleId,
		array $conditions,
		bool $advanceGeneration = true,
	): Result
	{
		$result = new Result();

		$writeError = $this->checkWriteAllowed($userId, $labelId, $ruleId);
		if ($writeError !== null)
		{
			$result->addError($writeError);

			return $result;
		}

		$isNewRule = $ruleId === null;
		if ($isNewRule)
		{
			$addResult = UserLabelRuleTable::add([
				'LABEL_ID' => $labelId,
				'DATE_INSERT' => new DateTime(),
			]);
			if (!$addResult->isSuccess())
			{
				$result->addErrors($addResult->getErrors());

				return $result;
			}

			$ruleId = (int)$addResult->getId();
		}
		else
		{
			UserLabelRuleConditionTable::deleteByFilter(['=RULE_ID' => $ruleId]);
		}

		$rows = array_map(
			static fn (array $condition): array => $condition + ['RULE_ID' => $ruleId],
			$conditions,
		);

		// The second argument mutes events: with them on, an autoincrement table falls back to a
		// query per row and reports it with a notice. Nobody listens to a condition row.
		$addResult = UserLabelRuleConditionTable::addMulti($rows, true);
		if (!$addResult->isSuccess())
		{
			$result->addErrors($addResult->getErrors());

			return $result;
		}

		// Even a save of the same values is a new generation: a message that arrived before it must not
		// meet the rule as rewritten.
		if ($advanceGeneration)
		{
			$this->writeGeneration([$ruleId], $this->generationCounter->advance($isNewRule ? 1 : 0));
		}

		$result->setData(['ruleId' => $ruleId]);

		return $result;
	}

	/**
	 * The same checks saveRule() has already answered, asked again inside the transaction that writes
	 * and behind a lock on the label row. Answered only before it, they would let a label or a rule
	 * removed in parallel leave behind rows nobody owns any more, and two saves racing at the limit
	 * would both read room for one more rule.
	 *
	 * Every write to the rules of a label goes through this lock, so such saves queue up on it. The
	 * count of the limit follows the locking reads on purpose: the snapshot it reads opens only once
	 * the lock is held, so it counts what the save ahead of it has committed.
	 */
	private function checkWriteAllowed(int $userId, int $labelId, ?int $ruleId): ?Error
	{
		$label = $this->lockLabelRow($labelId);
		if ($label === null || !$this->canAccessLabel($label, $userId))
		{
			return $this->error(self::ERROR_ACCESS_DENIED, 'Access denied');
		}

		if ($ruleId !== null && !$this->lockRuleRow($ruleId, $labelId))
		{
			return $this->error(self::ERROR_ACCESS_DENIED, 'Access denied');
		}

		if ($this->isRulesLimitReached($labelId, $ruleId))
		{
			return $this->error(self::ERROR_RULE_LIMIT_EXCEEDED, 'Rules limit exceeded');
		}

		return null;
	}

	/**
	 * A locking read by primary key: unlike a plain one it answers with the latest committed row, and
	 * it holds that row until the transaction ends. So a removal running in parallel either is already
	 * visible here or waits for the write to finish.
	 */
	private function lockLabelRow(int $labelId): ?array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$row = $connection->query(sprintf(
			'SELECT %1$s, %2$s, %5$s FROM %3$s WHERE %1$s = %4$u FOR UPDATE',
			$sqlHelper->quote('ID'),
			$sqlHelper->quote('USER_ID'),
			$sqlHelper->quote(UserLabelTable::getTableName()),
			$labelId,
			$sqlHelper->quote('MAILBOX_ID'),
		))->fetch();

		return $row === false ? null : $row;
	}

	private function lockRuleRow(int $ruleId, int $labelId): bool
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		return $connection->query(sprintf(
			'SELECT %1$s FROM %2$s WHERE %1$s = %4$u AND %3$s = %5$u FOR UPDATE',
			$sqlHelper->quote('ID'),
			$sqlHelper->quote(UserLabelRuleTable::getTableName()),
			$sqlHelper->quote('LABEL_ID'),
			$ruleId,
			$labelId,
		))->fetch() !== false;
	}

	/**
	 * Called last in the transaction that wrote the rules, so the lock of the counter row is the last
	 * one it takes: the rows written here are its own and already held.
	 *
	 * @param int[] $ruleIds
	 */
	private function writeGeneration(array $ruleIds, int $generation): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$connection->queryExecute(sprintf(
			'UPDATE %1$s SET %2$s = %3$d WHERE %4$s IN (%5$s)',
			$sqlHelper->quote(UserLabelRuleTable::getTableName()),
			$sqlHelper->quote('GENERATION'),
			$generation,
			$sqlHelper->quote('ID'),
			implode(', ', array_map('intval', $ruleIds)),
		));
	}

	/**
	 * Conditions go first: an interrupted removal leaves a rule that matches nothing, never a rule
	 * that lost the conditions narrowing it down. Both steps are one transaction, so a save that
	 * rewrites the conditions of the same rule cannot land between them and lose its owner.
	 *
	 * The rule counter follows the rows the locking read found: a rule removed in parallel is neither
	 * deleted nor counted twice, and a removal that found nothing leaves the counter alone.
	 *
	 * @param int[] $ruleIds
	 */
	private function deleteRules(array $ruleIds): void
	{
		$ruleIds = $this->normalizeIds($ruleIds);
		if ($ruleIds === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$foundRuleIds = $this->lockRuleRows($ruleIds);
			if ($foundRuleIds !== [])
			{
				UserLabelRuleConditionTable::deleteByFilter(['@RULE_ID' => $foundRuleIds]);
				UserLabelRuleTable::deleteByFilter(['@ID' => $foundRuleIds]);
				$this->generationCounter->advance(-count($foundRuleIds));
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
	 * The lock comes first because a rewrite of a rule takes this very row before it touches the
	 * conditions, so removal and rewrite queue up on one resource. It is taken by primary key because
	 * a locking read over the index by label locks the gaps around the rows it finds, and two writes
	 * for different labels sharing a gap would wait for each other. Ascending order of the identifier
	 * keeps two removals with intersecting sets from meeting head-on.
	 *
	 * @param int[] $ruleIds
	 * @return int[] Rules still present in the locking read.
	 */
	private function lockRuleRows(array $ruleIds): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$rows = $connection->query(sprintf(
			'SELECT %1$s FROM %2$s WHERE %1$s IN (%3$s) ORDER BY %1$s ASC FOR UPDATE',
			$sqlHelper->quote('ID'),
			$sqlHelper->quote(UserLabelRuleTable::getTableName()),
			implode(', ', $ruleIds),
		))->fetchAll();

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * The whole set is rejected on the first bad condition: a rule is saved as the author wrote it
	 * or not at all.
	 *
	 * @param array<int, array{type?: mixed, value?: mixed}> $conditions
	 * @return array<int, array{TYPE: string, VALUE: string}>
	 */
	private function normalizeRuleConditions(array $conditions, Result $result): array
	{
		if ($conditions === [])
		{
			$result->addError($this->error(self::ERROR_RULE_EMPTY, 'Rule has no conditions'));

			return [];
		}

		if (count($conditions) > self::MAX_CONDITIONS_PER_RULE)
		{
			$result->addError($this->error(self::ERROR_CONDITION_LIMIT_EXCEEDED, 'Too many conditions in a rule'));

			return [];
		}

		return $this->normalizeConditions($conditions, $result);
	}

	private function normalizeConditions(array $conditions, Result $result): array
	{
		$rows = [];

		foreach ($conditions as $condition)
		{
			$condition = is_array($condition) ? $condition : [];

			$code = $condition['type'] ?? null;
			$type = is_string($code) ? RuleConditionType::tryFrom($code) : null;
			if ($type === null)
			{
				$result->addError($this->error(self::ERROR_CONDITION_UNKNOWN, 'Unknown condition type'));

				return [];
			}

			$value = $condition['value'] ?? null;
			if (array_key_exists('operator', $condition))
			{
				$result->addError($this->error(self::ERROR_CONDITION_INVALID, 'Condition operators are not supported'));

				return [];
			}

			$value = is_scalar($value) ? (string)$value : '';
			if (!$this->registry->isValueValid($type, $value))
			{
				$result->addError($this->error(self::ERROR_CONDITION_INVALID, 'Condition value is not valid'));

				return [];
			}

			$rows[] = [
				'TYPE' => $type->value,
				'VALUE' => $this->registry->normalizeValue($type, $value),
			];
		}

		return $rows;
	}

	/**
	 * Checks the rules a label is being created with, before anything is written. Every error names
	 * the rule it is about in `ruleIndex` of its custom data: the whole set arrives in one request, so
	 * without the index the client has a message and nowhere to put it.
	 *
	 * @internal LabelService only, for the creation path.
	 * @param array<int, mixed> $rules Sets of conditions, one per rule.
	 * @return array<int, array<int, array{TYPE: string, VALUE: string}>> Empty when $result failed.
	 */
	public function normalizeRulesOfNewLabel(array $rules, Result $result): array
	{
		$limit = $this->getRulesLimit();
		if ($limit > 0 && count($rules) > $limit)
		{
			$result->addError($this->error(self::ERROR_RULE_LIMIT_EXCEEDED, 'Rules limit exceeded'));

			return [];
		}

		$normalized = [];

		foreach (array_values($rules) as $index => $conditions)
		{
			$conditions = is_array($conditions) ? $conditions : [];
			$about = ['ruleIndex' => $index];

			if ($conditions === [])
			{
				$result->addError($this->error(self::ERROR_RULE_EMPTY, 'Rule has no conditions', $about));

				return [];
			}

			if (count($conditions) > self::MAX_CONDITIONS_PER_RULE)
			{
				$result->addError(
					$this->error(self::ERROR_CONDITION_LIMIT_EXCEEDED, 'Too many conditions in a rule', $about),
				);

				return [];
			}

			$ruleResult = new Result();
			$rows = $this->normalizeConditions($conditions, $ruleResult);
			if (!$ruleResult->isSuccess())
			{
				foreach ($ruleResult->getErrors() as $error)
				{
					$result->addError($this->error((string)$error->getCode(), $error->getMessage(), $about));
				}

				return [];
			}

			$normalized[] = $rows;
		}

		return $normalized;
	}

	/**
	 * Writes the rules of a label that has just been created, inside the transaction that created it.
	 * Neither ownership nor the lock of the write path apply here: the label does not exist outside
	 * this transaction yet, so nothing can be racing it. All the rules share one generation.
	 *
	 * @internal LabelService only, for the creation path.
	 * @param array<int, array<int, array{TYPE: string, VALUE: string}>> $normalizedRules
	 */
	public function writeRulesOfNewLabel(int $labelId, array $normalizedRules): Result
	{
		$result = new Result();
		$ruleIds = [];

		foreach ($normalizedRules as $conditions)
		{
			$addResult = UserLabelRuleTable::add([
				'LABEL_ID' => $labelId,
				'DATE_INSERT' => new DateTime(),
			]);
			if (!$addResult->isSuccess())
			{
				$result->addErrors($addResult->getErrors());

				return $result;
			}

			$ruleId = (int)$addResult->getId();
			$ruleIds[] = $ruleId;
			$rows = array_map(
				static fn (array $condition): array => $condition + ['RULE_ID' => $ruleId],
				$conditions,
			);

			$addResult = UserLabelRuleConditionTable::addMulti($rows, true);
			if (!$addResult->isSuccess())
			{
				$result->addErrors($addResult->getErrors());

				return $result;
			}
		}

		if ($ruleIds !== [])
		{
			$this->writeGeneration($ruleIds, $this->generationCounter->advance(count($ruleIds)));
		}

		return $result;
	}

	public function getRulesLimit(): int
	{
		return (int)Option::get('mail', 'user_label_rules_limit', self::DEFAULT_RULES_LIMIT);
	}

	/**
	 * The rule being rewritten does not count against the limit: a label at the limit still has to be
	 * editable.
	 */
	private function isRulesLimitReached(int $labelId, ?int $excludedRuleId): bool
	{
		$limit = $this->getRulesLimit();
		if ($limit <= 0)
		{
			return false;
		}

		$filter = ['=LABEL_ID' => $labelId];
		if ($excludedRuleId !== null)
		{
			$filter['!=ID'] = $excludedRuleId;
		}

		return UserLabelRuleTable::getCount($filter) >= $limit;
	}

	private function ownsLabel(int $labelId, int $userId): bool
	{
		$label = $this->findLabelRow($labelId);

		return $label !== null && $this->canAccessLabel($label, $userId);
	}

	private function canAccessLabel(array $label, int $userId): bool
	{
		if ((int)$label['USER_ID'] !== $userId)
		{
			return false;
		}

		$mailboxId = (int)$label['MAILBOX_ID'];

		return $mailboxId === 0 || MailboxAccess::hasUserAccessToMailbox($mailboxId, $userId, true);
	}

	/**
	 * A rule is rewritten in place, so the rule of the request has to be one of this label.
	 */
	private function labelHoldsRule(int $labelId, ?int $ruleId): bool
	{
		return $ruleId === null || UserLabelRuleTable::getCount(['=ID' => $ruleId, '=LABEL_ID' => $labelId]) > 0;
	}

	private function findLabelRow(int $labelId): ?array
	{
		return UserLabelTable::getRow([
			'select' => ['ID', 'USER_ID', 'MAILBOX_ID'],
			'filter' => ['=ID' => $labelId],
		]);
	}

	private function getRuleDto(int $ruleId): array
	{
		$rules = $this->loadRules(['=ID' => $ruleId]);

		return $this->toDto($rules[0] ?? []);
	}

	/**
	 * @param array{ID?: int, LABEL_ID?: int, CONDITIONS?: array<int, array{TYPE: string, VALUE: string}>} $rule
	 */
	private function toDto(array $rule): array
	{
		return [
			'id' => (int)($rule['ID'] ?? 0),
			'labelId' => (int)($rule['LABEL_ID'] ?? 0),
			'conditions' => array_map(
				static fn (array $condition): array => [
					'type' => $condition['TYPE'],
					'value' => $condition['VALUE'],
				],
				$rule['CONDITIONS'] ?? [],
			),
		];
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$ids = array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0);

		return array_values(array_unique($ids));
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

	private function error(string $code, string $message, ?array $customData = null): Error
	{
		return new Error($message, $code, $customData);
	}
}
