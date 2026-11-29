<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Internal\Model\RowRuleTable;
use Bitrix\BIConnector\Internal\Services\RowRule\ConnectorTableDescriptionLoader;
use Bitrix\BIConnector\Internal\Services\RowRule\ExternalTableTypeReader;
use Bitrix\BIConnector\Internal\Services\RowRule\FieldDescriptorReader;
use Bitrix\BIConnector\Internal\Services\RowRule\RuleValueCanonizer;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;
use Bitrix\BIConnector\Superset\Logger\Logger;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Error;

/**
 * Turns the links of the cells of the roles that view a table into the row condition of the viewer.
 *
 * A cell is the conjunction of its rules; the cells of the roles are united. A table of a 1C source takes one
 * conjunction of the conditions of all its cells instead. A free string of a table of a 1C or REST source keeps
 * the case the author typed: the source compares it by its own rules. A role that views the table without rules
 * lifts the condition. A cell with a rule that no longer fits lets no row through and drops out.
 */
class RlsConditionResolver
{
	private const LOG_SOURCE = 'row_condition';
	private const REASON_LINK_BROKEN = 'LINK_BROKEN';

	/**
	 * A broken link is journaled once an hour per link, a failure once an hour per table and error code:
	 * the condition is computed on every data request, and one fault must not add a record on each of them.
	 */
	public const LOG_INTERVAL = 3600;
	public const LOG_MARK_DIR = '/biconnector/rls_condition_log';

	private readonly TableDescriptionLoaderInterface $tableLoader;
	private readonly HrOrgStructureReader $org;
	private readonly RlsFingerprint $fingerprint;
	private readonly ExternalTableTypeReader $tableTypeReader;

	/**
	 * @param int $userId Viewer.
	 * @param TableDescriptionLoaderInterface|null $tableLoader Loader of table descriptions;
	 *     ConnectorTableDescriptionLoader, which fails on a description it cannot load, when null.
	 * @param HrOrgStructureReader|null $org
	 * @param RlsFingerprint|null $fingerprint
	 * @param ExternalTableTypeReader|null $tableTypeReader
	 */
	public function __construct(
		private readonly int $userId,
		?TableDescriptionLoaderInterface $tableLoader = null,
		?HrOrgStructureReader $org = null,
		?RlsFingerprint $fingerprint = null,
		?ExternalTableTypeReader $tableTypeReader = null,
	)
	{
		$this->tableLoader = $tableLoader ?? new ConnectorTableDescriptionLoader();
		$this->org = $org ?? new HrOrgStructureReader();
		$this->fingerprint = $fingerprint ?? new RlsFingerprint();
		$this->tableTypeReader = $tableTypeReader ?? new ExternalTableTypeReader();
	}

	/**
	 * @param array<string, list<int[]>> $viewRoleRuleIds Rule links of every role that views the table, by table code.
	 *
	 * @return array<string, RlsAccess> By table code, in the order of the input.
	 */
	public function resolve(array $viewRoleRuleIds): array
	{
		$result = [];
		$pending = [];
		foreach ($viewRoleRuleIds as $tableCode => $roleRuleIds)
		{
			$tableCode = (string)$tableCode;
			if ($roleRuleIds === [])
			{
				$result[$tableCode] = RlsAccess::noAccess();
			}
			elseif (in_array([], $roleRuleIds, true))
			{
				$result[$tableCode] = RlsAccess::unrestricted();
			}
			else
			{
				$result[$tableCode] = null;
				$pending[$tableCode] = $roleRuleIds;
			}
		}

		if ($pending === [])
		{
			return $result;
		}

		// without the secret no condition can be signed, so the catalog and the structure are not read
		if (!$this->fingerprint->canSign())
		{
			foreach ($pending as $tableCode => $roleRuleIds)
			{
				$result[$tableCode] = RlsAccess::failed(RlsAccess::ERROR_SECRET_MISSING);
			}

			return $result;
		}

		try
		{
			$tableTypes = $this->tableTypeReader->getTypes(array_keys($pending));
			$rules = $this->loadRules($pending);
		}
		catch (\Throwable $exception)
		{
			foreach ($pending as $tableCode => $roleRuleIds)
			{
				$result[$tableCode] = RlsAccess::failed(RlsAccess::ERROR_EVAL_FAILED);
				self::logFailure($tableCode, RlsAccess::ERROR_EVAL_FAILED, $exception);
			}

			return $result;
		}

		// a description that failed to load must fail the table, not drop its rules as fields gone
		$reader = new FieldDescriptorReader($this->tableLoader);
		$builder = new RlsConditionBuilder(new TokenExpander($this->userId, $this->org));
		foreach ($pending as $tableCode => $roleRuleIds)
		{
			$tableType = $tableTypes[$tableCode] ?? null;
			try
			{
				$result[$tableCode] = $this->resolveTable(
					$tableCode,
					$roleRuleIds,
					$tableType === Type::Source1C,
					RuleValueCanonizer::isSourceCaseKept($tableType),
					$rules,
					$reader,
					$builder,
				);
			}
			catch (RlsException $exception)
			{
				$result[$tableCode] = RlsAccess::failed($exception->getErrorCode());
				self::logFailure($tableCode, $exception->getErrorCode(), $exception);
			}
			catch (\Throwable $exception)
			{
				$result[$tableCode] = RlsAccess::failed(RlsAccess::ERROR_EVAL_FAILED);
				self::logFailure($tableCode, RlsAccess::ERROR_EVAL_FAILED, $exception);
			}
		}

		return $result;
	}

	/**
	 * @param RlsConditionBuilder $builder
	 * @param array $ruleRow Row of the rule, of the table being resolved.
	 * @param string $tableCode
	 * @param FieldDescriptorReader $reader
	 * @param bool $keepSourceCase The table is compared by the rules of its source.
	 *
	 * @return RlsCondition|null
	 *
	 * @throws RlsException
	 */
	private function buildCondition(
		RlsConditionBuilder $builder,
		array $ruleRow,
		string $tableCode,
		FieldDescriptorReader $reader,
		bool $keepSourceCase = false,
	): ?RlsCondition
	{
		$field = $reader->getField($tableCode, (string)$ruleRow['FIELD_NAME']);
		$ownerField = $field?->ownerField !== null ? $reader->getField($tableCode, $field->ownerField) : null;

		return $builder->build($ruleRow, $field, $ownerField, $keepSourceCase);
	}

	/**
	 * @param list<int[]> $roleRuleIds
	 * @param array<int, array> $rules
	 *
	 * @throws RlsException
	 */
	private function resolveTable(
		string $tableCode,
		array $roleRuleIds,
		bool $isOneC,
		bool $keepSourceCase,
		array $rules,
		FieldDescriptorReader $reader,
		RlsConditionBuilder $builder,
	): RlsAccess
	{
		$cells = [];
		foreach ($roleRuleIds as $ruleIds)
		{
			$cell = $this->buildCell($tableCode, $ruleIds, $rules, $reader, $builder, $keepSourceCase);
			if ($cell !== null)
			{
				$cells[] = $cell;
			}
		}

		if ($isOneC)
		{
			$collection = $cells === []
				? RlsConditionCollection::false(true)
				: new RlsConditionCollection([array_merge(...$cells)], true)
			;
		}
		else
		{
			$collection = new RlsConditionCollection($cells);
		}

		$rowFingerprint = $this->fingerprint->sign($collection);
		if ($rowFingerprint === null)
		{
			return RlsAccess::failed(RlsAccess::ERROR_SECRET_MISSING);
		}

		return RlsAccess::restricted($collection, $rowFingerprint);
	}

	/**
	 * @param int[] $ruleIds
	 * @param array<int, array> $rules
	 *
	 * @return list<RlsCondition>|null Null when the cell lets no row through.
	 *
	 * @throws RlsException
	 */
	private function buildCell(
		string $tableCode,
		array $ruleIds,
		array $rules,
		FieldDescriptorReader $reader,
		RlsConditionBuilder $builder,
		bool $keepSourceCase,
	): ?array
	{
		$conditions = [];
		$isFalse = false;
		foreach (array_unique(array_map('intval', $ruleIds)) as $ruleId)
		{
			$ruleRow = $rules[$ruleId] ?? null;
			if ($ruleRow === null || (string)$ruleRow['TABLE_CODE'] !== $tableCode)
			{
				$this->logBrokenLink($tableCode, $ruleId);
				$isFalse = true;

				continue;
			}

			$condition = $this->buildCondition($builder, $ruleRow, $tableCode, $reader, $keepSourceCase);
			if ($condition === null)
			{
				$isFalse = true;

				continue;
			}

			$conditions[] = $condition;
		}

		return $isFalse ? null : $conditions;
	}

	private function logBrokenLink(string $tableCode, int $ruleId): void
	{
		self::logOncePerInterval(
			$tableCode . '|' . self::REASON_LINK_BROKEN . '|' . $ruleId,
			new Error('A cell links to a missing row rule or to a rule of another table', self::REASON_LINK_BROKEN),
			[
				'source' => self::LOG_SOURCE,
				'tableCode' => $tableCode,
				'ruleId' => $ruleId,
				'reason' => self::REASON_LINK_BROKEN,
			],
		);
	}

	/**
	 * Journals a failure to compute the condition of a table: the code and the classes of the exception only,
	 * its message may carry the values of the rules.
	 */
	public static function logFailure(string $tableCode, string $errorCode, \Throwable $exception): void
	{
		$previous = $exception->getPrevious();
		self::logOncePerInterval(
			$tableCode . '|' . $errorCode,
			new Error('The row condition of a table cannot be computed', $errorCode),
			[
				'source' => self::LOG_SOURCE,
				'tableCode' => $tableCode,
				'reason' => $errorCode,
				'exception' => $exception::class,
				'previous' => $previous ? $previous::class : null,
			],
		);
	}

	private static function logOncePerInterval(string $markKey, Error $error, array $fields): void
	{
		try
		{
			$cache = Cache::createInstance();
			if ($cache->initCache(self::LOG_INTERVAL, md5($markKey), self::LOG_MARK_DIR))
			{
				return;
			}
			$cache->startDataCache();
			$cache->endDataCache(['loggedAt' => time()]);

			Logger::logWarning([$error], $fields);
		}
		catch (\Throwable)
		{
			// the answer stands without the record
		}
	}

	/**
	 * @param array<string, list<int[]>> $roleRuleIdsByTable
	 *
	 * @return array<int, array{ID: int, TABLE_CODE: string, FIELD_NAME: string, VALUE_DATA: mixed}>
	 */
	private function loadRules(array $roleRuleIdsByTable): array
	{
		$ruleIds = [];
		foreach ($roleRuleIdsByTable as $roleRuleIds)
		{
			foreach ($roleRuleIds as $ids)
			{
				foreach ($ids as $ruleId)
				{
					$ruleIds[(int)$ruleId] = (int)$ruleId;
				}
			}
		}

		if ($ruleIds === [])
		{
			return [];
		}

		$rows = RowRuleTable::query()
			->setSelect(['ID', 'TABLE_CODE', 'FIELD_NAME', 'VALUE_DATA'])
			->whereIn('ID', array_values($ruleIds))
			->exec()
		;

		$rules = [];
		while ($row = $rows->fetch())
		{
			$rules[(int)$row['ID']] = $row;
		}

		return $rules;
	}
}
