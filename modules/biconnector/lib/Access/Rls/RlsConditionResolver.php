<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Model\RowRuleTable;
use Bitrix\BIConnector\Internal\Services\RowRule\ConnectorTableDescriptionLoader;
use Bitrix\BIConnector\Internal\Services\RowRule\ExternalTableTypeReader;
use Bitrix\BIConnector\Internal\Services\RowRule\FieldDescriptorReader;
use Bitrix\BIConnector\Internal\Services\RowRule\RuleValueCanonizer;
use Bitrix\BIConnector\Internal\Services\RowRule\TableDescriptionLoaderInterface;
use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkGraph;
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
 *
 * When the links apply, the cell of a role on a linked table is also narrowed by the cell of the same role on the
 * parent, and the cell on a parent with a link of its own by the cell of that role on its parent, up to the root:
 * a role that does not view a table of the chain, a cell of the chain that lets nothing through, a link the
 * descriptions do not match, a cycle or a chain deeper than the graph allows and a table of a source that cannot
 * apply the link let no row of the child through. A role that views the parents without rules adds nothing.
 * A table of a 1C source takes the link conditions of its roles into its single conjunction.
 */
class RlsConditionResolver
{
	private const LOG_SOURCE = 'row_condition';
	private const REASON_LINK_BROKEN = 'LINK_BROKEN';
	private const REASON_LINK_NOT_APPLICABLE = 'LINK_NOT_APPLICABLE';
	private const REASON_LINK_CHAIN_INVALID = 'LINK_CHAIN_INVALID';

	/**
	 * A broken link is journaled once an hour per link, a failure once an hour per table and error code:
	 * the condition is computed on every data request, and one fault must not add a record on each of them.
	 */
	public const LOG_INTERVAL = 3600;
	public const LOG_MARK_DIR = '/biconnector/rls_condition_log';

	/**
	 * Sources of a child table whose rows a link can narrow; a system table has no source type.
	 */
	private const LINKABLE_SOURCE_TYPES = [
		Type::Csv,
		Type::Mysql,
		Type::Pgsql,
		Type::Clickhouse,
		Type::Rest,
		Type::Source1C,
	];

	private readonly TableDescriptionLoaderInterface $tableLoader;
	private readonly HrOrgStructureReader $org;
	private readonly RlsFingerprint $fingerprint;
	private readonly ExternalTableTypeReader $tableTypeReader;

	/**
	 * Link conditions of one computation by table and role: true when the parents add nothing, false when they
	 * let no row through. Two children of one parent share its condition.
	 *
	 * @var array<string, RlsLinkCondition|bool>
	 */
	private array $linkConditions = [];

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
	 * Links of tables to their parents take part only when the source of the links is given.
	 *
	 * @param array<string, array<int, int[]>> $viewRoleRuleIds Rule links of every role that views the table,
	 *     by table code and role.
	 * @param RlsLinkSource|null $links Links between table rows; null when they do not apply.
	 * @param array<string, array<int, int[]>> $parentViewRoleRuleIds Rule links of every role that views
	 *     a table of the chain above a linked table, by table code and role; a role that does not view it is absent.
	 *
	 * @return array<string, RlsAccess> By table code, in the order of the input.
	 */
	public function resolve(
		array $viewRoleRuleIds,
		?RlsLinkSource $links = null,
		array $parentViewRoleRuleIds = [],
	): array
	{
		$result = [];
		$pending = [];
		$this->linkConditions = [];
		/** @var array<string, list<TableLink>|null> $chains Null for a chain that lets no row through. */
		$chains = [];
		foreach ($viewRoleRuleIds as $tableCode => $roleRuleIds)
		{
			$tableCode = (string)$tableCode;
			if ($roleRuleIds === [])
			{
				$result[$tableCode] = RlsAccess::noAccess();

				continue;
			}

			$chain = [];
			if ($links !== null)
			{
				try
				{
					$chain = $this->findChain($tableCode, $links);
				}
				catch (\Throwable $exception)
				{
					$result[$tableCode] = RlsAccess::failed(RlsAccess::ERROR_EVAL_FAILED);
					self::logFailure($tableCode, RlsAccess::ERROR_EVAL_FAILED, $exception);

					continue;
				}
			}

			if ($chain !== [])
			{
				// a role without rules of its own may still be narrowed by the parent
				$chains[$tableCode] = $chain;
				$result[$tableCode] = null;
				$pending[$tableCode] = $roleRuleIds;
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

		$parentRoleRuleIds = [];
		foreach ($chains as $chain)
		{
			foreach ($chain ?? [] as $link)
			{
				$parentTableCode = $link->getParentTableCode();
				$parentRoleRuleIds[$parentTableCode] = $parentViewRoleRuleIds[$parentTableCode] ?? [];
			}
		}

		try
		{
			$typedTableCodes = array_keys($pending);
			foreach (array_keys($parentRoleRuleIds) as $parentTableCode)
			{
				if (!isset($pending[$parentTableCode]))
				{
					$typedTableCodes[] = (string)$parentTableCode;
				}
			}
			$tableTypes = $this->tableTypeReader->getTypes($typedTableCodes);
			$rules = $this->loadRules([...array_values($pending), ...array_values($parentRoleRuleIds)]);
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
				$linkContext = null;
				if (array_key_exists($tableCode, $chains))
				{
					$linkContext = [
						'links' => $links,
						'sourceType' => $tableType,
						'isChainValid' => $chains[$tableCode] !== null,
						'parentRoleRuleIds' => $parentRoleRuleIds,
						'tableTypes' => $tableTypes,
					];
				}

				$result[$tableCode] = $this->resolveTable(
					$tableCode,
					$roleRuleIds,
					$tableType === Type::Source1C,
					RuleValueCanonizer::isSourceCaseKept($tableType),
					$rules,
					$reader,
					$builder,
					$linkContext,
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
	 * @param array<int, int[]> $roleRuleIds By role.
	 * @param array<int, array> $rules
	 * @param array{
	 *     links: RlsLinkSource,
	 *     sourceType: Type|null,
	 *     isChainValid: bool,
	 *     parentRoleRuleIds: array<string, array<int, int[]>>,
	 *     tableTypes: array<string, Type|null>,
	 * }|null $linkContext The chain of links above the table, null for a table without a link.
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
		?array $linkContext = null,
	): RlsAccess
	{
		$cells = [];
		$isLinkUsable = null;
		foreach ($roleRuleIds as $roleId => $ruleIds)
		{
			$cell = $this->buildCell($tableCode, $ruleIds, $rules, $reader, $builder, $keepSourceCase);
			if ($cell !== null && $linkContext !== null)
			{
				$isLinkUsable ??=
					$linkContext['isChainValid']
					&& $this->isLinkUsable($tableCode, $linkContext['sourceType'])
				;
				$linkCondition = $isLinkUsable
					? $this->buildLinkCondition($tableCode, (int)$roleId, $linkContext, $rules, $reader, $builder)
					: false
				;
				if ($linkCondition === false)
				{
					$cell = null;
				}
				elseif ($linkCondition instanceof RlsLinkCondition)
				{
					$cell[] = $linkCondition;
				}
			}

			if ($cell !== null)
			{
				$cells[] = $cell;
			}
		}

		// only a linked table gets here with a role that is not narrowed at all
		if (in_array([], $cells, true))
		{
			return RlsAccess::unrestricted();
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
	 * Whether the source of the table can apply a link to its rows. The tables above it are parents, and a parent
	 * lives in the database of the portal.
	 */
	private function isLinkUsable(string $tableCode, ?Type $sourceType): bool
	{
		if ($sourceType !== null && !in_array($sourceType, self::LINKABLE_SOURCE_TYPES, true))
		{
			$this->logLinkNotApplicable($tableCode, $sourceType);

			return false;
		}

		return true;
	}

	/**
	 * The links from the table up to a parent without a link, nearest first.
	 *
	 * @return list<TableLink>|null Null when the saved links make a cycle or a chain deeper than the graph allows:
	 *     no such chain can be saved, but an earlier version may have left one.
	 *
	 * @throws \Throwable When the links cannot be read.
	 */
	private function findChain(string $tableCode, RlsLinkSource $links): ?array
	{
		$chain = [];
		$visited = [$tableCode => true];
		$current = $tableCode;
		while (($link = $links->findLink($current)) !== null)
		{
			$parentTableCode = $link->getParentTableCode();
			if (isset($visited[$parentTableCode]) || count($chain) === TableLinkGraph::MAX_DEPTH)
			{
				$this->logChainInvalid($tableCode, count($chain) + 1);

				return null;
			}

			$chain[] = $link;
			$visited[$parentTableCode] = true;
			$current = $parentTableCode;
		}

		return $chain;
	}

	/**
	 * The condition of the same role on the parent of the table, narrowed by its own parent up to the root.
	 *
	 * @param array{links: RlsLinkSource, parentRoleRuleIds: array<string, array<int, int[]>>, tableTypes: array}
	 *     $linkContext
	 * @param array<int, array> $rules
	 *
	 * @return RlsLinkCondition|bool True when the parents let every row through, false when they let none.
	 *
	 * @throws RlsException
	 */
	private function buildLinkCondition(
		string $tableCode,
		int $roleId,
		array $linkContext,
		array $rules,
		FieldDescriptorReader $reader,
		RlsConditionBuilder $builder,
	): RlsLinkCondition|bool
	{
		$key = $tableCode . '|' . $roleId;
		if (!array_key_exists($key, $this->linkConditions))
		{
			$this->linkConditions[$key] = $this->composeLinkCondition(
				$tableCode,
				$roleId,
				$linkContext,
				$rules,
				$reader,
				$builder,
			);
		}

		return $this->linkConditions[$key];
	}

	/**
	 * @param array{links: RlsLinkSource, parentRoleRuleIds: array<string, array<int, int[]>>, tableTypes: array}
	 *     $linkContext
	 * @param array<int, array> $rules
	 *
	 * @throws RlsException
	 */
	private function composeLinkCondition(
		string $tableCode,
		int $roleId,
		array $linkContext,
		array $rules,
		FieldDescriptorReader $reader,
		RlsConditionBuilder $builder,
	): RlsLinkCondition|bool
	{
		/** @var RlsLinkSource $links */
		$links = $linkContext['links'];
		$link = $links->findLink($tableCode);
		if ($link === null)
		{
			return true;
		}

		$parentTableCode = $link->getParentTableCode();
		$parentRoleRuleIds = $linkContext['parentRoleRuleIds'][$parentTableCode] ?? [];
		// a role that does not view the parent sees no row of the child
		if (!array_key_exists($roleId, $parentRoleRuleIds))
		{
			return false;
		}

		if (
			$reader->getField($tableCode, $link->getFieldCode())?->isLinkKey !== true
			|| $reader->getField($parentTableCode, $link->getParentFieldCode())?->isLinkKey !== true
		)
		{
			return false;
		}

		$parentCell = $this->buildCell(
			$parentTableCode,
			$parentRoleRuleIds[$roleId],
			$rules,
			$reader,
			$builder,
			RuleValueCanonizer::isSourceCaseKept($linkContext['tableTypes'][$parentTableCode] ?? null),
		);
		// a parent cell that lets nothing through is not a parent without rules
		if ($parentCell === null)
		{
			return false;
		}

		if ($links->findLink($parentTableCode) !== null)
		{
			$grandparentCondition = $this->buildLinkCondition(
				$parentTableCode,
				$roleId,
				$linkContext,
				$rules,
				$reader,
				$builder,
			);
			if ($grandparentCondition === false)
			{
				return false;
			}

			if ($grandparentCondition instanceof RlsLinkCondition)
			{
				$parentCell[] = $grandparentCondition;
			}
		}

		if ($parentCell === [])
		{
			return true;
		}

		// the keys of a parent built of several queries cannot be selected; the other roles keep their rows
		if ($reader->hasUnions($parentTableCode))
		{
			return false;
		}

		return new RlsLinkCondition(
			$link->getFieldCode(),
			$parentTableCode,
			$link->getParentFieldCode(),
			new RlsConditionCollection([$parentCell]),
		);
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

	private function logLinkNotApplicable(string $tableCode, Type $sourceType): void
	{
		self::logOncePerInterval(
			$tableCode . '|' . self::REASON_LINK_NOT_APPLICABLE,
			new Error(
				'A link of rows cannot be applied to a table of this source',
				self::REASON_LINK_NOT_APPLICABLE,
			),
			[
				'source' => self::LOG_SOURCE,
				'tableCode' => $tableCode,
				'sourceType' => $sourceType->value,
				'reason' => self::REASON_LINK_NOT_APPLICABLE,
			],
		);
	}

	private function logChainInvalid(string $tableCode, int $depth): void
	{
		self::logOncePerInterval(
			$tableCode . '|' . self::REASON_LINK_CHAIN_INVALID,
			new Error(
				'The saved links above a table make a cycle or a chain deeper than allowed',
				self::REASON_LINK_CHAIN_INVALID,
			),
			[
				'source' => self::LOG_SOURCE,
				'tableCode' => $tableCode,
				'reason' => self::REASON_LINK_CHAIN_INVALID,
				'depth' => $depth,
			],
		);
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
	 * @param list<array<int, int[]>> $roleRuleIdLists Rule links by role, one entry per table.
	 *
	 * @return array<int, array{ID: int, TABLE_CODE: string, FIELD_NAME: string, VALUE_DATA: mixed}>
	 */
	private function loadRules(array $roleRuleIdLists): array
	{
		$ruleIds = [];
		foreach ($roleRuleIdLists as $roleRuleIds)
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
