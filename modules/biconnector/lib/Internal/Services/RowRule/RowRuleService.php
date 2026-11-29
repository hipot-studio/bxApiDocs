<?php

namespace Bitrix\BIConnector\Internal\Services\RowRule;

use Bitrix\BIConnector\Access\Role\RoleDictionary;
use Bitrix\BIConnector\Access\Role\RoleTable;
use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\BIConnector\Internal\Entity\RowRule;
use Bitrix\BIConnector\Internal\Repository\Mapper\RowRuleMapper;
use Bitrix\BIConnector\Internal\Repository\RowRuleRepository;
use Bitrix\BIConnector\Internal\Services\TableCell\CellRuleService;
use Bitrix\Main\Application;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Row rules: reading in the model of the API, creating, changing and deleting, the state of a rule.
 *
 * Any holder of the right may change any unused rule; the last saved change wins, rules have no version.
 * A rule used in the cells of roles is protected: see `update` and `delete`.
 * Each call reads the table descriptions anew, so a rule is checked and shown by the current catalog.
 */
final class RowRuleService
{
	public const STATE_OK = 'OK';
	public const STATE_TABLE_MISSING = 'TABLE_MISSING';
	public const STATE_FIELD_MISSING = 'FIELD_MISSING';
	public const STATE_FIELD_CHANGED = 'FIELD_CHANGED';

	private readonly RowRuleRepository $repository;
	private readonly RuleValueCanonizer $canonizer;
	private readonly RowRulePresenter $presenter;
	private readonly RowRuleUsageReader $usageReader;
	private readonly ExternalTableTypeReader $tableTypeReader;

	/**
	 * @param TableDescriptionLoaderInterface|null $tableLoader Loader of table descriptions for FieldDescriptorReader;
	 *     the catalog of BI Builder when null.
	 * @param RowRuleRepository|null $repository
	 * @param RuleValueCanonizer|null $canonizer
	 * @param RowRulePresenter|null $presenter
	 * @param RowRuleUsageReader|null $usageReader
	 * @param ExternalTableTypeReader|null $tableTypeReader
	 */
	public function __construct(
		private readonly ?TableDescriptionLoaderInterface $tableLoader = null,
		?RowRuleRepository $repository = null,
		?RuleValueCanonizer $canonizer = null,
		?RowRulePresenter $presenter = null,
		?RowRuleUsageReader $usageReader = null,
		?ExternalTableTypeReader $tableTypeReader = null,
	)
	{
		$this->repository = $repository ?? new RowRuleRepository(new RowRuleMapper());
		$this->canonizer = $canonizer ?? new RuleValueCanonizer();
		$this->presenter = $presenter ?? new RowRulePresenter();
		$this->usageReader = $usageReader ?? new RowRuleUsageReader();
		$this->tableTypeReader = $tableTypeReader ?? new ExternalTableTypeReader();
	}

	/**
	 * @param array $filter Filter of the repository: `tableCode`, `createdById`, `updatedById`, `isUsed`.
	 * @param array $order `field` and `direction`.
	 * @param int $offset
	 * @param int $limit
	 *
	 * @return array{items: array[], total: int} Models of the API.
	 */
	public function getList(array $filter, array $order, int $offset, int $limit): array
	{
		return [
			'items' => $this->present($this->repository->findList($filter, $order, $offset, $limit)),
			'total' => $this->repository->count($filter),
		];
	}

	/**
	 * @param int[] $ids
	 *
	 * @return array[] Models of the API of the rules found, by ID ascending; a missing rule is left out.
	 */
	public function getByIds(array $ids): array
	{
		return $this->present($this->repository->findByIds($ids));
	}

	/**
	 * The first rules of a table in one read: no count, one reader for all of them.
	 *
	 * @param string $tableCode
	 * @param int $limit
	 *
	 * @return array[] Models of the API, by ID ascending.
	 */
	public function getTableRules(string $tableCode, int $limit): array
	{
		return $this->present($this->repository->findList(
			['tableCode' => [$tableCode]],
			['field' => 'id', 'direction' => 'asc'],
			0,
			$limit,
		));
	}

	/**
	 * @param string $tableCode
	 * @param string $fieldPart A part of the code of the field, in any case.
	 * @param int $limit
	 *
	 * @return array[] Models of the API, by ID ascending.
	 */
	public function searchByField(string $tableCode, string $fieldPart, int $limit): array
	{
		return $this->present($this->repository->findByTableAndFieldPart($tableCode, $fieldPart, $limit));
	}

	/**
	 * @param int $id
	 *
	 * @return Result Data: `rule` - the model of the API; ROW_RULE_NOT_FOUND when there is no such rule.
	 */
	public function get(int $id): Result
	{
		$rule = $id > 0 ? $this->repository->getById($id) : null;
		if (!$rule instanceof RowRule)
		{
			return $this->createNotFoundResult($id);
		}

		[$model] = $this->present([$rule]);

		return (new Result())->setData(['rule' => $model]);
	}

	/**
	 * @param RowRule[] $rules
	 *
	 * @return array[] Models of the API in the order of the rules.
	 */
	public function present(array $rules): array
	{
		$reader = $this->createReader();
		$ruleIds = array_map(static fn(RowRule $rule): int => (int)$rule->getId(), $rules);

		return $this->presenter->present(
			$rules,
			$reader,
			fn(RowRule $rule): string => $this->resolveState($rule, $reader),
			$this->usageReader->countByRuleIds($ruleIds),
		);
	}

	/**
	 * State of a rule by the current table description; it is computed on each output and never stored.
	 *
	 * @return string One of the STATE_* constants.
	 */
	public function getState(RowRule $rule): string
	{
		return $this->resolveState($rule, $this->createReader());
	}

	/**
	 * @param array $fields Fields of the API `add` request.
	 * @param int $userId Author of the rule.
	 *
	 * @return Result Data: `rule` - the saved RowRule.
	 *
	 * @throws PersistenceException
	 */
	public function add(array $fields, int $userId): Result
	{
		$result = $this->prepare($fields, null);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$data = $result->getData();
		$now = new DateTime();
		$rule = new RowRule(
			$data['tableCode'],
			$data['fieldCode'],
			$data['values'],
			$data['description'],
			$userId,
			$userId,
			$now,
			$now,
		);
		$this->repository->save($rule);

		return (new Result())->setData(['rule' => $rule]);
	}

	/**
	 * A used rule is changed only with the right on the rights of tables and after a confirmation: the first call
	 * without a token answers CONFIRM_REQUIRED with the places and the token, the second one passes the token.
	 * The table and the field of a used rule stay as they are.
	 *
	 * @param int $id
	 * @param array $fields The whole rule, as in `add`.
	 * @param int $userId Author of the change.
	 * @param bool $canEditTableRights Whether the user sets up the rights on tables; a used rule is refused without it.
	 * @param string|null $confirmToken Token of the confirmation from CONFIRM_REQUIRED.
	 *
	 * @return Result Data: `rule` - the saved RowRule.
	 *
	 * @throws PersistenceException
	 */
	public function update(
		int $id,
		array $fields,
		int $userId,
		bool $canEditTableRights = false,
		?string $confirmToken = null,
	): Result
	{
		return $this->runProtected(
			$id,
			$canEditTableRights,
			$confirmToken,
			function (RowRule $rule, int $usageCount) use ($fields, $id): Result {
				if ($usageCount > 0)
				{
					$lockedField = $this->findLockedField($rule, $fields);
					if ($lockedField !== null)
					{
						return (new Result())->addError(RowRuleError::create(
							RowRuleError::IN_USE_LOCKED,
							['field' => $lockedField, 'usageCount' => $usageCount],
						));
					}
				}

				$prepared = $this->prepare($fields, $id);
				if (
					$usageCount > 0
					&& $prepared->isSuccess()
					&& $this->isListShrunkToOne($rule, $prepared->getData()['values'])
				)
				{
					return (new Result())->addError(RowRuleError::create(
						RowRuleError::IN_USE_TOO_FEW_VALUES,
						['field' => 'values', 'usageCount' => $usageCount],
					));
				}

				return $prepared;
			},
			function (RowRule $rule, array $data) use ($userId): Result {
				$rule
					->setTableCode($data['tableCode'])
					->setFieldCode($data['fieldCode'])
					->setValues($data['values'])
					->setDescription($data['description'])
					->setUpdatedById($userId)
					->setDateModify(new DateTime())
				;
				$this->repository->save($rule);

				// The rule is locked, so a deletion cannot come in between; the check keeps the guarantee for any
				// writer that deletes the rule bypassing the lock. MySQL reports changed rows only, so the affected
				// rows count cannot tell a deleted rule from a save without changes.
				if (!$this->repository->exists((int)$rule->getId()))
				{
					return $this->createNotFoundResult((int)$rule->getId());
				}

				return (new Result())->setData(['rule' => $rule]);
			},
		);
	}

	/**
	 * Deletes the rule and the links of the cells of roles to it in one transaction. A used rule is deleted only
	 * with the right on the rights of tables and after a confirmation, as in `update`; the cells left without rules
	 * show every row to their roles.
	 *
	 * @param int $id
	 * @param bool $canEditTableRights Whether the user sets up the rights on tables; a used rule is refused without it.
	 * @param string|null $confirmToken Token of the confirmation from CONFIRM_REQUIRED.
	 *
	 * @return Result Data: `id` of the deleted rule.
	 *
	 * @throws PersistenceException
	 */
	public function delete(int $id, bool $canEditTableRights = false, ?string $confirmToken = null): Result
	{
		return $this->runProtected(
			$id,
			$canEditTableRights,
			$confirmToken,
			static fn(): Result => new Result(),
			function (RowRule $rule, array $data, array $places) use ($id): Result {
				// by the ids: a deletion by the rule scans the links of every rule, VALUE has no index
				$linkIds = [];
				foreach ($places as $place)
				{
					array_push($linkIds, ...$place->linkIds);
				}
				(new CellRuleService())->deleteLinks($id, $linkIds);
				$this->repository->delete($id);

				return (new Result())->setData(['id' => $id]);
			},
		);
	}

	/**
	 * The rule is changed under the lock of its row, in one transaction with the reading of its places. Every save of
	 * a cell locks the rules it links first and checks that they exist, so no link to the rule appears meanwhile, and
	 * a link to a deleted rule is refused. The other rules of the cells are read without locks: a cell changed at the
	 * same moment may make the confirmation stale, never the rights.
	 *
	 * @param \Closure(RowRule, int): Result $check Checks the change by the number of places of the rule;
	 *     its data is passed to $write.
	 * @param \Closure(RowRule, array, RowRulePlace[]): Result $write Writes the change.
	 */
	private function runProtected(
		int $id,
		bool $canEditTableRights,
		?string $confirmToken,
		\Closure $check,
		\Closure $write,
	): Result
	{
		if ($id <= 0)
		{
			return $this->createNotFoundResult($id);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			(new CellRuleService())->lockRules([$id]);

			$rule = $this->repository->getById($id);
			if (!$rule instanceof RowRule)
			{
				$connection->rollbackTransaction();

				return $this->createNotFoundResult($id);
			}

			$places = $this->usageReader->findPlaces($id);
			$result = $this->checkProtected($rule, $places, $canEditTableRights, $confirmToken, $check);
			if ($result->isSuccess())
			{
				$result = $write($rule, $result->getData(), $places);
			}

			if ($result->isSuccess())
			{
				$connection->commitTransaction();
			}
			else
			{
				$connection->rollbackTransaction();
			}
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		if ($result->isSuccess() && !empty($places))
		{
			PermissionCacheResetNotifier::notifyChanged();
		}

		return $result;
	}

	/**
	 * @param RowRulePlace[] $places
	 *
	 * @return Result The result of $check when the change may go on.
	 */
	private function checkProtected(
		RowRule $rule,
		array $places,
		bool $canEditTableRights,
		?string $confirmToken,
		\Closure $check,
	): Result
	{
		$isUsed = !empty($places);
		if ($isUsed && !$canEditTableRights)
		{
			return (new Result())->addError(
				RowRuleError::create(RowRuleError::IN_USE, ['usageCount' => count($places)])
			);
		}

		$result = $check($rule, count($places));
		if (!$result->isSuccess() || !$isUsed)
		{
			return $result;
		}

		$token = $this->buildConfirmToken($rule, $places);
		if ($confirmToken === null || !hash_equals($token, $confirmToken))
		{
			return (new Result())->addError(RowRuleError::create(RowRuleError::CONFIRM_REQUIRED, [
				'usageCount' => count($places),
				'places' => $this->presentPlaces($places),
				'confirmToken' => $token,
			]));
		}

		return $result;
	}

	/**
	 * The rule has no version: the moment of its last change stands for it, the places show a link set or removed,
	 * and the mark of the last rule of a cell shows another rule of the cell set or removed: the user confirms
	 * what the cells will become, not only where the rule is.
	 *
	 * @param RowRulePlace[] $places
	 */
	private function buildConfirmToken(RowRule $rule, array $places): string
	{
		$cells = array_map(
			static fn(RowRulePlace $place): string
				=> $place->roleId . ':' . $place->tableCode . ':' . (int)$place->isLast,
			$places,
		);
		sort($cells, SORT_STRING);

		return hash('sha256', implode('|', [
			(int)$rule->getId(),
			(int)$rule->getDateModify()?->getTimestamp(),
			implode(',', $cells),
		]));
	}

	/**
	 * @param RowRulePlace[] $places
	 *
	 * @return array[] `tableCode`, `tableName`, `roleId`, `roleName`, `isLast` of every place.
	 */
	private function presentPlaces(array $places): array
	{
		$roleIds = array_values(array_unique(array_map(
			static fn(RowRulePlace $place): int => $place->roleId,
			$places,
		)));
		$roleNames = [];
		$rows = RoleTable::getList([
			'select' => ['ID', 'NAME'],
			'filter' => ['@ID' => $roleIds],
		]);
		while ($row = $rows->fetch())
		{
			$roleNames[(int)$row['ID']] = RoleDictionary::getRoleName((string)$row['NAME']);
		}

		$reader = $this->createReader();
		$result = [];
		foreach ($places as $place)
		{
			$result[] = [
				'tableCode' => $place->tableCode,
				'tableName' => $reader->getTableName($place->tableCode) ?: $place->tableCode,
				'roleId' => $place->roleId,
				'roleName' => $roleNames[$place->roleId] ?? '',
				'isLast' => $place->isLast,
			];
		}

		return $result;
	}

	/**
	 * The identity of a used rule stays as it is: its table, its field (and so the kind of the field) and its operator.
	 * Only the values and the description change; the operator follows the stored values, see RuleValueCanonizer.
	 *
	 * @return string|null `tableCode`, `fieldCode` or `operator` when the change touches it.
	 */
	private function findLockedField(RowRule $rule, array $fields): ?string
	{
		if (array_key_exists('tableCode', $fields) && (string)$fields['tableCode'] !== $rule->getTableCode())
		{
			return 'tableCode';
		}

		if (array_key_exists('fieldCode', $fields) && (string)$fields['fieldCode'] !== $rule->getFieldCode())
		{
			return 'fieldCode';
		}

		if (
			array_key_exists('operator', $fields)
			&& $fields['operator'] !== RuleValueCanonizer::getOperatorOf($rule->getValues())
		)
		{
			return 'operator';
		}

		return null;
	}

	/**
	 * The operator is not stored but follows the number of values, so a list left with one value would turn
	 * into 'equal' for good, while the operator of a used rule does not change.
	 *
	 * @param array $values Canonical values of the change.
	 */
	private function isListShrunkToOne(RowRule $rule, array $values): bool
	{
		return RuleValueCanonizer::getOperatorOf($rule->getValues()) === RuleValueCanonizer::OPERATOR_IN
			&& RuleValueCanonizer::getOperatorOf($values) !== RuleValueCanonizer::OPERATOR_IN;
	}

	/**
	 * @return Result Data: canonical `tableCode`, `fieldCode`, `values`, `description`.
	 */
	private function prepare(array $fields, ?int $excludeId): Result
	{
		$reader = $this->createReader();
		$tableCode = is_scalar($fields['tableCode'] ?? null) ? (string)$fields['tableCode'] : '';
		$keepSourceCase = $tableCode !== ''
			&& RuleValueCanonizer::isSourceCaseKept($this->tableTypeReader->getType($tableCode));
		$result = $this->canonizer->validate($fields, $reader, $keepSourceCase);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$fieldCode = (string)$fields['fieldCode'];
		$data = $result->getData();

		$existingId = $this->findDuplicate(
			$tableCode,
			$fieldCode,
			$data['keys'],
			$reader->getField($tableCode, $fieldCode),
			$excludeId,
			$keepSourceCase,
		);
		if ($existingId !== null)
		{
			$error = RowRuleError::create(RowRuleError::DUPLICATE, ['existingId' => $existingId]);

			return (new Result())->addError($error);
		}

		return (new Result())->setData([
			'tableCode' => $tableCode,
			'fieldCode' => $fieldCode,
			'values' => $data['values'],
			'description' => $data['description'],
		]);
	}

	/**
	 * There is no unique index: rules of the same table and field are read and their values compared in PHP,
	 * so two simultaneous equal creations may both pass.
	 *
	 * @param string[] $keys Comparison keys of the checked values, in any order.
	 * @param int|null $excludeId The rule being updated.
	 *
	 * @return int|null Identifier of the first stored duplicate.
	 */
	private function findDuplicate(
		string $tableCode,
		string $fieldCode,
		array $keys,
		FieldDescriptor $field,
		?int $excludeId,
		bool $keepSourceCase,
	): ?int
	{
		$keys = array_values(array_unique(array_map('strval', $keys)));
		sort($keys, SORT_STRING);

		foreach ($this->repository->findByTableAndField($tableCode, $fieldCode, $excludeId) as $rule)
		{
			if ($this->canonizer->getStoredKeys($field, $rule->getValues(), $keepSourceCase) === $keys)
			{
				return $rule->getId();
			}
		}

		return null;
	}

	private function resolveState(RowRule $rule, FieldDescriptorReader $reader): string
	{
		if (!$reader->hasTable($rule->getTableCode()))
		{
			return self::STATE_TABLE_MISSING;
		}

		$field = $reader->getField($rule->getTableCode(), $rule->getFieldCode());
		if ($field === null || !$field->isSupported)
		{
			return self::STATE_FIELD_MISSING;
		}

		$values = $rule->getValues();
		if ($values === [])
		{
			return self::STATE_FIELD_CHANGED;
		}

		foreach ($values as $item)
		{
			if (!is_array($item) || !$this->canonizer->isValueAcceptable($field, $item))
			{
				return self::STATE_FIELD_CHANGED;
			}
		}

		return self::STATE_OK;
	}

	private function createReader(): FieldDescriptorReader
	{
		return new FieldDescriptorReader($this->tableLoader);
	}

	private function createNotFoundResult(int $id): Result
	{
		return (new Result())->addError(RowRuleError::create(RowRuleError::NOT_FOUND, ['id' => $id]));
	}
}
