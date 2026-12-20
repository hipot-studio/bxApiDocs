<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main;
use Bitrix\Main\Web\Uri;
use Bitrix\Superset\Internal\Api;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\RequestResult;
use Bitrix\Superset\Internal\Dto;
use Bitrix\Superset\Internal\Support\AbstractSupersetContext;
use Bitrix\Superset\Internal\Support\InstanceUnavailableStatus;
use Bitrix\Superset\Internal\Support\RequestRejection;
use Bitrix\Superset\Internal\Support\SqlReadOnlyClassifier;
use Bitrix\Superset\Internal\Services\ImportExport\ArchiveRepacker;
use Bitrix\Superset\Internal\Services\ImportExport\EntitiesImporter;

final class DatasetService extends AbstractSupersetContext
{
	private const MAX_SOURCE_NAME_LENGTH = 250;

	private const SUPERSET_USER_ID = 1;
	private const SCHEMA = 'bitrix24';

	private const TYPE_MAP = [
		'INT' => 'BIGINT',
		'STRING' => 'VARCHAR',
		'DOUBLE' => 'DOUBLE',
		'DATE' => 'DATE',
		'DATETIME' => 'DATETIME',
	];

	/**
	 * @param string|null $actAsLogin Superset login the list is built for (act-as); null — the service account.
	 */
	public function list(
		array $ids = [],
		array $neqIds = [],
		?int $page = null,
		?int $pageSize = null,
		?string $actAsLogin = null,
	): Main\Result
	{
		if ($actAsLogin === '')
		{
			return $this->createInvalidActAsLoginResult();
		}

		$filter = [];
		if (!empty($ids))
		{
			$filter[] = [
				'col' => 'id',
				'opr' => 'in',
				'value' => [$ids],
			];
		}
		elseif (!empty($neqIds))
		{
			foreach ($neqIds as $neqId)
			{
				$filter[] = [
					'col' => 'id',
					'opr' => 'neq',
					'value' => (int)$neqId,
				];
			}
		}

		$datasetApi = $this->getDatasetApi($actAsLogin);

		// Bounded mode: a single Superset page plus the total `count`, so the
		// request cost does not grow with the number of datasets on the instance.
		// Mirrors ChartService::list(). Without $pageSize the full list is walked
		// (kept for the by-ids / idempotency callers that expect a flat list).
		if ($pageSize !== null)
		{
			$requestResult = $datasetApi->getDatasetsList($filter, $page, $pageSize);
			if ($requestResult->getHttpStatus() !== HttpStatus::OK)
			{
				return $this->createRequestErrorResult($requestResult, 'Getting dataset list');
			}
			$notApplied = $this->checkActAsApplied($requestResult, $actAsLogin);
			if ($notApplied !== null)
			{
				return $notApplied;
			}

			$datasets = $this->decode($requestResult->getAnswer());
			if (!is_array($datasets))
			{
				return $this->createErrorResult('Invalid dataset list response');
			}

			$preparedDataset = [];
			foreach (($datasets['result'] ?? []) as $dataset)
			{
				if (is_array($dataset))
				{
					$preparedDataset[] = $this->prepareResultDataset($dataset);
				}
			}

			$result = new Main\Result();
			$result->setData([
				'datasets' => $this->mapUsersToClientIds($preparedDataset),
				'count' => (int)($datasets['count'] ?? count($preparedDataset)),
			]);

			return $result;
		}

		return $this->fetchAll($filter, $actAsLogin);
	}

	/**
	 * Lists every physical (non-virtual) dataset of the instance.
	 *
	 * The `dataset_is_null_or_empty` filter on the `sql` column is Superset's server-side way to keep
	 * only physical tables (virtual datasets always carry a non-empty SQL). Filtering on the instance
	 * avoids transferring virtual datasets we would drop anyway.
	 */
	public function listPhysical(): Main\Result
	{
		$filter = [
			[
				'col' => 'sql',
				'opr' => 'dataset_is_null_or_empty',
				'value' => true,
			],
		];

		return $this->fetchAll($filter);
	}

	/**
	 * Walks the whole filtered list page by page and returns it flat.
	 *
	 * The unbounded mode of {@see self::list()}: the callers that need every dataset at once — the
	 * by-ids reads, the idempotency check and the physical-dataset sweep — share it instead of each
	 * paging on its own.
	 */
	private function fetchAll(array $filter, ?string $actAsLogin = null): Main\Result
	{
		$datasetApi = $this->getDatasetApi($actAsLogin);
		$preparedDataset = [];
		$currentPage = 0;

		do
		{
			$requestResult = $datasetApi->getDatasetsList($filter, $currentPage, 100);
			if ($requestResult->getHttpStatus() !== HttpStatus::OK)
			{
				return $this->createRequestErrorResult($requestResult, 'Getting dataset list');
			}
			$notApplied = $this->checkActAsApplied($requestResult, $actAsLogin);
			if ($notApplied !== null)
			{
				return $notApplied;
			}

			$datasets = $this->decode($requestResult->getAnswer());
			if (!is_array($datasets))
			{
				return $this->createErrorResult('Invalid dataset list response');
			}

			foreach (($datasets['result'] ?? []) as $dataset)
			{
				if (is_array($dataset))
				{
					$preparedDataset[] = $this->prepareResultDataset($dataset);
				}
			}

			$isRepeatRequest = count($datasets['ids'] ?? []) > 0;
			$currentPage++;
		}
		while ($isRepeatRequest);

		$result = new Main\Result();
		$result->setData([
			'datasets' => $this->mapUsersToClientIds($preparedDataset),
		]);

		return $result;
	}

	public function listByTableName(string $tableName): Main\Result
	{
		$databaseResult = $this->getDatabaseService()->getTrinoDatabaseId();
		if (!$databaseResult->isSuccess())
		{
			return $databaseResult;
		}

		$databaseId = (int)$databaseResult->getData()['id'];
		$requestResult = $this->getDatasetApi()->getRelatedDatasetsFromTable($databaseId, $tableName);
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return $this->createRequestErrorResult($requestResult, 'Getting dataset list by table names');
		}

		$decoded = $this->decode($requestResult->getAnswer());
		if (!is_array($decoded))
		{
			return $this->createErrorResult('Invalid dataset list by table response');
		}

		$items = is_array($decoded['result'] ?? null) ? $decoded['result'] : [];
		foreach ($items as &$item)
		{
			if (isset($item['id']))
			{
				$url = new Uri($this->server->getHost() . '/explore/');
				$url->addParams([
					'datasource_type' => 'table',
					'datasource_id' => $item['id'],
				]);
				$item['url'] = $url->getLocator();
			}
		}
		unset($item);

		$result = new Main\Result();
		$result->setData([
			'datasets' => $items,
		]);

		return $result;
	}

	/**
	 * @param string|null $actAsLogin Superset login the dataset is read for (act-as); null — the service account.
	 */
	public function get(int $id, ?string $actAsLogin = null): Main\Result
	{
		if ($actAsLogin === '')
		{
			return $this->createInvalidActAsLoginResult();
		}

		$datasetResult = $this->getDatasetByIdInternal($id, $actAsLogin);
		if (!$datasetResult->isSuccess())
		{
			return $datasetResult;
		}

		$dataset = $this->prepareResultDataset($datasetResult->getData()['dataset']);
		// Map raw Superset owner objects to CLIENT_IDs so callers get the same
		// cross-mode owner identity as list() / ChartService::get() (used by the
		// AI owner-scoping check). Only the `owners` key is rewritten.
		$dataset = current($this->mapUsersToClientIds([$dataset])) ?: $dataset;

		$result = new Main\Result();
		$result->setData([
			'dataset' => $dataset,
		]);

		return $result;
	}

	public function getByName(string $name): Main\Result
	{
		$datasetResult = $this->getDatasetByNameInternal($name);
		if (!$datasetResult->isSuccess())
		{
			return $datasetResult;
		}

		$dataset = $this->prepareResultDataset($datasetResult->getData()['dataset']);
		// Map raw Superset owner objects to CLIENT_IDs, mirroring get() / list(), so
		// the owners key carries the same cross-mode identity everywhere. Only the
		// `owners` key is rewritten.
		$dataset = current($this->mapUsersToClientIds([$dataset])) ?: $dataset;

		$result = new Main\Result();
		$result->setData([
			'dataset' => $dataset,
		]);

		return $result;
	}

	public function create(array $fields, int $ownerId): Main\Result
	{
		$databaseResult = $this->getDatabaseService()->getTrinoDatabaseId();
		if (!$databaseResult->isSuccess())
		{
			return $databaseResult;
		}

		$payload = [
			'database' => $databaseResult->getData()['id'],
			'owners' => [$ownerId],
			'schema' => self::SCHEMA,
			'table_name' => (string)($fields['name'] ?? ''),
		];

		$requestResult = $this->getDatasetApi()->createDataset($payload);
		if (
			!$requestResult->isSuccess()
			|| $requestResult->getHttpStatus() !== HttpStatus::CREATED
		)
		{
			return $this->createRequestErrorResult($requestResult, 'Adding dataset');
		}

		$decoded = $this->decode($requestResult->getAnswer());
		$result = new Main\Result();
		$result->setData([
			'id' => (int)($decoded['id'] ?? 0),
			'body' => $requestResult->getAnswer(),
		]);

		return $result;
	}

	public function update(int $id, array $fields, ?string $actAsLogin = null): Main\Result
	{
		if ($actAsLogin === '')
		{
			return $this->createInvalidActAsLoginResult();
		}
		if ($id > 0)
		{
			$datasetResult = $this->getDatasetByIdInternal($id, $actAsLogin);
		}
		elseif (isset($fields['table_name']))
		{
			$datasetResult = $this->getDatasetByNameInternal((string)$fields['table_name']);
		}
		else
		{
			return $this->createErrorResult(
				'Dataset id or table_name not found',
				null,
				HttpStatus::UNPROCESSABLE_ENTITY
			);
		}

		if (!$datasetResult->isSuccess())
		{
			return $datasetResult;
		}

		$dataset = $datasetResult->getData()['dataset'];
		$payload = [];

		if (array_key_exists('restore_columns', $fields))
		{
			if (array_key_exists('columns', $fields))
			{
				return $this->createErrorResult(
					'Columns and restore_columns cannot be combined', null, HttpStatus::UNPROCESSABLE_ENTITY,
				);
			}
			$restored = $this->prepareRestoredColumns($dataset['columns'] ?? [], $fields['restore_columns']);
			if (!$restored->isSuccess())
			{
				return $restored;
			}
			$payload['columns'] = $restored->getData()['columns'];
		}

		if (!empty($fields['columns']))
		{
			$columnsResult = $this->prepareColumns($dataset['columns'] ?? [], $fields['columns']);
			if (!$columnsResult->isSuccess())
			{
				return $columnsResult;
			}

			$payload['columns'] = $columnsResult->getData()['columns'];
		}

		if (!empty($fields['metrics']))
		{
			$metricsResult = $this->prepareMetrics($fields['metrics']);
			if (!$metricsResult->isSuccess())
			{
				return $metricsResult;
			}

			$payload['metrics'] = $metricsResult->getData()['metrics'];
		}

		if (isset($fields['description']))
		{
			$payload['description'] = $fields['description'];
		}

		if (isset($fields['verbose_name']))
		{
			$payload['verbose_name'] = $fields['verbose_name'];
		}

		$source = $this->prepareSource($fields);
		if (!$source->isSuccess())
		{
			return $source;
		}
		$payload += $source->getData();

		$requestResult = $this->getDatasetApi($actAsLogin)->updateDataset(
			(int)$dataset['id'], $payload, array_key_exists('restore_columns', $fields),
		);
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			$failure = isset($payload['sql'])
				? $this->createDatasetRequestErrorResult($requestResult, 'Updating dataset')
				: $this->createRequestErrorResult($requestResult, 'Updating dataset');

			return isset($payload['sql']) || isset($payload['table_name'])
				? $this->restoreSourceUpdate($dataset, $payload) ?? $failure
				: $failure;
		}

		$notApplied = $this->checkActAsApplied($requestResult, $actAsLogin);
		if ($notApplied !== null)
		{
			return isset($payload['sql']) || isset($payload['table_name'])
				? $this->restoreSourceUpdate($dataset, $payload) ?? $notApplied
				: $notApplied;
		}

		// The service keeps the columns of the old query until they are read again from the new one.
		if (isset($payload['sql']))
		{
			$refreshResult = $this->getDatasetApi($actAsLogin)->refreshDataset((int)$dataset['id']);
			$notApplied = $refreshResult->getHttpStatus() === HttpStatus::OK
				? $this->checkActAsApplied($refreshResult, $actAsLogin) : null;
			if ($refreshResult->getHttpStatus() !== HttpStatus::OK || $notApplied !== null)
			{
				$recoveryFailure = $this->restoreSourceUpdate($dataset, $payload);
				if ($recoveryFailure !== null)
				{
					return $recoveryFailure;
				}

				return $notApplied
					?? $this->createActAsRefusalResult($refreshResult)
					?? RequestRejection::fromDatasetRefresh(
						$refreshResult, $this->decodeWithSourceError($refreshResult->getAnswer()),
					)
					?? $this->refuseRefreshAfterRestoration($refreshResult, $payload['sql'], $actAsLogin)
					?? $this->createRequestErrorResult($refreshResult, 'Refreshing dataset columns');
			}
		}

		$result = new Main\Result();
		$result->setData([
			'id' => (int)$dataset['id'],
			'body' => $requestResult->getAnswer(),
		]);

		return $result;
	}

	/**
	 * Only the snapshot read before this write may be restored with the service connector.
	 * A failed response may follow a committed write, including the compensating write itself.
	 */
	private function restoreSourceUpdate(array $snapshot, array $payload): ?Main\Result
	{
		$id = (int)$snapshot['id'];
		$unconfirmed = fn(): Main\Result => $this->createErrorResult(
			'Dataset restoration could not be confirmed', null, HttpStatus::SERVICE_UNAVAILABLE,
		);
		$read = $this->getDatasetByIdInternal($id);
		if (!$read->isSuccess())
		{
			return $unconfirmed();
		}
		$current = $read->getData()['dataset'];
		if ((int)($current['id'] ?? 0) !== $id)
		{
			return $unconfirmed();
		}
		foreach (['sql', 'table_name'] as $field)
		{
			if (
				($current[$field] ?? null) !== ($snapshot[$field] ?? null)
				&& ($current[$field] ?? null) !== ($payload[$field] ?? $snapshot[$field] ?? null)
			)
			{
				return $unconfirmed();
			}
		}

		$previous = array_intersect_key($snapshot, $payload);
		if (isset($payload['sql']) || array_key_exists('columns', $payload))
		{
			$previous['columns'] = $this->datasetColumnSnapshot($snapshot);
		}
		if ($this->matchesDatasetSnapshot($current, $snapshot, $previous))
		{
			return null;
		}

		if (array_key_exists('columns', $previous))
		{
			$columns = $this->prepareRestoredColumns($current['columns'] ?? [], $previous['columns']);
			if (!$columns->isSuccess())
			{
				return $unconfirmed();
			}
			$previous['columns'] = $columns->getData()['columns'];
		}
		$this->getDatasetApi()->updateDataset($id, $previous, array_key_exists('columns', $previous));
		$confirmation = $this->getDatasetByIdInternal($id);

		return $confirmation->isSuccess()
			&& $this->matchesDatasetSnapshot($confirmation->getData()['dataset'], $snapshot, $previous)
			? null : $unconfirmed();
	}

	private function matchesDatasetSnapshot(array $current, array $snapshot, array $fields): bool
	{
		if ((int)($current['id'] ?? 0) !== (int)$snapshot['id'])
		{
			return false;
		}
		foreach (['sql', 'table_name', ...array_keys($fields)] as $field)
		{
			if ($field === 'columns')
			{
				if ($this->datasetColumnSnapshot($current) !== $this->datasetColumnSnapshot($snapshot))
				{
					return false;
				}
			}
			elseif (($current[$field] ?? null) !== ($snapshot[$field] ?? null))
			{
				return false;
			}
		}

		return true;
	}

	private function datasetColumnSnapshot(array $dataset): array
	{
		$allowed = array_fill_keys([
			'column_name', 'type', 'expression', 'advanced_data_type', 'description',
			'extra', 'python_date_format', 'verbose_name', 'is_dttm', 'filterable', 'groupby', 'is_active',
		], true);
		$columns = [];
		foreach ($dataset['columns'] ?? [] as $column)
		{
			$column = array_intersect_key($column, $allowed);
			ksort($column);
			$columns[] = $column;
		}
		usort($columns, static function (array $left, array $right): int {
			return strcmp($left['column_name'] ?? '', $right['column_name'] ?? '');
		});

		return $columns;
	}

	private function refuseRefreshAfterRestoration(
		RequestResult $refreshResult, string $sql, ?string $actAsLogin,
	): ?Main\Result
	{
		if ($refreshResult->getHttpStatus() !== HttpStatus::INTERNAL_SERVER_ERROR)
		{
			return null;
		}

		return (new DatasetSqlFailureProbe($this->server, $this->connector))->rejectQuery($sql, $actAsLogin);
	}

	/**
	 * The new query and name of a virtual dataset, checked as the creation from SQL checks them:
	 * `sql` — one read-only SELECT, `new_table_name` — 1..250 characters.
	 */
	private function prepareSource(array $fields): Main\Result
	{
		$source = [];
		if (isset($fields['sql']))
		{
			$sql = trim((string)$fields['sql']);
			if ($sql === '')
			{
				return $this->createErrorResult('SQL is required', null, HttpStatus::UNPROCESSABLE_ENTITY);
			}
			$classification = (new SqlReadOnlyClassifier())->classify($sql);
			if (!$classification->isReadOnly)
			{
				return RequestRejection::create((string)$classification->reason, HttpStatus::UNPROCESSABLE_ENTITY);
			}
			$source['sql'] = $sql;
		}
		if (isset($fields['new_table_name']))
		{
			$name = trim((string)$fields['new_table_name']);
			if ($name === '' || mb_strlen($name) > self::MAX_SOURCE_NAME_LENGTH)
			{
				return $this->createErrorResult(
					'Dataset name must be 1..' . self::MAX_SOURCE_NAME_LENGTH . ' chars',
					null,
					HttpStatus::UNPROCESSABLE_ENTITY,
				);
			}
			$source['table_name'] = $name;
		}

		return (new Main\Result())->setData($source);
	}

	public function replaceOwner(int $fromOwnerId, array $replacementOwnerIds, int $maxExecutionTime = 0): Main\Result
	{
		$requestResult = $this->getDatasetApi()->getDatasetsByOwnerId($fromOwnerId);
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return $this->createRequestErrorResult($requestResult, 'Getting datasets by owner');
		}

		$decoded = $this->decode($requestResult->getAnswer());
		if (!is_array($decoded))
		{
			return $this->createErrorResult('Invalid dataset owner replacement response');
		}

		$isUpdated = false;
		$timeStart = Main\Diag\Helper::getCurrentMicrotime();

		foreach (($decoded['result'] ?? []) as $dataset)
		{
			if (!is_array($dataset))
			{
				continue;
			}

			$ownerIds = array_map('intval', array_column($dataset['owners'] ?? [], 'id'));
			if (!in_array($fromOwnerId, $ownerIds, true))
			{
				continue;
			}

			$isUpdated = true;
			if (count($ownerIds) > 1)
			{
				$key = array_search($fromOwnerId, $ownerIds, true);
				if ($key !== false)
				{
					unset($ownerIds[$key]);
				}
			}
			else
			{
				$ownerIds = $replacementOwnerIds;
			}

			$ownerIds = array_values(array_unique(array_map('intval', $ownerIds)));
			sort($ownerIds);

			$updateResult = $this->getDatasetApi()->updateDataset((int)($dataset['id'] ?? 0), ['owners' => $ownerIds]);
			if ($updateResult->getHttpStatus() !== HttpStatus::OK)
			{
				return $this->createRequestErrorResult($updateResult, 'Replacing dataset owner');
			}

			if (
				$maxExecutionTime > 0
				&& (Main\Diag\Helper::getCurrentMicrotime() - $timeStart) > $maxExecutionTime
			)
			{
				break;
			}
		}

		$result = new Main\Result();
		$result->setData([
			'updated' => $isUpdated,
			'is_running' => $isUpdated,
		]);

		return $result;
	}

	public function delete(int $id): Main\Result
	{
		$datasetResult = $this->getDatasetByIdInternal($id);
		if (!$datasetResult->isSuccess())
		{
			return $datasetResult;
		}

		$dataset = $datasetResult->getData()['dataset'];
		$ownerIdList = [];
		foreach (($dataset['owners'] ?? []) as $owner)
		{
			if (is_array($owner) && isset($owner['id']))
			{
				$ownerIdList[] = (int)$owner['id'];
			}
		}

		if (count($ownerIdList) === 1 && current($ownerIdList) === self::SUPERSET_USER_ID)
		{
			return $this->createErrorResult(
				'Permission denied',
				null,
				HttpStatus::FORBIDDEN
			);
		}

		$requestResult = $this->getDatasetApi()->deleteDataset($id);
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return $this->createRequestErrorResult($requestResult, 'Deleting dataset');
		}

		$result = new Main\Result();
		$result->setData([
			'body' => 'OK',
			'id' => $id,
		]);

		return $result;
	}

	public function import(array $uploadedFile, string $currency): Main\Result
	{
		if (\CFile::CheckFile($uploadedFile, strExt: 'zip') !== '')
		{
			return $this->createErrorResult('DatasetImport. File for import not found');
		}

		$connectionResult = $this->getDatabaseService()->getTrinoConnection();
		if (!$connectionResult->isSuccess())
		{
			return $connectionResult;
		}

		$connection = $connectionResult->getData()['connection'];
		$databaseDto = Dto\Convertor\Database\ArrayToDatabase::convert($connection);
		$databaseYaml = Dto\Convertor\Database\DatabaseToYaml::convert($databaseDto);

		$archiveRepacker = new ArchiveRepacker();
		$saveResult = $archiveRepacker->saveUploadedFile($uploadedFile);
		if (!$saveResult->isSuccess())
		{
			return $this->createErrorResult(
				'DatasetImport. SaveAndGetFileFromPost: ' . implode("\n", $saveResult->getErrorMessages())
			);
		}

		$datasetFileId = $saveResult->getData()['id'];
		$datasetFile = $saveResult->getData()['file'];

		try
		{
			$importResult = (new EntitiesImporter($this->server, $this->connector, $archiveRepacker))->importDataset(
				$datasetFile,
				$databaseDto->databaseName,
				$databaseYaml,
				$databaseDto->uuid,
				$currency,
			);
		}
		finally
		{
			\CFile::Delete($datasetFileId);
		}

		if (!$importResult->isSuccess())
		{
			return $this->createErrorResult(
				'DatasetImport. Import dataset errors: ' . implode("\n", $importResult->getErrorMessages()),
				null,
				InstanceUnavailableStatus::isReportedBy($importResult) ? HttpStatus::DEACTIVATED_INSTANCE : null,
			);
		}

		$result = new Main\Result();
		$result->setData([
			'body' => $importResult->getData()['importAnswer'] ?? '',
			'usedLangId' => $importResult->getData()['usedLangId'] ?? '',
		]);

		return $result;
	}

	public function getCreateUrl(string $datasetName, bool $isVirtual = false): Main\Result
	{
		$databaseResult = $this->getDatabaseService()->getTrinoDatabaseId();
		if (!$databaseResult->isSuccess())
		{
			return $databaseResult;
		}

		$databaseId = (int)$databaseResult->getData()['id'];
		if ($isVirtual)
		{
			$url = new Uri($this->server->getHost() . '/sqllab/');
			$url->addParams([
				'dbname' => Api\Database::TRINO_DATABASE_NAME,
				'schema' => self::SCHEMA,
				'table' => $datasetName,
				'name' => $datasetName,
				'sql' => "SELECT * FROM {$datasetName} LIMIT 100;",
				'autorun' => 'true',
			]);
		}
		else
		{
			$url = new Uri($this->server->getHost() . '/dataset/add/');
			$url->addParams([
				'db' => $databaseId,
				'schema' => self::SCHEMA,
				'table' => $datasetName,
			]);
		}

		$result = new Main\Result();
		$result->setData([
			'url' => $url->getLocator(),
		]);

		return $result;
	}

	public function getUrlById(int $id): Main\Result
	{
		$url = new Uri($this->server->getHost() . '/explore/');
		$url->addParams([
			'datasource_type' => 'table',
			'datasource_id' => $id,
		]);
		$result = new Main\Result();
		$result->setData([
			'url' => $url->getLocator(),
		]);

		return $result;
	}

	public function initRequiredDataset(array $tables = []): Main\Result
	{
		$buildResult = (new CreateFilterDataset($this->server, $this->connector))->run($tables);
		if (!$buildResult->isSuccess())
		{
			return $buildResult;
		}

		$result = new Main\Result();
		$result->setData([
			'status' => 'ok',
			'datasets' => $buildResult->getData(),
		]);

		return $result;
	}

	private function getDatasetByIdInternal(int $id, ?string $actAsLogin = null): Main\Result
	{
		$requestResult = $this->getDatasetApi($actAsLogin)->getDatasetById($id);
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return $this->createRequestErrorResult($requestResult, 'Dataset get');
		}
		$notApplied = $this->checkActAsApplied($requestResult, $actAsLogin);
		if ($notApplied !== null)
		{
			return $notApplied;
		}

		$decoded = $this->decode($requestResult->getAnswer());
		if (!is_array($decoded) || !is_array($decoded['result'] ?? null))
		{
			return $this->createErrorResult('Invalid dataset response');
		}

		$result = new Main\Result();
		$result->setData([
			'dataset' => $decoded['result'],
		]);

		return $result;
	}

	private function getDatasetByNameInternal(string $name): Main\Result
	{
		$requestResult = $this->getDatasetApi()->getDatasetByName($name);
		if ($requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return $this->createRequestErrorResult($requestResult, 'Dataset get by name');
		}

		$decoded = $this->decode($requestResult->getAnswer());
		$dataset = is_array($decoded) ? current($decoded['result'] ?? []) : null;
		if (!is_array($dataset))
		{
			return $this->createErrorResult(
				"Dataset with name '{$name}' not found",
				$requestResult,
				HttpStatus::NOT_FOUND
			);
		}

		return $this->getDatasetByIdInternal((int)$dataset['id']);
	}

	private function prepareRestoredColumns(array $existingColumns, mixed $snapshot): Main\Result
	{
		$stringFields = [
			'column_name', 'type', 'expression', 'advanced_data_type', 'description',
			'extra', 'python_date_format', 'verbose_name',
		];
		$booleanFields = ['is_dttm', 'filterable', 'groupby', 'is_active'];
		$allowed = array_fill_keys([...$stringFields, ...$booleanFields, 'id', 'uuid'], true);
		$columns = [];
		$names = [];
		if (!is_array($snapshot) || !array_is_list($snapshot))
		{
			return $this->createErrorResult('Invalid column snapshot', null, HttpStatus::UNPROCESSABLE_ENTITY);
		}
		foreach ($snapshot as $column)
		{
			if (
				!is_array($column) || array_diff_key($column, $allowed) !== []
				|| !is_string($column['column_name'] ?? null) || trim($column['column_name']) === ''
				|| isset($names[$column['column_name']])
			)
			{
				return $this->createErrorResult('Invalid column snapshot', null, HttpStatus::UNPROCESSABLE_ENTITY);
			}
			foreach ($stringFields as $field)
			{
				if (isset($column[$field]) && !is_string($column[$field]))
				{
					return $this->createErrorResult('Invalid column snapshot field', null, HttpStatus::UNPROCESSABLE_ENTITY);
				}
			}
			foreach ($booleanFields as $field)
			{
				if (isset($column[$field]) && !is_bool($column[$field]))
				{
					return $this->createErrorResult('Invalid column snapshot field', null, HttpStatus::UNPROCESSABLE_ENTITY);
				}
			}
			$names[$column['column_name']] = true;
			unset($column['id'], $column['uuid']);
			foreach ($existingColumns as $existing)
			{
				if (($existing['column_name'] ?? null) === $column['column_name'])
				{
					foreach (['id', 'uuid'] as $field)
					{
						if (isset($existing[$field]))
						{
							$column[$field] = $existing[$field];
						}
					}
					break;
				}
			}
			$columns[] = $column;
		}

		return (new Main\Result())->setData(['columns' => $columns]);
	}

	private function prepareColumns(array $existingColumns, array $newColumns): Main\Result
	{
		$result = new Main\Result();
		$columns = [];

		foreach ($newColumns as $newColumn)
		{
			if (!is_array($newColumn))
			{
				continue;
			}

			$columnName = (string)($newColumn['name'] ?? '');
			$existingColumn = array_filter($existingColumns, static function ($item) use ($columnName) {
				return is_array($item) && ($item['column_name'] ?? null) === $columnName;
			});
			if (empty($existingColumn))
			{
				$existingColumn = array_filter($existingColumns, static function ($item) use ($columnName) {
					return is_array($item) && ($item['column_name'] ?? null) === strtolower($columnName);
				});
			}

			if (!empty($existingColumn))
			{
				$existingColumn = current($existingColumn);
				$columns[] = [
					'advanced_data_type' => $existingColumn['advanced_data_type'],
					'column_name' => $existingColumn['column_name'],
					'description' => $existingColumn['description'],
					'expression' => $existingColumn['expression'],
					'extra' => $existingColumn['extra'],
					'filterable' => $existingColumn['filterable'],
					'groupby' => $existingColumn['groupby'],
					'id' => $existingColumn['id'],
					'is_active' => $existingColumn['is_active'],
					'is_dttm' => $existingColumn['is_dttm'],
					'python_date_format' => $existingColumn['python_date_format'],
					'type' => $existingColumn['type'],
					'uuid' => $existingColumn['uuid'],
					'verbose_name' => $existingColumn['verbose_name'],
				];

				continue;
			}

			$columnType = self::TYPE_MAP[$newColumn['type'] ?? ''] ?? null;
			if ($columnType === null)
			{
				return $this->createErrorResult(
					'Column type not found or EXTERNAL_ID null',
					null,
					HttpStatus::OK
				);
			}

			$columns[] = [
				'column_name' => strtolower((string)$newColumn['name']),
				'extra' => '{}',
				'filterable' => true,
				'groupby' => true,
				'is_dttm' => false,
				'python_date_format' => null,
				'type' => $columnType,
			];
		}

		$result->setData([
			'columns' => $columns,
		]);

		return $result;
	}

	private function prepareMetrics(array $newMetrics): Main\Result
	{
		$result = new Main\Result();
		$metrics = [];

		foreach ($newMetrics as $newMetric)
		{
			if (!is_array($newMetric))
			{
				continue;
			}

			$metrics[] = $newMetric;
		}

		$result->setData([
			'metrics' => $metrics,
		]);

		return $result;
	}

	private function prepareResultDataset(array $supersetDataset): array
	{
		$tableName = (string)($supersetDataset['table_name'] ?? '');
		$editUrl = new Uri($this->connector->buildRequestUrl('/tablemodelview/list/'));
		$editUrl->addParams([
			'filters' => "(table_name:'{$tableName}')",
		]);

		return [
			'id' => (int)($supersetDataset['id'] ?? 0),
			'table_name' => $tableName,
			'verbose_name' => $supersetDataset['verbose_name'] ?? '',
			'description' => $supersetDataset['description'] ?? '',
			'sql' => (string)($supersetDataset['sql'] ?? ''),
			'owners' => $supersetDataset['owners'] ?? [],
			'columns' => is_array($supersetDataset['columns'] ?? null) ? $supersetDataset['columns'] : [],
			'metrics' => is_array($supersetDataset['metrics'] ?? null) ? $supersetDataset['metrics'] : [],
			'edit_url' => $editUrl->getLocator(),
		];
	}

	private function getDatabaseService(): DatabaseService
	{
		return new DatabaseService($this->server, $this->connector);
	}

	private function getDatasetApi(?string $actAsLogin = null): Api\Dataset
	{
		return new Api\Dataset($this->getConnectorFor($actAsLogin));
	}
}
