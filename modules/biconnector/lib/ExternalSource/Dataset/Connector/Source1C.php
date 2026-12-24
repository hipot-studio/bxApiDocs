<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset\Connector;

use Bitrix\BIConnector\Access\Rls\RlsCondition;
use Bitrix\BIConnector\Access\Rls\RlsLinkCondition;
use Bitrix\BIConnector\DataSourceConnector\ConnectorDataResult;
use Bitrix\BIConnector\DataSourceConnector\ConnectorDto;
use Bitrix\BIConnector\DataSourceConnector\FieldCollection;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsApplyException;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsFieldSupport;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsLinkKeyReader;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsLogFilter;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsRowKeyFilter;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsScope;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsSqlCompiler;
use Bitrix\BIConnector\ExternalSource\DatasetManager;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\DataSourceConnector\Connector\Base;
use Bitrix\BIConnector\ExternalSource\Source;
use Bitrix\BIConnector\ExternalSource;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

final class Source1C extends Base
{
	protected const ANALYTIC_TAG_DATASET = '1C';

	private const OPERATOR_EQUALS = 'EQUALS';
	private const OPERATOR_IN_LIST = 'IN_LIST';

	/**
	 * Most bytes of the answer of 1C read for a link 1C does not filter itself: such an answer comes without
	 * the limit, so the transfer is cut here and not by the memory of PHP (the cloud allows 400 MB).
	 */
	private const LINK_ANSWER_LENGTH_MAX = 300 * 1024 * 1024;

	/**
	 * The condition on the rows of the last prepared answer leaves nothing to read, so that answer is printed
	 * by the service as an empty one instead of being passed through from the source.
	 */
	private bool $answerEmpty = false;

	/**
	 * Refusals already written to the journal in this request: query() prepares the answer once more.
	 *
	 * @var array<string, true>
	 */
	private array $loggedRefusals = [];

	private readonly RlsLinkKeyReader $linkKeyReader;

	/**
	 * Keys of the parent rows of the links of the last prepared answer, by the field of this table that holds them;
	 * null when no link applies.
	 *
	 * @var array<string, array<string, true>>|null
	 */
	private ?array $rlsLinkKeys = null;

	/**
	 * Fields of this table a link of the last prepared answer passes to 1C as a single value: 1C filters
	 * by a single value and not by a list.
	 *
	 * @var array<string, true>
	 */
	private array $rlsLinkSingleKeyFields = [];

	/**
	 * @param \Closure(int): Source\Source1C|null $sourceFactory Source of the connection by its id.
	 *     Resolved through the factory of the sources when not supplied.
	 * @param RlsLinkKeyReader|null $linkKeyReader Keys of the parent rows of a link; read on the portal by default.
	 */
	public function __construct(
		string $name,
		FieldCollection $fields,
		array $rawInfo,
		private readonly ?\Closure $sourceFactory = null,
		?RlsLinkKeyReader $linkKeyReader = null,
	)
	{
		parent::__construct($name, $fields, $rawInfo);
		$this->linkKeyReader = $linkKeyReader ?? new RlsLinkKeyReader();
	}

	/**
	 * @param array $parameters
	 * @param int $limit
	 * @param array $dateFormats
	 * @return \Generator
	 */
	public function query(
		array $parameters,
		int $limit,
		array $dateFormats = []
	): \Generator
	{
		$result = new Result();

		$data = $this->getData($parameters, $dateFormats);
		if (!$data->isSuccess())
		{
			$result->addErrors($data->getErrors());

			return $result;
		}

		$connectorData = $data->getConnectorData();
		$this->answerEmpty = (bool)$connectorData?->rlsEmpty;
		if ($this->answerEmpty)
		{
			// The source could read an empty list of values as no filter, so it is not asked at all.
			return $result;
		}

		$tableName = $this->getName();
		$dataset = ExternalDatasetTable::getList(['filter' => ['=NAME' => $tableName], 'limit' => 1])->fetchObject();
		$sourceId = $dataset->getSourceId();

		/* @var ExternalSource\Source\Source1C $source */
		$source = $this->sourceFactory !== null
			? ($this->sourceFactory)($sourceId ?? 0)
			: Source\Factory::getSource(ExternalSource\Type::Source1C, $sourceId ?? 0)
		;

		$filter = $connectorData?->filter ?? [];
		foreach ($connectorData?->rlsFilter ?? [] as $entry)
		{
			$filter[] = $entry;
		}

		$fieldCodeMap = $this->getFieldCodesMap($dataset->getId());
		$fields = $connectorData?->schema;
		$queryFields = [
			'select' => array_column($fields ?? [], 'NAME'),
			'columnNames' => $fieldCodeMap,
			'filter' => $filter,
			'limit' => $limit,
		];

		// 1C filters by a single value but answers a list of values unfiltered, so the rows of a link are also kept
		// on the portal: 1C answers them with the keys of the links, and the portal drops the foreign rows, cuts the
		// answer to the limit and the key columns that were not asked for. When a link of a field passes 1C a list,
		// 1C answers unbounded, since a limit there would cut the rows before the keys are checked, and the size of
		// the answer is capped instead.
		$linkKeys = $this->rlsLinkKeys;
		$dropKeyColumns = [];
		if ($linkKeys !== null)
		{
			foreach (array_keys($linkKeys) as $keyField)
			{
				$keyField = (string)$keyField;
				if (!in_array($keyField, $queryFields['select'], true))
				{
					$queryFields['select'][] = $keyField;
					$dropKeyColumns[$keyField] = true;
				}
			}
			if (array_diff_key($linkKeys, $this->rlsLinkSingleKeyFields) !== [])
			{
				unset($queryFields['limit']);
				$queryFields['bodyLengthMax'] = self::LINK_ANSWER_LENGTH_MAX;
			}
		}

		try
		{
			$source->initDatasetFields($dataset->getName());
			$body = $source->getData($dataset->getExternalCode(), $queryFields);
			if ($linkKeys !== null)
			{
				$body = self::keepLinkedRows($body, $linkKeys, $dropKeyColumns, $limit > 0 ? $limit : null);
			}

			yield $body;
		}
		catch (\Exception $e)
		{
			$result->addError(new Error($e->getMessage()));

			return $result;
		}

		return $result;
	}

	/**
	 * @param array $parameters
	 * @param array $dateFormats
	 *
	 * @return ConnectorDataResult
	 */
	public function getData(array $parameters, array $dateFormats = []): ConnectorDataResult
	{
		$result = new ConnectorDataResult();
		$this->rlsFilter = null;
		$this->rlsEmpty = false;
		$this->rlsLinkKeys = null;
		$this->rlsLinkSingleKeyFields = [];

		// Read before anything else: a table the rules cannot be applied to is not read at all.
		$scope = RlsScope::forTable($this->getName());
		if ($scope->isRefused())
		{
			return $this->refuseRows($result, (string)$scope->getReason(), $parameters, $dateFormats);
		}

		$tableInfo = $this->rawInfo;
		$tableFields = $tableInfo['FIELDS'] ?? [];

		$canBeFiltered = true;
		$filters = [];
		if (isset($parameters['dateRange']) && is_array($parameters['dateRange']))
		{
			$timeFilterColumn = $parameters['configParams']['timeFilterColumn'] ?? '';
			$filters = $this->applyDateFilter($filters, $parameters['dateRange'], $timeFilterColumn);
		}

		if (isset($parameters['dimensionsFilters']) && is_array($parameters['dimensionsFilters']))
		{
			$filters = $this->applyDimensionsFilters($filters, $canBeFiltered, $parameters['dimensionsFilters']);
		}

		// Kept apart from the filters of the client: those describe the request, and an unknown operator of the
		// client is skipped there, which must not skip the condition.
		if ($scope->isRestricted())
		{
			try
			{
				$this->applyOneCRlsScope($scope);
			}
			catch (RlsApplyException $exception)
			{
				return $this->refuseRows($result, $exception->getReason(), $parameters, $dateFormats);
			}
			catch (\Throwable)
			{
				return $this->refuseRows($result, RlsScope::REASON_COMPILE_FAILED, $parameters, $dateFormats);
			}
		}

		$selectedFields = [];
		if (isset($parameters['fields']) && is_array($parameters['fields']))
		{
			foreach ($parameters['fields'] as $field)
			{
				$fieldName = trim($field['name'], " \t\n\r");
				if ($fieldName && isset($tableFields[$fieldName]))
				{
					$selectedFields[$fieldName] = $tableFields[$fieldName];
				}
			}
			if (!$selectedFields)
			{
				$result->addError(new Error('EMPTY_SELECT_FIELDS_LIST'));

				return $result;
			}
		}
		else
		{
			$selectedFields = $tableFields;
		}

		$schemaFields = $this->getFields()->toArray();

		$schema = [];
		foreach (array_keys($selectedFields) as $fieldName)
		{
			foreach ($schemaFields as $fieldInfo)
			{
				if ($fieldName === $fieldInfo['ID'])
				{
					$schema[] = $fieldInfo;
				}
			}
		}

		$predicate = $scope->isRestricted() ? $scope->getConditions() : null;
		$dto = new ConnectorDto(
			$schema,
			'',
			[],
			$filters,
			true,
			[],
			rlsLogFilter: match (true)
			{
				$predicate === null => null,
				$this->rlsEmpty => [['LOGIC' => 'OR']],
				default => RlsLogFilter::forOneCFilter($predicate),
			},
			rlsFilter: $this->rlsFilter,
			rlsEmpty: $this->rlsEmpty,
		);

		$result->setConnectorData($dto);

		return $result;
	}

	/**
	 * applyDateFilter
	 *
	 * @param array $sqlWhere Modified where.
	 * @param array $dateRange Filters from input.
	 * @param string $timeFilterColumn Column from input.
	 * @param bool &$canBeFiltered Cleared when a period was asked for and could not be applied.
	 *
	 * @return array
	 */
	protected function applyDateFilter(
		array $sqlWhere,
		array $dateRange,
		string $timeFilterColumn = '',
		bool &$canBeFiltered = true
	): array
	{
		$tableFields = $this->rawInfo['FIELDS'] ?? [];

		$filterColumnName = false;
		if (
			$timeFilterColumn
			&& array_key_exists($timeFilterColumn, $tableFields)
			&& in_array($tableFields[$timeFilterColumn]['FIELD_TYPE'], ['date', 'datetime'], true)
		)
		{
			$filterColumnName = $timeFilterColumn;
		}
		else
		{
			foreach ($tableFields as $fieldName => $fieldInfo)
			{
				if (in_array($fieldInfo['FIELD_TYPE'], ['date', 'datetime'], true))
				{
					$filterColumnName = $fieldName;
					break;
				}
			}
		}

		if (!$filterColumnName)
		{
			// A period that was asked for and cannot be applied must not be reported as applied: this
			// dataset has no date column to apply it to, and the caller has to know that the answer is
			// wider than the request.
			if (isset($dateRange['startDate']) || isset($dateRange['endDate']))
			{
				$canBeFiltered = false;
			}

			return $sqlWhere;
		}

		if (isset($dateRange['startDate']))
		{
			$sqlWhere[] = [
				'COLUMN' => $filterColumnName,
				'OPERATOR' => 'DATE_GREATER_THAN_OR_EQUAL',
				'VALUE' => (new DateTime($dateRange['startDate'], 'Y-m-d'))->format("Y-m-d\TH:i:s"),
			];
		}

		if (isset($dateRange['endDate']))
		{
			$endDate = (new DateTime($dateRange['endDate'], 'Y-m-d'));
			$endDate->add('+23 hours +59 minutes +59 seconds');
			if ($endDate > new DateTime('31.12.3999'))
			{
				// 1c doesn't allow years after 3999 in filters
				$endDate = new DateTime('31.12.3999 23:59:59');
			}
			$sqlWhere[] = [
				'COLUMN' => $filterColumnName,
				'OPERATOR' => 'DATE_LESS_THAN_OR_EQUAL',
				'VALUE' => $endDate->format("Y-m-d\TH:i:s"),
			];
		}

		return $sqlWhere;
	}

	/**
	 * applyDimensionsFilters
	 *
	 * @param array $sqlWhere Modified where.
	 * @param bool &$canBeFiltered Return flag. Not used here.
	 * @param array $dimensionsFilters Filters from input.
	 *
	 * @return array
	 */
	protected function applyDimensionsFilters($sqlWhere, &$canBeFiltered, $dimensionsFilters): array
	{
		$tableFields = $this->rawInfo['FIELDS'] ?? [];

		foreach ($dimensionsFilters as $topFilter)
		{
			foreach ($topFilter as $subFilter)
			{
				if ($subFilter['fieldName'] && isset($tableFields[$subFilter['fieldName']]))
				{
					$negate = $subFilter['type'] === 'EXCLUDE';
					switch ($subFilter['operator'])
					{
						case 'EQUALS':
							$sqlWhere[] = [
								'COLUMN' => $subFilter['fieldName'],
								'OPERATOR' => $negate ? "NOT_{$subFilter['operator']}" : $subFilter['operator'],
								'VALUE' => $subFilter['values'][0],
							];
							break;
						case 'IN_LIST':
						case 'BETWEEN':
						case 'NUMERIC_GREATER_THAN':
						case 'NUMERIC_GREATER_THAN_OR_EQUAL':
						case 'NUMERIC_LESS_THAN':
						case 'NUMERIC_LESS_THAN_OR_EQUAL':
							$sqlWhere[] = [
								'COLUMN' => $subFilter['fieldName'],
								'OPERATOR' => $negate ? "NOT_{$subFilter['operator']}" : $subFilter['operator'],
								'VALUE' => $subFilter['values'],
							];
							break;
						case 'IS_NULL':
							$sqlWhere[] = [
								'COLUMN' => $subFilter['fieldName'],
								'OPERATOR' => $negate ? "NOT_{$subFilter['operator']}" : $subFilter['operator'],
								'VALUE' => null,
							];
							break;
					}
				}
			}
		}

		return $sqlWhere;
	}

	public function getFormattedData(array $parameters, array $dateFormats = []): array
	{
		$data = parent::getFormattedData($parameters, $dateFormats);
		$this->answerEmpty = !empty($data['rlsEmpty']);

		return $data;
	}

	public function beginRequest(): void
	{
		parent::beginRequest();
		$this->answerEmpty = false;
		$this->loggedRefusals = [];
	}

	/**
	 * @return bool
	 */
	public function isFulfilledOutput(): bool
	{
		return !$this->answerEmpty;
	}

	/**
	 * @return bool
	 */
	protected function isNeedApplyTimezoneOffset(): bool
	{
		return false;
	}

	/**
	 * The condition on the rows as entries of the filter of 1C, joined by AND with each other and with the
	 * filters of the client: 1C has no OR, so only a single conjunction of plain value lists is expressible.
	 * A link of a role becomes the list of the keys of the parent rows, read on the portal.
	 *
	 * @throws RlsApplyException
	 */
	private function applyOneCRlsScope(RlsScope $scope): void
	{
		$predicate = $scope->getConditions();
		if ($predicate === null)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		$conjunctions = $predicate->getConjunctions();
		if (!$predicate->isFlat() || count($conjunctions) > 1)
		{
			throw new RlsApplyException(RlsScope::REASON_ONE_C_UNEXPRESSIBLE);
		}

		$fields = $this->rawInfo['FIELDS'] ?? [];
		$entries = [];
		$isFalse = $conjunctions === [];
		foreach ($conjunctions[0] ?? [] as $atom)
		{
			if ($atom instanceof RlsLinkCondition)
			{
				$entry = $this->buildOneCLinkEntry($atom, $fields);
				if ($entry === null)
				{
					$isFalse = true;
				}
				else
				{
					$entries[] = $entry;
				}

				continue;
			}

			if ($atom->op !== RlsCondition::OP_IN)
			{
				throw new RlsApplyException(RlsScope::REASON_ONE_C_UNEXPRESSIBLE);
			}

			RlsSqlCompiler::matchField($atom, $fields);
			if ($atom->isFalse())
			{
				$isFalse = true;

				continue;
			}

			// 1C answers a list of values unfiltered; a rule of more values may be kept from before the single value
			// was enforced on saving.
			if ($atom->compareMode !== RlsCondition::MODE_VALUE || count($atom->values) > 1)
			{
				throw new RlsApplyException(RlsScope::REASON_ONE_C_UNEXPRESSIBLE);
			}

			$entries[] = self::buildOneCEntry(
				$atom->getApplyFieldCode(),
				self::formatOneCRlsValues($atom->fieldType, $atom->values),
			);
		}

		// Links of two roles on the same field leave only the keys common to both.
		if (in_array([], $this->rlsLinkKeys ?? [], true))
		{
			$isFalse = true;
		}

		if ($isFalse || $entries === [])
		{
			$this->rlsEmpty = true;

			return;
		}

		$this->rlsFilter = $entries;
	}

	/**
	 * The entry of the keys of the parent rows a link lets through, null when no parent row passes.
	 *
	 * @throws RlsApplyException
	 */
	private function buildOneCLinkEntry(RlsLinkCondition $link, array $fields): ?array
	{
		$field = $fields[$link->fieldCode] ?? null;
		if (!is_array($field) || !RlsFieldSupport::isLinkKey($field, $this->rawInfo['GROUP'] ?? []))
		{
			throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
		}

		if ($link->parent->isFalse())
		{
			return null;
		}

		$this->linkKeyReader->setQueryLimits($this->sqlTimeLimitSeconds, $this->abortCheck);
		$keys = $this->linkKeyReader->read($link);
		$keySet = array_fill_keys($keys, true);
		if (isset($this->rlsLinkKeys[$link->fieldCode]))
		{
			$keySet = array_intersect_key($this->rlsLinkKeys[$link->fieldCode], $keySet);
		}
		$this->rlsLinkKeys[$link->fieldCode] = $keySet;
		if ($keys === [])
		{
			return null;
		}

		if (count($keys) === 1)
		{
			$this->rlsLinkSingleKeyFields[$link->fieldCode] = true;
		}

		return self::buildOneCEntry(
			$link->fieldCode,
			self::formatOneCRlsValues(RlsFieldSupport::getType($field), $keys),
		);
	}

	/**
	 * Keeps the rows of the answer of 1C whose keys of every link are among the keys of the parent rows.
	 *
	 * @param array<string, array<string, true>> $linkKeys Keys of the parent rows by the field of this table.
	 * @param array<string, true> $dropKeyColumns Key columns not asked for, cut out of the answer.
	 *
	 * @throws RlsApplyException When the answer is not an array with a header holding the key columns.
	 */
	private static function keepLinkedRows(string $body, array $linkKeys, array $dropKeyColumns, ?int $limit): string
	{
		$keyFields = array_map('strval', array_keys($linkKeys));
		$lastField = end($keyFields);
		foreach ($keyFields as $keyField)
		{
			$body = RlsRowKeyFilter::filter(
				$body,
				[$keyField],
				$linkKeys[$keyField],
				$keyField === $lastField ? $limit : null,
				isset($dropKeyColumns[$keyField]),
			);
		}

		return $body;
	}

	/**
	 * @param non-empty-list<string> $values
	 */
	private static function buildOneCEntry(string $column, array $values): array
	{
		$isSingle = count($values) === 1;

		return [
			'COLUMN' => $column,
			'OPERATOR' => $isSingle ? self::OPERATOR_EQUALS : self::OPERATOR_IN_LIST,
			'VALUE' => $isSingle ? $values[0] : $values,
		];
	}

	/**
	 * Dates go to 1C in the format of the date filters of the connector, the rest as canonical values.
	 *
	 * @param list<string> $canonValues
	 *
	 * @return list<string>
	 *
	 * @throws RlsApplyException
	 */
	private static function formatOneCRlsValues(string $fieldType, array $canonValues): array
	{
		$canonFormat = match ($fieldType)
		{
			'date' => 'Y-m-d',
			'datetime' => 'Y-m-d H:i:s',
			default => null,
		};
		if ($canonFormat === null)
		{
			return $canonValues;
		}

		$values = [];
		foreach ($canonValues as $value)
		{
			$date = \DateTimeImmutable::createFromFormat('!' . $canonFormat, $value);
			if ($date === false || $date->format($canonFormat) !== $value)
			{
				throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
			}

			$values[] = $date->format('Y-m-d\TH:i:s');
		}

		return $values;
	}

	/**
	 * Refuses the reading of the table; the reason is journaled once for the same request.
	 */
	private function refuseRows(
		ConnectorDataResult $result,
		string $reason,
		array $parameters,
		array $dateFormats,
	): ConnectorDataResult
	{
		$this->rlsFilter = null;
		$this->rlsEmpty = false;
		$this->rlsLinkKeys = null;
		$this->rlsLinkSingleKeyFields = [];

		$logKey = md5(serialize([$parameters, $dateFormats, $reason]));
		if (!isset($this->loggedRefusals[$logKey]))
		{
			$this->loggedRefusals[$logKey] = true;
			RlsScope::refuse($this->getName(), $reason);
		}

		$result->addError(new Error(RlsScope::ERROR_CODE));

		return $result;
	}

	/**
	 * @param int $datasetId
	 *
	 * @return array Map of codes: internal column name -> 1C column name
	 */
	private function getFieldCodesMap(int $datasetId): array
	{
		$result = [];

		$datasetFieldCollection = DatasetManager::getDatasetFieldsById($datasetId)->getAll();
		foreach ($datasetFieldCollection as $field)
		{
			$result[$field->getName()] = $field->getExternalCode();
		}

		return $result;
	}
}
