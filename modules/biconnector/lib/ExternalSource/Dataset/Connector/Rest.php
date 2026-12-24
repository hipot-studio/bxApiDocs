<?php

namespace Bitrix\BIConnector\ExternalSource\Dataset\Connector;

use Bitrix\BIConnector\Access\Rls\RlsConditionCollection;
use Bitrix\BIConnector\Access\Rls\RlsFingerprint;
use Bitrix\BIConnector\Access\Rls\RlsLinkCondition;
use Bitrix\BIConnector\Configuration\DataTimezone;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\DataSourceConnector\Aggregation;
use Bitrix\BIConnector\DataSourceConnector\FieldCollection;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsApplyException;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsFieldSupport;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsLinkKeyReader;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsRowKeyFilter;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsScope;
use Bitrix\BIConnector\DataSourceConnector\Rls\RlsSqlCompiler;
use Bitrix\BIConnector\ExternalSource\Dataset\Capabilities\RestCapabilitiesProvider;
use Bitrix\BIConnector\ExternalSource\DatasetManager;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDataset;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceRestConnector;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceRestTable;
use Bitrix\BIConnector\DataSourceConnector\Connector\Base;
use Bitrix\BIConnector\ExternalSource\Source;
use Bitrix\BIConnector\ExternalSource;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class Rest extends Base
{
	protected const ANALYTIC_TAG_DATASET = 'REST';

	/**
	 * The dataset, the connector and the field map are looked up once and kept: the capabilities are
	 * asked for both when the description is published and on every data response.
	 */
	private bool $datasetLoaded = false;
	private bool $connectorLoaded = false;
	private ?ExternalDataset $dataset = null;
	private ?ExternalSourceRestConnector $connector = null;
	private ?int $sourceId = null;

	/** @var array<string, string>|null EXTERNAL_CODE => NAME of the same table. */
	private ?array $mapFields = null;

	/**
	 * Memoized capabilities answer: the delegation predicate and the common part of the aggregated
	 * branch both ask for it while one answer is being prepared, and every ask resolves the connection
	 * row anew. The block is immutable, so handing out the first one is the whole fix.
	 */
	private ?Aggregation\Capabilities $aggregationCapabilities = null;

	/**
	 * The condition on the rows of the last prepared answer leaves nothing to read, so that answer is printed
	 * by the service as an empty one instead of being passed through from the source.
	 */
	private bool $answerEmpty = false;

	/**
	 * Keys of the parent rows the key of the link of a row of the answer has to be among, null when no link
	 * applies. The application never receives them: the portal drops the rows of its answer.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $rlsLinkKeys = null;

	/** Field of this table that points to the parent row, set together with $rlsLinkKeys. */
	private ?string $rlsLinkKeyField = null;

	/**
	 * @param RestCapabilitiesProvider|null $capabilitiesProvider Source of the capabilities declaration.
	 *     Resolved from the connector row when not supplied.
	 * @param Source\Rest|null $transport Transport of the channel. Resolved from the connection behind
	 *     the dataset when not supplied.
	 * @param RlsLinkKeyReader|null $linkKeyReader Reader of the keys of a parent table of a link.
	 */
	public function __construct(
		string $name,
		FieldCollection $fields,
		array $rawInfo,
		private readonly ?RestCapabilitiesProvider $capabilitiesProvider = null,
		private readonly ?Source\Rest $transport = null,
		private readonly ?RlsLinkKeyReader $linkKeyReader = null,
	)
	{
		parent::__construct($name, $fields, $rawInfo);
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

		// The prepared answer and not getData(): it is memoized by the very arguments this method
		// receives and is already computed by the time the body is asked for, so the body is bound to
		// the description the confirming headers were issued from instead of to a second snapshot of it.
		$data = $this->getFormattedData($parameters, $dateFormats);
		if (isset($data['error']))
		{
			$result->addError(new Error((string)$data['error']));

			return $result;
		}

		// Nothing is left to read under the condition on the rows: the source is not asked at all, since it
		// could read an empty filter as no filter.
		if (!empty($data['rlsEmpty']))
		{
			return $result;
		}

		$this->loadDataset();
		$tableCode = (string)($this->dataset?->getExternalCode() ?? '');

		$schema = $data['schema'] ?? [];
		$filter = $data['where'] ?? [];
		if (isset($data['rlsFilter']))
		{
			$filter[] = $data['rlsFilter'];
		}
		$isAggregated = $data['aggregationApplied'] ?? false;
		$select = array_column($schema, 'NAME');

		// A link is applied to the rows of the answer, so the application answers them unbounded and with the
		// key of the link; the portal drops the foreign rows, cuts the answer to the limit and the key column
		// that was not asked for.
		$linkKeyField = null;
		$dropLinkKeyColumn = false;
		if ($this->rlsLinkKeys !== null && !$isAggregated)
		{
			$linkKeyField = $this->getFieldName((string)$this->rlsLinkKeyField);
			if (!in_array($linkKeyField, $select, true))
			{
				$select[] = $linkKeyField;
				$dropLinkKeyColumn = true;
			}
		}

		// The aggregated request sends no select: the schema of that answer holds protocol aliases and no
		// field names. The filter is the very one of the row path - an aggregate computed over other rows
		// than the row path would have returned is a wrong number, and the confirming header would not
		// notice it. Neither `limit` nor `timezone` travels: groups are truncated by
		// `aggregation.groupLimit` alone, and dates are truncated over the values as they are.
		//
		// `mapFields` is the exception: the transport puts it in the envelope of both paths, and this
		// instance resolves it once, so the map is handed over instead of being asked of the catalog of
		// fields a second time.
		$queryFields = $isAggregated
			? [
				'filter' => $filter,
				'aggregation' => $parameters['aggregation'] ?? [],
				'mapFields' => $this->getMapFields($tableCode),
			]
			: [
				'select' => $select,
				'filter' => $filter,
				'limit' => $limit,
				'timezone' => DataTimezone::getTimezone(),
				'mapFields' => $this->getMapFields($tableCode),
			]
		;
		if ($linkKeyField !== null)
		{
			unset($queryFields['limit']);
		}

		try
		{
			/* @var ExternalSource\Source\Rest $source */
			$source = $this->transport
				?? Source\Factory::getSource(ExternalSource\Type::Rest, $this->sourceId ?? 0)
			;
			if (!$isAggregated)
			{
				$body = $source->getData($tableCode, $queryFields);
				if ($linkKeyField !== null)
				{
					$body = RlsRowKeyFilter::filter(
						$body,
						$this->getKeyColumns($linkKeyField, $tableCode),
						$this->rlsLinkKeys,
						$limit > 0 ? $limit : null,
						$dropLinkKeyColumn,
					);
				}

				yield $body;

				return $result;
			}

			$body = $source->getAggregatedData($tableCode, $queryFields);

			// Nothing is emitted until the gate has accepted the answer whole (ALG-02). The response
			// columns are the aliases of the block, and the prepared answer already holds them in wire
			// order - AVG expanded into its pair included.
			$gate = new Aggregation\ResponseHeaderGate(array_column($schema, 'ID'));
			$rows = $gate->verify($body);

			$result->setData([
				// The body is printed as it came, so the print path counts no rows and the count of the
				// gate is the only one there is.
				'count' => $rows,
				'aggregationApplied' => true,
			]);

			yield $body;
		}
		catch (\Throwable $e)
		{
			// \Throwable and not \Exception: an \Error raised while the body is being obtained would
			// otherwise leave the generator with neither a body nor a reported failure.
			$result->addError(new Error($e->getMessage()));
		}

		return $result;
	}

	/**
	 * Aggregation capabilities of a dataset served by an external REST application.
	 *
	 * Delegation is conditional: both options are on, the connector publishes both new addresses, and
	 * the application declares capabilities the portal is able to check itself (ALG-01). Any unmet
	 * condition answers the unsupported block, which leaves the row path exactly as it was.
	 */
	public function getAggregationCapabilities(): Aggregation\Capabilities
	{
		if ($this->aggregationCapabilities !== null)
		{
			return $this->aggregationCapabilities;
		}

		if (!Feature::isRestAggregationPushdownEnabled())
		{
			return $this->aggregationCapabilities = Aggregation\Capabilities::unsupported();
		}

		try
		{
			return $this->aggregationCapabilities = $this->buildDeclaredCapabilities();
		}
		catch (\Throwable)
		{
			// The block is an extra on the path of every data response, so nothing here - a catalog that
			// does not answer included - has the right to break the row path.
			return $this->aggregationCapabilities = Aggregation\Capabilities::unsupported();
		}
	}

	/**
	 * External datasets are identified by their source, so the same table name backed by a different
	 * connection yields a different scope and, through it, a different capabilities fingerprint.
	 */
	protected function getAggregationScopeId(): string
	{
		$this->loadDataset();

		return $this->sourceId === null
			? ''
			: Aggregation\ScopeId::forExternalSource($this->sourceId)
		;
	}

	/**
	 * Delegation is decided by the capabilities answer alone (TPL-01).
	 *
	 * That answer already folds every condition of the channel - both options, both published addresses,
	 * a declaration the portal is able to check - and reports the unsupported block on any failure of its
	 * own, so a second list of conditions here could only drift away from it.
	 */
	protected function canDelegateAggregation(): bool
	{
		// The source is not asked when the condition on the rows leaves nothing, and an aggregate without groups
		// cannot be made up on the portal, so the consumer counts it over the empty rows.
		if ($this->rlsEmpty)
		{
			return false;
		}

		// The application would aggregate the rows before the portal drops those of foreign parents.
		if ($this->rlsLinkKeys !== null)
		{
			return false;
		}

		return $this->getAggregationCapabilities()->supported;
	}

	/**
	 * The record of the query on this channel is the canonical form of the block itself (TPL-01).
	 *
	 * The application is the executor here, so there is nothing to compile: the pre-aggregation predicate
	 * reaches it the way the row path sends it - as a filter and not as compiled SQL - and this transport
	 * has no joins at all. Both compiled arguments are therefore unused.
	 *
	 * On the wire the block travels as an object inside the envelope of API-02, so this string stays a
	 * record of the request and never becomes the transport unit.
	 */
	protected function buildAggregatedQuery(
		Aggregation\Request $request,
		Aggregation\DatasetSchema $schema,
		string $whereClause,
		string $joins,
	): string
	{
		return Aggregation\CanonicalJson::encode($request->getRawBlock());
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
		$this->rlsLinkKeys = null;
		$this->rlsLinkKeyField = null;
	}

	/**
	 * @return bool
	 */
	public function isFulfilledOutput(): bool
	{
		return !$this->answerEmpty;
	}

	/**
	 * The condition on the rows travels to the application as one more group of its filter; the keys of the
	 * parent of a link stay on the portal and filter the rows of the answer (ALG-2).
	 *
	 * @throws RlsApplyException
	 */
	protected function applyRlsScope(RlsScope $scope, \CBIConnectorSqlBuilder $builder): void
	{
		$this->rlsLinkKeys = null;
		$this->rlsLinkKeyField = null;

		$predicate = $scope->getConditions();
		if ($predicate === null)
		{
			throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
		}

		$fields = $this->rawInfo['FIELDS'] ?? [];
		$groupKeys = $this->rawInfo['GROUP'] ?? [];

		$cells = [];
		foreach ($predicate->getConjunctions() as $conjunction)
		{
			$cell = [];
			$link = null;
			$isFalse = false;
			foreach ($conjunction as $atom)
			{
				if ($atom instanceof RlsLinkCondition)
				{
					// A table has one link, so a conjunction holds one link condition at most.
					if ($link !== null)
					{
						throw new RlsApplyException(RlsScope::REASON_COMPILE_FAILED);
					}

					$link = $atom;
					$isFalse = $isFalse || $atom->parent->isFalse();

					continue;
				}

				RlsSqlCompiler::matchField($atom, $fields, $groupKeys);
				if ($atom->isFalse())
				{
					$isFalse = true;

					continue;
				}

				$key = '=' . $atom->getApplyFieldCode();
				if (array_key_exists($key, $cell))
				{
					$cell[] = [$key => $atom->values];
				}
				else
				{
					$cell[$key] = $atom->values;
				}
			}

			if ($isFalse || ($cell === [] && $link === null))
			{
				continue;
			}

			$cells[] = ['own' => $cell, 'link' => $link];
		}

		if ($cells === [])
		{
			$this->rlsEmpty = true;

			return;
		}

		$links = array_filter(array_column($cells, 'link'));
		if ($links !== [])
		{
			$keys = $this->readLinkKeys($cells, $fields, $groupKeys);
			if ($keys === [])
			{
				$this->rlsEmpty = true;

				return;
			}

			$this->rlsLinkKeys = $keys;
			$this->rlsLinkKeyField = reset($links)->fieldCode;
		}

		$ownCells = array_column($cells, 'own');

		// A cell without own atoms lets every row of the application through, and an empty group of the filter
		// may mean either everything or nothing to the application, so the filter gets no group at all.
		if (in_array([], $ownCells, true))
		{
			return;
		}

		$this->rlsFilter = array_merge(['LOGIC' => 'OR'], $ownCells);
	}

	/**
	 * The keys of the parent a row of the answer has to be among (ALG-2): of the one list when every cell has
	 * the same link or only links, otherwise of the intersection of the lists of the cells with a link.
	 *
	 * @param non-empty-list<array{own: array, link: ?RlsLinkCondition}> $cells
	 *
	 * @return array<string, true>
	 *
	 * @throws RlsApplyException
	 */
	private function readLinkKeys(array $cells, array $fields, array $groupKeys): array
	{
		$links = [];
		$isEveryCellLinked = true;
		$isEveryCellLinkOnly = true;
		foreach ($cells as $cell)
		{
			$link = $cell['link'];
			$isEveryCellLinked = $isEveryCellLinked && $link !== null;
			$isEveryCellLinkOnly = $isEveryCellLinkOnly && $link !== null && $cell['own'] === [];
			if ($link === null)
			{
				continue;
			}

			$field = $fields[$link->fieldCode] ?? null;
			if (!is_array($field) || !RlsFieldSupport::isLinkKey($field, $groupKeys))
			{
				throw new RlsApplyException(RlsScope::REASON_FIELD_MISMATCH);
			}

			$links[RlsFingerprint::buildCanon(new RlsConditionCollection([[$link]]))] = $link;
		}

		$links = array_values($links);
		$reader = $this->linkKeyReader ?? new RlsLinkKeyReader();
		$reader->setQueryLimits($this->sqlTimeLimitSeconds, $this->abortCheck);

		$merged = null;
		if ($isEveryCellLinked && count($links) === 1)
		{
			$merged = $links[0];
		}
		elseif ($isEveryCellLinkOnly)
		{
			$merged = RlsLinkCondition::merge($links);
		}

		if ($merged !== null)
		{
			return array_fill_keys($reader->read($merged), true);
		}

		// Narrowed: a row the filter of the application passed passes the own atoms of some cell, and its key is
		// among the keys of every cell with a link, so it is a row of that cell. Rows may be lost, none is added.
		$keys = null;
		foreach ($links as $link)
		{
			$linkKeys = array_fill_keys($reader->read($link), true);
			$keys = $keys === null ? $linkKeys : array_intersect_key($keys, $linkKeys);
			if ($keys === [])
			{
				break;
			}
		}

		return $keys ?? [];
	}

	/**
	 * @return bool
	 */
	protected function isNeedApplyTimezoneOffset(): bool
	{
		return false;
	}

	/**
	 * The name the application knows a field of this table by, as the select of the row path carries it.
	 */
	private function getFieldName(string $fieldCode): string
	{
		foreach ($this->getFields()->toArray() as $fieldInfo)
		{
			if ($fieldInfo['ID'] === $fieldCode)
			{
				return (string)$fieldInfo['NAME'];
			}
		}

		return $fieldCode;
	}

	private function buildDeclaredCapabilities(): Aggregation\Capabilities
	{
		$this->loadDataset();

		$connector = $this->getConnector();
		$urlCapabilities = (string)($connector?->getUrlCapabilities() ?? '');
		$urlAggregatedData = (string)($connector?->getUrlAggregatedData() ?? '');
		if ($urlCapabilities === '' || $urlAggregatedData === '')
		{
			// An address left empty means the same as an address never published: an application that
			// cannot serve both endpoints of the channel keeps the row path.
			return Aggregation\Capabilities::unsupported();
		}

		$tableCode = (string)($this->dataset?->getExternalCode() ?? '');
		if ($tableCode === '')
		{
			return Aggregation\Capabilities::unsupported();
		}

		$provider = $this->capabilitiesProvider
			?? RestCapabilitiesProvider::createForConnection($this->sourceId ?? 0, $urlCapabilities)
		;

		return Aggregation\Capabilities::fromDeclaration(
			$provider->getDeclaration($tableCode),
			$this->getDatasetSchema(),
			$this->getMapFields($tableCode),
			$this->getAggregationScopeId(),
		);
	}

	private function loadDataset(): void
	{
		if ($this->datasetLoaded)
		{
			return;
		}

		$this->datasetLoaded = true;

		$dataset = ExternalDatasetTable::getList([
			'filter' => [
				'=NAME' => $this->getName(),
				'=TYPE' => ExternalSource\Type::Rest->value,
			],
			'limit' => 1,
		])
			->fetchObject()
		;
		if (!$dataset)
		{
			return;
		}

		$this->dataset = $dataset;
		$this->sourceId = $dataset->getSourceId();
	}

	/**
	 * The connector is read apart from the dataset: the row path needs the dataset alone, while the
	 * addresses of the channel are asked for only where delegation is decided.
	 */
	private function getConnector(): ?ExternalSourceRestConnector
	{
		if ($this->connectorLoaded)
		{
			return $this->connector;
		}

		$this->connectorLoaded = true;
		$this->loadDataset();
		if ($this->sourceId === null)
		{
			return null;
		}

		$binding = ExternalSourceRestTable::getList([
			'select' => ['CONNECTOR.URL_CAPABILITIES', 'CONNECTOR.URL_AGGREGATED_DATA'],
			'filter' => ['=SOURCE_ID' => $this->sourceId],
			'limit' => 1,
		])
			->fetchObject()
		;

		return $this->connector = $binding?->getConnector();
	}

	/**
	 * The names the application may give the column of the key of the link under in its header: the name of the field
	 * in BI it is asked for, and the code of the field in the application the map of fields bridges the name to.
	 *
	 * @return list<string>
	 */
	private function getKeyColumns(string $fieldName, string $tableCode): array
	{
		$columns = [$fieldName];
		foreach ($this->getMapFields($tableCode) as $externalCode => $name)
		{
			if ($name === $fieldName && (string)$externalCode !== $fieldName)
			{
				$columns[] = (string)$externalCode;
			}
		}

		return $columns;
	}

	/**
	 * The map of the fields of this dataset: the code of the table may be shared by other datasets, whose fields would
	 * otherwise overwrite these ones.
	 *
	 * @param string $tableCode External table code, the same one the data address receives; the map is built by it
	 *     only when the dataset is not found.
	 *
	 * @return array<string, string> EXTERNAL_CODE => NAME.
	 */
	private function getMapFields(string $tableCode): array
	{
		if ($this->mapFields === null)
		{
			$this->loadDataset();
			$datasetId = (int)$this->dataset?->getId();
			$this->mapFields = $datasetId > 0
				? DatasetManager::getMapFieldsByDatasetId($datasetId)
				: DatasetManager::getMapFieldsByTableName($tableCode)
			;
		}

		return $this->mapFields;
	}
}
