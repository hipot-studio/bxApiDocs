<?php

namespace Bitrix\BIConnector\DataSourceConnector\Connector;

use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\Result;
use Bitrix\Main\Error;
use Bitrix\BIConnector\Aggregate;
use Bitrix\BIConnector\Access\Rls\RlsConditionCollection;
use Bitrix\BIConnector\Access\Rls\RlsLinkCondition;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\DataSourceConnector\Aggregation;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsApplyException;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsCompiledCondition;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsFieldSupport;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsLinkKeyReader;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsMasker;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsParentKeyList;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsParentKeyQuery;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsScope;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsSqlCompiler;
use Bitrix\BIConnector\DB\BiAggregationDialectInterface;
use Bitrix\BIConnector\DB\ClickhouseConnection;
use Bitrix\BIConnector\ExternalSource\Dataset\Connector\ExternalSql;
use Bitrix\Main\DB;

class Sql extends Base
{
	protected const ANALYTIC_TAG_DATASET = 'system';

	private const ABORT_CHECK_DB_ROW_INTERVAL = 500;

	protected ?string $biQueryError = null;

	/** @var array<string, ?Base> Connectors of the parent tables of the links, by the code of the table. */
	private array $rlsParents = [];

	/** Hides the condition on the rows of the query being executed; null when it has none. */
	protected ?RlsMasker $queryMasker = null;

	/**
	 * Aggregation is delegated only when the connection is available and its helper implements the
	 * aggregation contract; the dataset gates of design §6.5 are evaluated inside Capabilities.
	 */
	public function getAggregationCapabilities(): Aggregation\Capabilities
	{
		if (!Feature::isAggregationPushdownEnabled())
		{
			return Aggregation\Capabilities::unsupported();
		}

		return Aggregation\Capabilities::build(
			$this->getAggregationDialect(),
			$this->getDatasetSchema(),
			$this->getAggregationScopeId(),
		);
	}

	protected function getAggregationDialect(): ?BiAggregationDialectInterface
	{
		try
		{
			$helper = $this->getConnection()?->getSqlHelper();
		}
		catch (\Throwable)
		{
			return null;
		}

		return $helper instanceof BiAggregationDialectInterface ? $helper : null;
	}

	/**
	 * A statement can be generated as soon as the connection helper implements the aggregation contract.
	 */
	protected function canDelegateAggregation(): bool
	{
		return $this->getAggregationDialect() !== null;
	}

	/**
	 * The aggregated statement of the dialect of this connection.
	 *
	 * @throws Aggregation\AggregationException
	 */
	protected function buildAggregatedQuery(
		Aggregation\Request $request,
		Aggregation\DatasetSchema $schema,
		string $whereClause,
		string $joins,
	): string
	{
		$dialect = $this->getAggregationDialect();
		if ($dialect === null)
		{
			// The condition is answered before the block is read, so a connection that goes away in
			// between arrives here: refused with the very code that condition would have produced.
			throw Aggregation\AggregationException::unsupported('dialect does not support aggregation');
		}

		$builder = new Aggregation\SqlBuilder($dialect, $schema, $this->getDateFormats());

		return $builder->build($request, $whereClause, $joins);
	}

	/**
	 * Compiles the condition on the rows in the dialect of the connection and registers the joins of its fields.
	 *
	 * @throws RlsApplyException
	 */
	protected function applyRlsScope(RlsScope $scope, \CBIConnectorSqlBuilder $builder): void
	{
		$predicate = $scope->getConditions();
		if ($predicate === null)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		// A condition nothing passes needs no branch of a UNION: the reading is printed without them and answers
		// no rows.
		$unions = $this->rawInfo['UNIONS'] ?? [];
		if (!empty($unions) && $predicate->isFalse())
		{
			$this->rlsEmpty = true;
			$unions = [];
		}

		try
		{
			$connection = $this->getConnection();
		}
		catch (\Throwable)
		{
			$connection = null;
		}

		if ($connection === null)
		{
			throw new RlsApplyException(RlsScope::REASON_DIALECT_UNSUPPORTED);
		}

		$compiler = new RlsSqlCompiler($connection, $this->isRlsDatabaseCollationTrusted());
		$hasKeyList = false;
		$parentKeys = $this->createRlsParentKeys($connection, $hasKeyList);

		$fields = $this->rawInfo['FIELDS'] ?? [];
		$groupKeys = $this->rawInfo['GROUP'] ?? [];
		$condition = $compiler->compile($predicate, $fields, $groupKeys, $parentKeys);

		$branches = [];
		if (!empty($unions))
		{
			// A grouped row set has no rows of its own in a branch to filter.
			if (!empty($groupKeys))
			{
				throw new RlsApplyException(RlsScope::REASON_UNIONS_UNSUPPORTED);
			}

			foreach ($unions as $index => $union)
			{
				$branchFields = self::getRlsUnionFields(
					$fields,
					(array)($union['FIELDS'] ?? []),
					$condition->fieldCodes,
				);
				$branches[$index] = $compiler->compile($predicate, $branchFields, [], $parentKeys);
			}
		}

		// Only a statement with the keys of a parent may outgrow the default bound of the size of a query.
		if ($connection instanceof ClickhouseConnection)
		{
			$connection->setQuerySizeRaised($hasKeyList);
		}

		$this->rlsCondition = $branches === []
			? $condition
			: new RlsCompiledCondition($condition->sql, $condition->fieldCodes, $condition->maskFragments, $branches)
		;

		$this->registerRlsConditionFields($builder);
	}

	/**
	 * The keys of the parent of a link for a condition compiled on the connection: a subquery on the same
	 * connection, a list of keys for an external database. The connector of each parent is found once.
	 *
	 * @param bool $hasKeyList Set when a parent gets its keys as a list.
	 *
	 * @return \Closure(RlsLinkCondition): (RlsParentKeyQuery|RlsParentKeyList)
	 */
	protected function createRlsParentKeys(DB\Connection $connection, bool &$hasKeyList = false): \Closure
	{
		$parentOf = $this->getRlsParentOf();

		return function (RlsLinkCondition $link) use (
			$connection,
			$parentOf,
			&$hasKeyList,
		): RlsParentKeyQuery|RlsParentKeyList
		{
			$parent = $parentOf($link->parentTableCode);
			if (!$parent instanceof self)
			{
				throw new RlsApplyException(RlsScope::REASON_CONNECTOR_UNSUPPORTED);
			}

			if ($parent->getRlsKeyConnection() === $connection)
			{
				return $parent->buildRlsKeySubquery($link->parent, $link->parentFieldCode, $connection);
			}

			// The parent rows stay in the database of the portal; an external database gets their keys as a list.
			if ($this instanceof ExternalSql)
			{
				$hasKeyList = true;

				return new RlsParentKeyList($this->createRlsLinkKeyReader($parentOf)->read($link));
			}

			throw new RlsApplyException(RlsScope::REASON_CONNECTOR_UNSUPPORTED);
		};
	}

	/**
	 * The connection the keys of this table are read on, null when there is none.
	 */
	private function getRlsKeyConnection(): ?DB\Connection
	{
		try
		{
			return $this->getConnection();
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * The fields of a branch of the UNION as the compiler reads them: the type and the other properties of a field
	 * come from the main description, the expression and the joins from the branch.
	 *
	 * @param array $fields FIELDS of the main description.
	 * @param array $unionFields FIELDS of the branch.
	 * @param list<string> $conditionFieldCodes Fields the condition reads.
	 *
	 * @return array
	 *
	 * @throws RlsApplyException A field of the condition the branch does not describe: the branch cannot be
	 * filtered, and it is never read without the condition.
	 */
	private static function getRlsUnionFields(array $fields, array $unionFields, array $conditionFieldCodes): array
	{
		foreach ($conditionFieldCodes as $fieldCode)
		{
			if (!isset($fields[$fieldCode]) || !is_array($unionFields[$fieldCode] ?? null))
			{
				throw new RlsApplyException(RlsScope::REASON_UNIONS_UNSUPPORTED);
			}
		}

		$result = [];
		foreach ($unionFields as $fieldCode => $unionField)
		{
			if (!is_array($unionField) || !is_array($fields[$fieldCode] ?? null))
			{
				continue;
			}

			$field = $fields[$fieldCode];
			unset($field['IS_FIELD_NAME_PREPARED'], $field['JOIN'], $field['LEFT_JOIN'], $field['TABLE_ALIAS']);
			foreach (['FIELD_NAME', 'IS_FIELD_NAME_PREPARED', 'JOIN', 'LEFT_JOIN', 'TABLE_ALIAS'] as $key)
			{
				if (array_key_exists($key, $unionField))
				{
					$field[$key] = $unionField[$key];
				}
			}

			$result[$fieldCode] = $field;
		}

		return $result;
	}

	/**
	 * The keys of the rows of this table that pass the condition, as a subquery for the condition of a child table
	 * on the same connection. The subquery runs on its own and references no alias of the query of the child.
	 *
	 * @param RlsConditionCollection $parent Condition on the rows of this table; a link condition in it is the one
	 *     of the link of this table, compiled into a subquery of its own parent.
	 * @param string $keyFieldCode Field of this table the child points to.
	 * @param DB\Connection $childConnection Connection the query of the child runs on.
	 *
	 * @return RlsParentKeyQuery
	 *
	 * @throws RlsApplyException
	 */
	public function buildRlsKeySubquery(
		RlsConditionCollection $parent,
		string $keyFieldCode,
		DB\Connection $childConnection,
	): RlsParentKeyQuery
	{
		return $this->buildRlsKeyQuery($parent, $keyFieldCode, $childConnection, null);
	}

	/**
	 * @param int|null $distinctLimit Null for the subquery of buildRlsKeySubquery(); otherwise the query reads at
	 *     most that many distinct non-null keys. DISTINCT and LIMIT stay in the query over the table and not over a
	 *     derived table of it: MySQL 5.6 materializes a derived table whole before its outer LIMIT.
	 *
	 * @throws RlsApplyException
	 */
	private function buildRlsKeyQuery(
		RlsConditionCollection $parent,
		string $keyFieldCode,
		DB\Connection $childConnection,
		?int $distinctLimit,
	): RlsParentKeyQuery
	{
		try
		{
			$connection = $this->getConnection();
		}
		catch (\Throwable)
		{
			$connection = null;
		}

		if ($connection === null || $connection !== $childConnection)
		{
			throw new RlsApplyException(RlsScope::REASON_CONNECTOR_UNSUPPORTED);
		}

		if (!empty($this->rawInfo['UNIONS']))
		{
			throw new RlsApplyException(RlsScope::REASON_UNIONS_UNSUPPORTED);
		}

		$fields = $this->rawInfo['FIELDS'] ?? [];
		$groupKeys = $this->rawInfo['GROUP'] ?? [];
		$keyField = $fields[$keyFieldCode] ?? null;
		if (!is_array($keyField) || !RlsFieldSupport::isLinkKey($keyField, $groupKeys))
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		$compiler = new RlsSqlCompiler($connection, $this->isRlsDatabaseCollationTrusted());
		$condition = $compiler->compile($parent, $fields, $groupKeys, $this->createRlsParentKeys($connection));

		$builder = new \CBIConnectorSqlBuilder();
		$builder->setConnection($connection);
		$builder->SetFields($fields);
		if (isset($this->rawInfo['FILTER_FIELDS']))
		{
			$builder->AddFields($this->rawInfo['FILTER_FIELDS']);
		}

		$filterSql = $this->compileRlsParentFilter($builder);
		foreach ([$keyFieldCode, ...$condition->fieldCodes] as $fieldCode)
		{
			$builder->RegisterFilterField($fieldCode);
		}

		$joins = (string)$builder->GetJoins();
		$keySql = $compiler->formatFieldName($keyField);
		$where = self::joinRlsCondition($filterSql, $condition->sql);
		if ($distinctLimit !== null)
		{
			$where = self::joinRlsCondition($where, $keySql . ' IS NOT NULL');
		}

		return new RlsParentKeyQuery(
			'SELECT ' . ($distinctLimit !== null ? 'DISTINCT ' : '') . $keySql . ' AS K'
			. ' FROM ' . $this->rawInfo['TABLE_NAME'] . ' AS ' . $this->rawInfo['TABLE_ALIAS']
			. ($joins !== '' ? ' ' . $joins : '')
			. ' WHERE ' . $where
			. ($distinctLimit !== null ? ' LIMIT ' . max(0, $distinctLimit) : ''),
			$condition->maskFragments,
		);
	}

	/**
	 * The distinct keys of the rows of this table that pass the condition, read by the query of
	 * buildRlsKeySubquery() with DISTINCT and LIMIT, for the condition of a child table on another connection.
	 *
	 * @param RlsConditionCollection $parent Condition on the rows of this table; a link condition in it is the one
	 *     of the link of this table, compiled into a subquery of its own parent.
	 * @param string $keyFieldCode Field of this table the child points to.
	 * @param int $limit The most keys to read.
	 *
	 * @return list<string> Integer keys; a row without a key passes no child row and gives none.
	 *
	 * @throws RlsApplyException
	 */
	public function selectRlsKeys(RlsConditionCollection $parent, string $keyFieldCode, int $limit): array
	{
		$connection = $this->getRlsKeyConnection();
		if ($connection === null)
		{
			throw new RlsApplyException(RlsScope::REASON_CONNECTOR_UNSUPPORTED);
		}

		$sql = $this->buildRlsKeyQuery($parent, $keyFieldCode, $connection, $limit)->sql;

		try
		{
			$result = $this->executeBiQuery($connection, $sql);
			if ($result === false)
			{
				throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
			}

			// The result of the bi mode is read to the end before anything is refused: a result left unread breaks
			// the next query of the connection.
			$values = [];
			while ($row = $result->fetch())
			{
				$values[] = is_array($row) ? reset($row) : null;
			}
		}
		catch (RlsApplyException $exception)
		{
			throw $exception;
		}
		catch (\Throwable)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}
		finally
		{
			$this->restoreSqlTimeLimit();
		}

		$keys = [];
		foreach ($values as $value)
		{
			if (is_int($value))
			{
				$value = (string)$value;
			}

			if (!is_string($value) || !preg_match('/^-?\d+$/D', $value))
			{
				throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
			}

			$keys[] = $value;
		}

		return $keys;
	}

	/**
	 * The connector of the parent table of a link, null when there is none.
	 */
	protected function getRlsParentConnector(string $tableCode): ?Base
	{
		return RlsLinkKeyReader::createParentConnector($tableCode);
	}

	/**
	 * An external database gets the keys of the parents as a list. They are read before its connection is opened,
	 * so a list over the ceiling is refused without reaching the source; the reader remembers the keys, or the
	 * refusal, for the compilation of the condition.
	 */
	protected function prepareRlsScope(RlsScope $scope): void
	{
		$this->rlsParents = [];
		$predicate = $scope->getConditions();
		if (!$this instanceof ExternalSql || $predicate === null)
		{
			return;
		}

		$reader = $this->createRlsLinkKeyReader($this->getRlsParentOf());
		foreach (RlsSqlCompiler::getLinksToRead($predicate) as $link)
		{
			$reader->read($link);
		}
	}

	/**
	 * The connectors of the parent tables, each looked up once for the reading.
	 *
	 * @return \Closure(string): ?Base
	 */
	private function getRlsParentOf(): \Closure
	{
		return function (string $tableCode): ?Base
		{
			if (!array_key_exists($tableCode, $this->rlsParents))
			{
				$this->rlsParents[$tableCode] = $this->getRlsParentConnector($tableCode);
			}

			return $this->rlsParents[$tableCode];
		};
	}

	/**
	 * @param \Closure(string): ?Base $parentOf
	 */
	private function createRlsLinkKeyReader(\Closure $parentOf): RlsLinkKeyReader
	{
		$reader = new RlsLinkKeyReader($parentOf);
		$reader->setQueryLimits($this->sqlTimeLimitSeconds, $this->abortCheck);

		return $reader;
	}

	/**
	 * The FILTER of the description: a parent read without it would let through the rows it hides.
	 *
	 * @throws RlsApplyException
	 */
	private function compileRlsParentFilter(\CBIConnectorSqlBuilder $builder): string
	{
		$filter = $this->rawInfo['FILTER'] ?? [];
		try
		{
			// GetQuery() resets the joins, so it goes before the fields of the subquery are registered.
			$filterSql = (string)$builder->GetQuery(is_array($filter) ? $filter : []);
		}
		catch (\Throwable)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		if (!empty($filter) && $filterSql === '')
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		return $filterSql;
	}

	/**
	 * @return array{readRows: int, readBytes: int}|null
	 */
	public function getLastScanStatistics(): ?array
	{
		try
		{
			$connection = $this->getConnection();
		}
		catch (\Throwable)
		{
			return null;
		}

		// Only a source that reports the scanned volume can answer; the others stay silent.
		if ($connection === null || !method_exists($connection, 'getLastQueryStatistics'))
		{
			return null;
		}

		return $connection->getLastQueryStatistics();
	}

	/**
	 * @return DB\Result|bool
	 * @throws ConfigurationException
	 */
	protected function biQuery(string $sql): DB\Result|bool
	{
		$connection = $this->getConnection();
		if (!$connection)
		{
			return false;
		}

		return $this->executeBiQuery($connection, $sql);
	}

	protected function executeBiQuery(DB\Connection $connection, string $sql): DB\Result|bool
	{
		$this->activeQueryConnection = $connection;
		$this->biQueryError = null;

		if (!$this->requiresPinnedExecutorConnection())
		{
			return $connection->biQuery($sql);
		}

		$pool = \Bitrix\Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (!$this->applySqlTimeLimit($connection))
			{
				$this->biQueryError = 'Failed to enforce SQL time limit';

				return false;
			}

			return $connection->biQuery($sql);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * @throws ConfigurationException
	 */
	protected function getQueryErrorMessage(): string
	{
		if ($this->biQueryError !== null)
		{
			return $this->biQueryError;
		}

		return ($this->activeQueryConnection ?? $this->getConnection())?->getErrorMessage() ?? '';
	}

	/**
	 * @param array $parameters
	 * @param int $limit
	 * @param array $dateFormats
	 *
	 * @return \Generator
	 *
	 * @throws ConfigurationException
	 */
	public function query(
		array $parameters,
		int $limit,
		array $dateFormats = [],
	): \Generator
	{
		$result = new Result();
		$this->queryMasker = null;
		$data = $this->getFormattedData($parameters, $dateFormats);
		if (isset($data['error']))
		{
			$result->addError(new Error($data['error']));

			return $result;
		}

		$this->queryMasker = $data['rlsMasker'] ?? null;

		$resultQuery = $this->biQuery($data['sql']);
		if (!$resultQuery)
		{
			$result->addError(new Error(
				'SQL_ERROR',
				0,
				['description' => $this->maskQueryError($this->getQueryErrorMessage())],
			));

			return $result;
		}

		$schema = $data['schema'] ?? [];
		$shadowFields = $data['shadowFields'] ?? [];
		$extraCount = count($shadowFields);
		$selectFields = array_merge(array_values($schema) , array_values($shadowFields));

		$primary = [];
		foreach ($selectFields as $i => $fieldInfo)
		{
			if (isset($fieldInfo['IS_PRIMARY']) && $fieldInfo['IS_PRIMARY'] === 'Y')
			{
				$primary[] = $i;
			}
		}

		$groupFields = [];
		foreach ($selectFields as $i => $fieldInfo)
		{
			if (isset($fieldInfo['GROUP_CONCAT']))
			{
				foreach ($selectFields as $j => $keyInfo)
				{
					if ($keyInfo['ID'] === $fieldInfo['GROUP_KEY'])
					{
						if (($fieldInfo['TYPE'] ?? null) === 'ARRAY_STRING')
						{
							$delimiter = null;
							if ($fieldInfo['IS_VALUE_SPLITABLE'] ?? false)
							{
								$delimiter = $fieldInfo['GROUP_CONCAT'];
							}

							$groupFields[$i] = [
								'unique_id' => $j,
								'state' => new Aggregate\ArrayStringState($delimiter),
							];
						}
						else
						{
							$groupFields[$i] = [
								'unique_id' => $j,
								'state' => new Aggregate\ConcatState($fieldInfo['GROUP_CONCAT']),
							];
						}

						break;
					}
				}
			}
			elseif (isset($fieldInfo['GROUP_COUNT']))
			{
				foreach ($selectFields as $j => $keyInfo)
				{
					if ($keyInfo['ID'] === $fieldInfo['GROUP_KEY'])
					{
						$groupFields[$i] = [
							'unique_id' => $j,
							'state' => new Aggregate\CountState($fieldInfo['GROUP_COUNT'] === 'DISTINCT'),
						];

						break;
					}
				}
			}
		}

		$prevPrimaryKey = '';
		$outputRow = null;
		$rowsCount = 0;
		$rowsSinceAbortCheck = 0;

		// A server may fail after the rows started flowing - ClickHouse answers 200, streams data and
		// appends the error to the body - and such a failure surfaces as an exception from fetch().
		// Caught here and turned into the same Result the early failures return, so the endpoint can
		// finish its buffers and report the aggregation as not applied instead of dying mid-stream.
		try
		{
			while ($row = $resultQuery->fetch())
			{
				if (++$rowsSinceAbortCheck >= self::ABORT_CHECK_DB_ROW_INTERVAL)
				{
					$rowsSinceAbortCheck = 0;
					if ($this->shouldAbort())
					{
						$this->abortActiveQuery();

						return $result;
					}
				}

				if ($limit && $rowsCount === $limit)
				{
					/** It`s total prohibited for changing `continue` to `break` for avoiding `Commands out of sync`. The issue is 0205035 */
					continue;
				}

				$onAfterCallbacks = $data['onAfterFetch'] ?? [];
				foreach ($onAfterCallbacks as $i => $callback)
				{
					$row[$i] = $callback($row[$i], $dateFormats);
				}

				$primaryKey = '';
				foreach ($primary as $primaryIndex)
				{
					if ($primaryKey)
					{
						$primaryKey .= '-';
					}
					$primaryKey .= $row[$primaryIndex];
				}

				if ($primary && $groupFields)
				{
					if ($outputRow === null)
					{
						$outputRow = $row;
						foreach ($groupFields as $i => $groupInfo)
						{
							$groupId = $row[$groupInfo['unique_id']];
							$outputRow[$i] = clone $groupInfo['state'];
							$outputRow[$i]->updateState($groupId, $row[$i]);
						}
					}
					elseif ($primaryKey === $prevPrimaryKey)
					{
						foreach ($groupFields as $i => $groupInfo)
						{
							$groupId = $row[$groupInfo['unique_id']];
							$outputRow[$i]->updateState($groupId, $row[$i]);
						}
					}
					else
					{
						foreach ($groupFields as $i => $groupInfo)
						{
							$outputRow[$i] = $outputRow[$i]->output();
						}
						if ($extraCount)
						{
							array_splice($outputRow, -$extraCount);
						}

						yield $outputRow;
						$rowsCount++;

						$outputRow = $row;
						foreach ($groupFields as $i => $groupInfo)
						{
							$groupId = $row[$groupInfo['unique_id']];
							$outputRow[$i] = clone $groupInfo['state'];
							$outputRow[$i]->updateState($groupId, $row[$i]);
						}
					}
					$prevPrimaryKey = $primaryKey;
				}
				else
				{
					if ($extraCount)
					{
						array_splice($row, -$extraCount);
					}

					yield $row;
					$rowsCount++;
				}
			}

			if ($outputRow && !($limit && $rowsCount === $limit))
			{
				foreach ($groupFields as $i => $groupInfo)
				{
					$outputRow[$i] = $outputRow[$i]->output();
				}

				if ($extraCount)
				{
					array_splice($outputRow, -$extraCount);
				}

				yield $outputRow;
			}
		}
		catch (DB\SqlQueryException $exception)
		{
			$result->addError(
				new Error(
					'SQL_ERROR',
					0,
					['description' => $this->maskQueryError(
						$exception->getDatabaseMessage() ?: $exception->getMessage()
					)],
				),
			);
		}
		catch (\Exception $exception)
		{
			\AddMessage2Log(
				'biconnector: unexpected failure while reading the query result of dataset "'
				. $this->name . '": ' . $this->maskQueryError((string)$exception),
				'biconnector',
			);

			$result->addError(new Error('SQL_ERROR'));
		}
		finally
		{
			$this->restoreSqlTimeLimit();
		}

		return $result;
	}

	/**
	 * The text of an error of the database without the values of the condition on the rows.
	 */
	protected function maskQueryError(string $text): string
	{
		return $this->queryMasker?->maskErrorText($text) ?? $text;
	}

	/**
	 * @param \CBIConnectorSqlBuilder $builder
	 * @param array $tableInfo
	 * @param array|null $where
	 * @param array|null $queryParameters
	 * @param string|null $rlsCondition Compiled condition on the rows, null when there is none.
	 * @param array|null $reportWhere The filter of the report within $where, without the built-in filter of the
	 * description: the part of it that holds in the branches of the UNION.
	 *
	 * @return string
	 */
	protected function getPrintedQuery(
		\CBIConnectorSqlBuilder $builder,
		array $tableInfo,
		?array $where = null,
		?array $queryParameters = null,
		?string $rlsCondition = null,
		?array $reportWhere = null,
	): string
	{
		$additionalJoins = $builder->GetJoins();

		$queryWhere = null;
		$whereJoints = null;
		if ($where)
		{
			// GetQuery() resets the joins, so the fields of the condition are registered again after it.
			$queryWhere = $builder->GetQuery($where);
			$this->registerRlsConditionFields($builder);
			$whereJoints = $builder->GetJoins();
		}
		elseif ($rlsCondition !== null)
		{
			// Only the joins of the condition: the ones of the selected fields do not belong to the subquery.
			$builder->GetQuery([]);
			$this->registerRlsConditionFields($builder);
			$whereJoints = $builder->GetJoins();
		}

		$queryWhere = self::joinRlsCondition($queryWhere, $rlsCondition);

		$limit = null;
		$limitSubQuery = null;
		if (
			isset($queryParameters['limit'])
			&& $queryParameters['limit'] > 0
			&& is_array($tableInfo['FIELDS'])
		)
		{
			$primaryKey = null;
			foreach ($tableInfo['FIELDS'] as $id => $fieldInfo)
			{
				if (($fieldInfo['IS_PRIMARY'] ?? null) === 'Y')
				{
					$primaryKey = $fieldInfo['FIELD_NAME'];
					$connection = $this->getConnection();
					if (!$connection)
					{
						break;
					}
					$helper = $connection->getSqlHelper();
					$primaryKey = $helper->forSql($primaryKey);

					break;
				}
			}

			$limit = "limit " . (int)$queryParameters['limit'];
			if (!empty($primaryKey))
			{
				$limit = " order by {$primaryKey} asc \n {$limit}";
			}

			// A sort key with a table alias is invalid after UNION branches, so the limit of a dataset
			// with branches always goes into the subquery, whether the main branch has joins or not.
			if (!empty($additionalJoins) || !empty($tableInfo['UNIONS']))
			{
				if (!empty($primaryKey) && !empty($fieldInfo['FIELD_NAME']))
				{
					$subSelect = "	
						select $primaryKey as ID
						from
						{$tableInfo['TABLE_NAME']} AS {$tableInfo['TABLE_ALIAS']}
					";
					if ($queryWhere)
					{
						$subSelect .= $whereJoints ? "\n {$whereJoints}" : '';
						$subSelect .= $queryWhere ? "\n WHERE {$queryWhere}" : '';
					}

					$subSelect .= "\n {$limit} \n";
					$limitSubQuery = "INNER JOIN ({$subSelect}) as SUBQRYLIMIT on SUBQRYLIMIT.ID = {$primaryKey}";
				}
			}
		}

		$groupByClause = $this->buildGroupByClause($tableInfo['GROUP'] ?? null);

		return
			"select\n  " . $builder->GetSelect()
			. "\nfrom\n  " . $tableInfo['TABLE_NAME'] . ' AS ' . $tableInfo['TABLE_ALIAS']
			. ($limitSubQuery ? "\n  {$limitSubQuery}" : '')
			. ($additionalJoins ? "\n  " . $additionalJoins : '')
			. ($queryWhere ? "\nWHERE " . $queryWhere : '')
			. ($groupByClause ? "\nGROUP BY\n  " . $groupByClause : '')
			. (!empty($tableInfo['UNIONS']) && !$this->rlsEmpty
				? "\n" . $this->getUnionQuery($builder, $tableInfo, $reportWhere)
				: ''
			)
			. (empty($limitSubQuery) && !empty($limit) ? "\n {$limit}" : '')
			. "\n"
		;
	}

	private function registerRlsConditionFields(\CBIConnectorSqlBuilder $builder): void
	{
		foreach ($this->rlsCondition?->fieldCodes ?? [] as $fieldCode)
		{
			$builder->RegisterFilterField($fieldCode);
		}
	}

	/**
	 * Whether a string column without a declared collation has the collation of the database; when it has not,
	 * a case insensitive comparison goes through LOWER().
	 */
	protected function isRlsDatabaseCollationTrusted(): bool
	{
		return true;
	}

	/**
	 * @param \CBIConnectorSqlBuilder $builder Builder of the main branch, with its select.
	 * @param array $tableInfo Description of the table with its UNIONS.
	 * @param array|null $where Filter of the report, without the built-in filter of the main description.
	 *
	 * @return string
	 */
	private function getUnionQuery(\CBIConnectorSqlBuilder $builder, array $tableInfo, ?array $where): string
	{
		$unionQuery = '';
		$selectFieldNames = $builder->GetSelectFieldNames();
		$mainFields = array_merge((array)($tableInfo['FIELDS'] ?? []), (array)($tableInfo['FILTER_FIELDS'] ?? []));
		foreach ($tableInfo['UNIONS'] as $index => $union)
		{
			$formattedFields = [];
			$join = [];
			// UNION matches the columns by position, so a branch follows the order of the main select.
			foreach ($selectFieldNames as $unionFieldKey)
			{
				$unionField = $union['FIELDS'][$unionFieldKey] ?? null;
				if (is_array($unionField))
				{
					$formattedFields[] = $unionField['FIELD_NAME'] . ' AS ' . $unionFieldKey;
					foreach (self::getUnionFieldJoins($unionField) as $fieldJoin)
					{
						$join[$fieldJoin] = $fieldJoin;
					}
				}
			}

			$filterFieldCodes = [];
			$branchFilter = null;
			if ($where)
			{
				[$branchFilter, $filterFieldCodes] = $this->getUnionFilter($where, $mainFields, (array)$union['FIELDS']);
			}

			$branchRls = null;
			$rlsFieldCodes = [];
			if ($this->rlsCondition !== null)
			{
				// A branch the condition was not compiled for answers no rows rather than all of them.
				$branchCondition = $this->rlsCondition->unionBranches[$index] ?? null;
				$branchRls = $branchCondition?->sql ?? '1=0';
				$rlsFieldCodes = $branchCondition?->fieldCodes ?? [];
			}

			foreach ([...$filterFieldCodes, ...$rlsFieldCodes] as $fieldCode)
			{
				foreach (self::getUnionFieldJoins((array)($union['FIELDS'][$fieldCode] ?? [])) as $fieldJoin)
				{
					$join[$fieldJoin] = $fieldJoin;
				}
			}

			$branchWhere = self::joinRlsCondition($branchFilter, $branchRls);
			$whereClause = $branchWhere !== '' ? 'WHERE ' . $branchWhere . "\n" : '';

			$sqlFields = implode("\n  ,", $formattedFields);
			$unionQuery .= "UNION SELECT\n  " . $sqlFields
				. "\nfrom\n  " . $union['TABLE_NAME'] . ' AS ' . $union['TABLE_ALIAS']
				. "\n" . (!empty($join) ? implode("\n ", $join) : '')
				. "\n"
				. $whereClause
			;
		}

		return $unionQuery;
	}

	/**
	 * The filter of the report for a branch of the UNION: the same filter over the fields of the branch, the type
	 * of a field taken from the main description.
	 *
	 * @param array $where Filter of the report.
	 * @param array $mainFields Fields of the main description the filter can read.
	 * @param array $unionFields FIELDS of the branch.
	 *
	 * @return array{0: string, 1: list<string>} The SQL of the filter and the fields it reads. A branch without
	 * a field of the filter answers no rows: it cannot be filtered, and its rows are never sent unfiltered.
	 */
	private function getUnionFilter(array $where, array $mainFields, array $unionFields): array
	{
		$branchBuilder = new \CBIConnectorSqlBuilder();
		$connection = $this->getConnection();
		if ($connection)
		{
			$branchBuilder->setConnection($connection);
		}

		$fieldCodes = [];
		foreach (self::getWhereFieldCodes($branchBuilder, $where) as $fieldCode)
		{
			// The main branch skips a field it does not describe, and so does the branch.
			if (!is_array($mainFields[$fieldCode] ?? null))
			{
				continue;
			}

			if (!is_array($unionFields[$fieldCode] ?? null))
			{
				return ['1=0', []];
			}

			$fieldCodes[] = $fieldCode;
		}

		$branchBuilder->SetFields(self::getRlsUnionFields($mainFields, $unionFields, []));

		return [(string)$branchBuilder->GetQuery($where), $fieldCodes];
	}

	/**
	 * @return list<string> Fields a filter of CSQLWhere reads, at any depth.
	 */
	private static function getWhereFieldCodes(\CSQLWhere $builder, array $where): array
	{
		$fieldCodes = [];
		foreach ($where as $key => $value)
		{
			if ($key === 'LOGIC')
			{
				continue;
			}

			if (is_numeric($key))
			{
				if (is_array($value))
				{
					array_push($fieldCodes, ...self::getWhereFieldCodes($builder, $value));
				}

				continue;
			}

			$fieldCodes[] = mb_strtoupper((string)$builder->MakeOperation((string)$key)['FIELD']);
		}

		return array_values(array_unique($fieldCodes));
	}

	/**
	 * Joins a field of a UNION branch needs, in declaration order.
	 *
	 * A field declares them either as a single statement or as a list, the same two shapes
	 * CBIConnectorSqlBuilder::GetJoins() accepts on the main branch, and LEFT_JOIN wins over JOIN
	 * exactly as it does there. The caller keys the result by the statement itself, so a join shared
	 * by several selected fields is printed once.
	 *
	 * @param array $unionField Description of a field of a UNION branch.
	 *
	 * @return string[]
	 */
	private static function getUnionFieldJoins(array $unionField): array
	{
		$declaredJoins = $unionField['LEFT_JOIN'] ?? null;
		if (empty($declaredJoins))
		{
			$declaredJoins = $unionField['JOIN'] ?? null;
		}

		if (empty($declaredJoins))
		{
			return [];
		}

		$result = [];
		foreach ((array)$declaredJoins as $declaredJoin)
		{
			if (is_string($declaredJoin) && $declaredJoin !== '')
			{
				$result[] = $declaredJoin;
			}
		}

		return $result;
	}

	private function buildGroupByClause(?array $groupBy): string
	{
		if (empty($groupBy))
		{
			return '';
		}

		return implode("\n  ,", $groupBy);
	}
}
