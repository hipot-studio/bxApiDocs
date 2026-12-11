<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Dataset;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Integration\Superset\Integrator\IntegratorFactory;
use Bitrix\BIConnector\Integration\Superset\Integrator\Request\IntegratorResponse;
use Bitrix\BIConnector\Integration\Superset\Integrator\SourceError;
use Bitrix\BIConnector\Integration\Superset\Integrator\ActAsFailure;
use Bitrix\BIConnector\Integration\Superset\Integrator\Dto\SqlExecutionContext;
use Bitrix\BIConnector\Internal\Operation\Builder\Actor;
use Bitrix\BIConnector\Internal\Operation\Builder\Channel;
use Bitrix\BIConnector\Internal\Operation\Builder\DestructiveBudget;
use Bitrix\BIConnector\Internal\Operation\Builder\EntityLookup;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\BIConnector\Internal\Operation\Builder\SupersetIdentity;
use Bitrix\BIConnector\Internal\Operation\Builder\SupersetOwnership;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Result;

/**
 * Creation, update and deletion of a Superset dataset with the checks and texts of create_dataset_from_sql,
 * create_virtual_dataset, update_dataset and delete_dataset.
 *
 * Creating takes ACTION_BIC_ACCESS and ACTION_BIC_DASHBOARD_EDIT; an update and a deletion also take
 * the ownership of the dataset, compared on CLIENT_ID. The preview and the step it precedes run the same
 * checks; the destructive budget is spent by the deletion only. A dataset that is already gone is
 * an idempotent success of the deletion, not a refusal.
 */
final class WriteDatasetOperations
{
	public const TABLE_UNAVAILABLE_REASON = 'dataset_table_unavailable';

	private const MAX_DATASET_NAME_LENGTH = 250;
	private const SQL_FAILURE_RETRY_AFTER = 15;
	private const TABLE_IDENTIFIER = '(?:[A-Za-z_][A-Za-z0-9_]*\.){0,2}([A-Za-z_][A-Za-z0-9_]*)';
	private const MISSING_TABLE_TEXT = '(?:line [0-9]+:[0-9]+: )?Table \'' . self::TABLE_IDENTIFIER . '\' does not exist';
	private const ALLOWED_COLUMN_TYPES = ['INT', 'STRING', 'DOUBLE', 'DATE', 'DATETIME'];
	private const COLUMN_DEFINITION_FIELDS = [
		'column_name', 'type', 'expression', 'is_dttm', 'advanced_data_type', 'description',
		'extra', 'filterable', 'groupby', 'is_active', 'python_date_format', 'verbose_name',
	];
	private const LIMITER_SERVICE_CODE = 'biconnector.service.biToolsRateLimiter';
	private const UNAVAILABLE_BI_MESSAGE = 'The BI request could not be completed right now: the BI service '
		. 'may be busy or still syncing. Try again in a moment.'
	;

	/** @var \Closure(int): AccessController */
	private readonly \Closure $accessControllerFactory;
	private readonly SupersetIdentity $identity;

	/**
	 * @param (\Closure(int): AccessController)|null $accessControllerFactory
	 */
	public function __construct(?\Closure $accessControllerFactory = null, ?SupersetIdentity $identity = null)
	{
		$this->accessControllerFactory = $accessControllerFactory
			?? static fn(int $userId): AccessController => new AccessController($userId)
		;
		$this->identity = $identity ?? new SupersetIdentity();
	}

	/**
	 * Data: the answer of create_dataset_from_sql — `id`, `name`, `sql`.
	 *
	 * @param string $sql As the client sent it: the entry reads it past the Proactive Filter.
	 */
	public function createFromSql(string $datasetName, string $sql, Actor $actor): Result
	{
		$userId = $actor->userId;

		$refused = $this->checkCreation($userId);
		if ($refused)
		{
			return $refused;
		}

		$datasetName = trim($datasetName);
		$sql = trim($sql);

		if ($datasetName === '')
		{
			return self::invalidArgument('datasetName is required: provide a unique name for the new dataset.');
		}
		if ($sql === '')
		{
			return self::invalidArgument('sql is required: provide the SELECT query that defines the dataset.');
		}

		// The dataset is owned by the actor in both states of the axis, see SupersetIdentity::forWrite().
		$identityResult = $this->identity->forWrite($userId);
		if (!$identityResult->isSuccess())
		{
			return $identityResult;
		}

		$taken = self::checkNameIsFree($datasetName);
		if ($taken)
		{
			return $taken;
		}

		$response = IntegratorFactory::getInstance()
			->createDatasetFromSql($identityResult->getData()['user'], $datasetName, $sql)
		;
		if ($response->hasErrors())
		{
			return self::creationFailure(
				$response->getErrors(),
				[
					'stage' => 'create_dataset_from_sql',
					'user_id' => $userId,
					'dataset_name' => $datasetName,
				],
				$response->getSourceError(),
			);
		}

		$data = $response->getData();
		if (!is_array($data))
		{
			$data = [];
		}

		return (new Result())->setData([
			'id' => (int)($data['id'] ?? 0),
			'name' => (string)($data['name'] ?? $datasetName),
			'sql' => (string)($data['sql'] ?? $sql),
		]);
	}

	/**
	 * Data: the answer of create_virtual_dataset — `id`, `name`, `sql`, `source_table`, `source_schema`,
	 * `columns`.
	 *
	 * @param array $columns Column names; blank and non-string entries are dropped.
	 * @param string|null $sourceSchema Null takes the default BI schema.
	 */
	public function createFromTable(
		string $datasetName,
		string $sourceTable,
		array $columns,
		?string $sourceSchema,
		Actor $actor,
	): Result
	{
		$userId = $actor->userId;

		$refused = $this->checkCreation($userId);
		if ($refused)
		{
			return $refused;
		}

		$datasetName = trim($datasetName);
		$sourceTable = trim($sourceTable);

		if ($datasetName === '')
		{
			return self::invalidArgument('datasetName is required: provide a unique name for the new dataset.');
		}
		if ($sourceTable === '')
		{
			return self::invalidArgument(
				'sourceTable is required: provide the source table name (call list_bi_tables to see available tables).'
			);
		}
		if (empty($columns))
		{
			return self::invalidArgument('At least one column must be provided.');
		}

		$columns = array_values(array_filter(
			array_map(static fn ($c): string => is_string($c) ? trim($c) : '', $columns),
			static fn (string $c): bool => $c !== '',
		));
		if (empty($columns))
		{
			return self::invalidArgument('At least one non-empty column must be provided.');
		}

		// The dataset is owned by the actor in both states of the axis, see SupersetIdentity::forWrite().
		$identityResult = $this->identity->forWrite($userId);
		if (!$identityResult->isSuccess())
		{
			return $identityResult;
		}

		$taken = self::checkNameIsFree($datasetName);
		if ($taken)
		{
			return $taken;
		}

		$response = IntegratorFactory::getInstance()->createVirtualDataset(
			$identityResult->getData()['user'],
			$datasetName,
			$sourceTable,
			$columns,
			$sourceSchema,
		);
		if ($response->hasErrors())
		{
			return self::creationFailure(
				$response->getErrors(),
				[
					'stage' => 'create_virtual_dataset',
					'user_id' => $userId,
					'dataset_name' => $datasetName,
					'source_table' => $sourceTable,
					'source_schema' => $sourceSchema,
				],
				$response->getSourceError(),
			);
		}

		$data = $response->getData();
		if (!is_array($data))
		{
			$data = [];
		}

		return (new Result())->setData([
			'id' => (int)($data['id'] ?? 0),
			'name' => (string)($data['name'] ?? $datasetName),
			'sql' => (string)($data['sql'] ?? ''),
			'source_table' => (string)($data['sourceTable'] ?? $sourceTable),
			'source_schema' => (string)($data['sourceSchema'] ?? $sourceSchema ?? ''),
			'columns' => $data['columns'] ?? $columns,
		]);
	}

	/**
	 * Data: `id`, `name` and the normalized `columns` that would replace the projected set.
	 *
	 * @param array $columns Full replacement list of `{name, type}` objects.
	 */
	public function previewUpdate(
		int $datasetId,
		?array $columns,
		Actor $actor,
		?string $sql = null,
		?string $datasetName = null,
	): Result
	{
		$inspected = $this->inspectUpdate($datasetId, $columns, $actor, $sql, $datasetName);
		if (!$inspected->isSuccess())
		{
			return $inspected;
		}

		$data = $inspected->getData();

		return (new Result())->setData(self::sourceAnswer([
			'id' => $data['id'],
			'name' => $data['name'],
			'columns' => $data['columns'],
		], $data));
	}

	/**
	 * Data: the answer of update_dataset — `updated`, `id`, `name`, `columns`.
	 *
	 * With `sql` or `datasetName` the answer also has `sql` and the new `name`. A new query that drops a column
	 * a chart of the dataset reads is refused, and the previous query is put back.
	 *
	 * @param array|null $columns Full replacement list of `{name, type}` objects; null keeps them.
	 */
	public function update(
		int $datasetId,
		?array $columns,
		Actor $actor,
		?string $sql = null,
		?string $datasetName = null,
	): Result
	{
		$inspected = $this->inspectUpdate($datasetId, $columns, $actor, $sql, $datasetName);
		if (!$inspected->isSuccess())
		{
			return $inspected;
		}

		$data = $inspected->getData();
		$fields = [];
		if ($data['columns'] !== null)
		{
			$fields['columns'] = $data['columns'];
		}
		if ($data['sql'] !== null)
		{
			$fields['sql'] = $data['sql'];
		}
		if ($data['newName'] !== null)
		{
			$fields['new_table_name'] = $data['newName'];
		}

		if ($data['sql'] !== null || $data['newName'] !== null)
		{
			$capabilities = IntegratorFactory::getInstance()->getDatasetUpdateCapabilities();
			$classified = (new EntityLookup())->classify($capabilities, $datasetId);
			if (!$classified->isSuccess())
			{
				return $classified;
			}
			if (($capabilities->getData()['supportsColumnRestore'] ?? null) !== true)
			{
				return Refusal::error(FailureCode::FeatureDisabled, ActAsFailure::SQL_UPDATE_PROXY_MESSAGE);
			}
		}

		$charts = [];
		if ($data['sql'] !== null)
		{
			$accessFailure = $this->checkSqlSourceAccess($data, $actor);
			if ($accessFailure !== null)
			{
				return $accessFailure;
			}

			$read = (new DatasetChartColumns())->read(
				$datasetId, $data['user'], $data['entity']['columns'] ?? [],
			);
			if (!$read->isSuccess())
			{
				return $read;
			}
			$charts = $read->getData()['charts'];
		}

		$firstFields = $fields;
		if ($data['newName'] !== null)
		{
			$firstFields = ['new_table_name' => $data['newName']];
		}
		if ($data['sql'] !== null)
		{
			$firstFields = ['sql' => $data['sql']];
		}
		$response = isset($firstFields['sql'])
			? IntegratorFactory::getInstance()->updateDataset($datasetId, $firstFields, $data['user'])
			: IntegratorFactory::getInstance()->updateDataset($datasetId, $firstFields);
		$classified = isset($firstFields['sql'])
			? self::classifySqlUpdateResponse($response, $datasetId)
			: (new EntityLookup())->classify($response, $datasetId);
		if (!$classified->isSuccess())
		{
			return $this->restoreUpdate($data, $classified);
		}

		$columns = $data['columns'];
		if ($data['sql'] !== null)
		{
			$after = (new EntityLookup())->dataset($datasetId, $data['user']);
			if (!$after->isSuccess())
			{
				return $this->restoreUpdate($data, $after);
			}
			if (($after->getData()['entity']['sql'] ?? null) !== $data['sql'])
			{
				return $this->restoreUpdate($data, self::sourceUpdateNotSaved());
			}
			$columns = self::columnsOfDataset($after->getData()['entity']);
			$broken = DatasetChartColumns::broken(
				$charts, array_column($columns, 'name'),
				array_column($after->getData()['entity']['columns'] ?? [], 'type', 'column_name'),
			);
			if ($broken !== [])
			{
				$refused = Refusal::error(FailureCode::InvalidArgument, DatasetChartColumns::refusal($broken)->getMessage())
					->setData(['argumentPath' => 'sql'])
				;

				return $this->restoreUpdate($data, $refused);
			}
		}

		if ($data['newName'] !== null)
		{
			if ($data['sql'] !== null)
			{
				$response = IntegratorFactory::getInstance()->updateDataset(
					$datasetId, ['new_table_name' => $data['newName']],
				);
				$classified = (new EntityLookup())->classify($response, $datasetId);
				if (!$classified->isSuccess())
				{
					return $this->restoreUpdate($data, $classified);
				}
			}
			$after = (new EntityLookup())->dataset($datasetId, $data['user']);
			if (!$after->isSuccess())
			{
				return $this->restoreUpdate($data, $after);
			}
			if (($after->getData()['entity']['table_name'] ?? null) !== $data['newName'])
			{
				return $this->restoreUpdate($data, self::sourceUpdateNotSaved());
			}
		}

		// Confirm source support before replacing columns that the old API cannot recreate in full.
		if ($data['columns'] !== null && ($data['sql'] !== null || $data['newName'] !== null))
		{
			$response = IntegratorFactory::getInstance()->updateDataset($datasetId, ['columns' => $data['columns']]);
			$classified = (new EntityLookup())->classify($response, $datasetId);
			if (!$classified->isSuccess())
			{
				return $this->restoreUpdate($data, $classified);
			}
		}

		$answer = [
			'updated' => true,
			'id' => $datasetId,
			'name' => $data['name'],
			'columns' => $columns ?? self::columnsOfDataset($data['entity']),
		];
		if ($data['sql'] !== null || $data['newName'] !== null)
		{
			$after = (new EntityLookup())->dataset($datasetId, $data['user']);
			if (!$after->isSuccess())
			{
				return $this->restoreUpdate($data, $after);
			}
			$entity = $after->getData()['entity'];
			if (
				($data['sql'] !== null && ($entity['sql'] ?? null) !== $data['sql'])
				|| ($data['newName'] !== null && ($entity['table_name'] ?? null) !== $data['newName'])
			)
			{
				return $this->restoreUpdate($data, self::sourceUpdateNotSaved());
			}
			$answer['name'] = $entity['table_name'];
			$answer['columns'] = self::columnsOfDataset($entity);
			if ($data['sql'] !== null)
			{
				$answer['sql'] = $entity['sql'];
			}
		}

		return (new Result())->setData($answer);
	}

	private function checkSqlSourceAccess(array $data, Actor $actor): ?Result
	{
		if (!Feature::isTablePermissionsEnabled())
		{
			return null;
		}

		$context = $actor->channel === Channel::Rest
			? SqlExecutionContext::forRest($data['user'])
			: SqlExecutionContext::forAi($data['user']);
		// Resolve every source as the author without returning rows or mutating the dataset.
		$query = "SELECT * FROM (\n"
			. rtrim($data['sql'], " \t\n\r\0\x0B;")
			. "\n) AS dataset_access_probe WHERE 1 = 0"
		;
		$response = IntegratorFactory::getInstance()->executeSql($query, 1, $context);
		$diagnostic = ['stage' => 'update_dataset.sql_access', 'dataset_id' => $data['id']];
		$actAsFailure = Refusal::actAsFailure($response->getErrors(), $diagnostic);
		if ($actAsFailure !== null)
		{
			return $actAsFailure;
		}
		$codes = array_map(static fn(Error $error): string => (string)$error->getCode(), $response->getErrors());
		if (in_array('SQLLAB_ACCESS_DENIED', $codes, true))
		{
			return Refusal::error(
				FailureCode::AccessDenied,
				'Access to one or more tables of the new SQL is denied. The dataset was not changed.',
			)->setData(['reason' => 'dataset_sql_source_access_denied']);
		}
		if ($response->getStatus() === IntegratorResponse::STATUS_NO_ACCESS)
		{
			return Refusal::error(
				FailureCode::AccessDenied,
				'Access to SQL validation is denied. The dataset was not changed.',
			);
		}
		if (in_array('SQLLAB_INVALID_QUERY', $codes, true))
		{
			return Refusal::withSourceError(
				self::invalidArgument('The new SQL could not be validated. Check the query and table names.')
					->setData(['argumentPath' => 'sql']),
				$response->getSourceError(),
			);
		}
		$result = $response->getData();
		if (
			$response->hasErrors() || $response->getStatus() !== IntegratorResponse::STATUS_OK
			|| !is_array($result) || !is_array($result['columns'] ?? null)
			|| $result['columns'] === []
			|| ($result['rows'] ?? null) !== [] || ($result['rowCount'] ?? null) !== 0
		)
		{
			return Refusal::withSourceError(
				Refusal::unavailableBi($response->getErrors(), $diagnostic)
					->setData(['retryAfter' => self::SQL_FAILURE_RETRY_AFTER]),
				$response->getSourceError(),
			);
		}

		return null;
	}

	private static function classifySqlUpdateResponse(IntegratorResponse $response, int $datasetId): Result
	{
		$context = ['stage' => 'update_dataset.sql', 'dataset_id' => $datasetId];
		$result = Refusal::actAsFailure($response->getErrors(), $context)
			?? Refusal::requestRejected($response->getErrors(), $context);
		$result ??= (new EntityLookup())->classify($response, $datasetId);
		if ($result->getError()?->getCode() === FailureCode::Unavailable->value)
		{
			$result->setData(['retryAfter' => self::SQL_FAILURE_RETRY_AFTER]);
		}
		if ($result->getError()?->getCode() === FailureCode::InvalidArgument->value)
		{
			$result->setData(['argumentPath' => 'sql']);
		}

		return $result->isSuccess() ? $result : Refusal::withSourceError($result, $response->getSourceError());
	}

	private static function sourceUpdateNotSaved(): Result
	{
		return Refusal::error(
			FailureCode::DomainRule,
			'The BI service did not save the requested dataset name or SQL. Update refused.',
		);
	}

	private function restoreUpdate(array $data, Result $failure): Result
	{
		if ($data['sql'] === null && $data['newName'] === null)
		{
			return $failure;
		}

		$id = $data['id'];
		$lookup = new EntityLookup();
		$current = $lookup->dataset($id, $data['user']);
		if (self::isOriginalDataset($current, $data['entity']))
		{
			return $failure;
		}

		// A failed response can follow a committed write. Only a read can confirm restoration.
		if ($data['sql'] !== null)
		{
			IntegratorFactory::getInstance()->updateDataset($id, ['sql' => $data['oldSql']], $data['user']);
			$current = $lookup->dataset($id, $data['user']);
			if (self::isOriginalDataset($current, $data['entity']))
			{
				return $failure;
			}
		}

		$entity = $current->isSuccess() ? $current->getData()['entity'] : null;
		$fields = [];
		if ($data['newName'] !== null && ($entity['table_name'] ?? null) !== $data['name'])
		{
			$fields['new_table_name'] = $data['name'];
		}
		$previousColumns = array_map(
			static fn(array $column): array => array_intersect_key($column, array_flip(self::COLUMN_DEFINITION_FIELDS)),
			$data['entity']['columns'] ?? [],
		);
		if (
			($data['sql'] !== null || $data['columns'] !== null)
			&& ($entity === null || self::sortedColumns($entity) !== self::sortedColumns($data['entity']))
		)
		{
			$fields['restore_columns'] = $previousColumns;
		}
		if ($fields !== [])
		{
			IntegratorFactory::getInstance()->updateDataset($id, $fields, $data['user']);
			$current = $lookup->dataset($id, $data['user']);
		}

		if (self::isOriginalDataset($current, $data['entity']))
		{
			return $failure;
		}

		return Refusal::unavailableBi([], ['stage' => 'update_dataset.rollback', 'dataset_id' => $id]);
	}

	private static function isOriginalDataset(Result $read, array $original): bool
	{
		if (!$read->isSuccess())
		{
			return false;
		}
		$entity = $read->getData()['entity'];

		return ($entity['table_name'] ?? null) === ($original['table_name'] ?? null)
			&& (string)($entity['sql'] ?? '') === (string)($original['sql'] ?? '')
			&& self::sortedColumns($entity) === self::sortedColumns($original);
	}

	private static function sortedColumns(array $entity): array
	{
		$fields = self::COLUMN_DEFINITION_FIELDS;
		$columns = [];
		foreach (is_array($entity['columns'] ?? null) ? $entity['columns'] : [] as $column)
		{
			if (!is_array($column))
			{
				continue;
			}
			$values = [];
			foreach ($fields as $field)
			{
				$values[$field] = $column[$field] ?? null;
			}
			$values['expression'] = $values['expression'] === '' ? null : $values['expression'];
			$columns[] = $values;
		}
		usort(
			$columns,
			static fn(array $left, array $right): int => strcmp((string)$left['column_name'], (string)$right['column_name']),
		);

		return $columns;
	}

	/**
	 * The type of the answer for a type of the BI service, as the columns of update_dataset name them.
	 */
	private static function columnType(string $type): string
	{
		$type = strtoupper($type);

		return match (true)
		{
			str_contains($type, 'TIMESTAMP'), str_contains($type, 'DATETIME') => 'DATETIME',
			str_contains($type, 'DATE') => 'DATE',
			str_contains($type, 'INT') => 'INT',
			(bool)preg_match('/DOUBLE|FLOAT|REAL|DECIMAL|NUMERIC/', $type) => 'DOUBLE',
			default => 'STRING',
		};
	}

	private static function sourceAnswer(array $answer, array $data): array
	{
		if ($data['newName'] !== null)
		{
			$answer['name'] = $data['newName'];
		}
		if ($data['sql'] !== null)
		{
			$answer['sql'] = $data['sql'];
		}

		return $answer;
	}

	/**
	 * @return array<int, array{name: string, type: string}>
	 */
	private static function columnsOfDataset(array $dataset): array
	{
		$columns = [];
		foreach (is_array($dataset['columns'] ?? null) ? $dataset['columns'] : [] as $column)
		{
			if (is_array($column) && is_string($column['column_name'] ?? null))
			{
				$columns[] = [
					'name' => $column['column_name'],
					'type' => self::columnType((string)($column['type'] ?? '')),
				];
			}
		}

		return $columns;
	}

	/**
	 * Data: `id`, `name`, `alreadyDeleted`.
	 */
	public function previewDelete(int $datasetId, Actor $actor): Result
	{
		$inspected = $this->inspectDeletion($datasetId, $actor);
		if (!$inspected->isSuccess())
		{
			return $inspected;
		}

		return self::deleted($datasetId, $inspected->getData()['name'], $inspected->getData()['alreadyDeleted']);
	}

	/**
	 * Data: `id`, `name`, `alreadyDeleted`.
	 */
	public function delete(int $datasetId, Actor $actor): Result
	{
		$inspected = $this->inspectDeletion($datasetId, $actor);
		if (!$inspected->isSuccess())
		{
			return $inspected;
		}

		$preview = $inspected->getData();
		if ($preview['alreadyDeleted'])
		{
			return self::deleted($datasetId, '', true);
		}

		$spent = self::getDestructiveBudget()->spend($actor, 'dataset', $datasetId);
		if (!$spent->isSuccess())
		{
			return $spent;
		}

		$name = $preview['name'];
		$response = IntegratorFactory::getInstance()->deleteDataset($datasetId);
		$classified = (new EntityLookup())->classify($response, $datasetId);
		if (!$classified->isSuccess())
		{
			if ($classified->getErrors()[0]->getCode() === FailureCode::NotFound->value)
			{
				return self::deleted($datasetId, $name, true);
			}

			return $classified;
		}

		return self::deleted($datasetId, $name, false);
	}

	/**
	 * The answer of delete_dataset to a deletion, which biconnector.builder.dataset.delete repeats.
	 *
	 * @param array{id: int, name: string, alreadyDeleted: bool} $deleted Data of delete().
	 */
	public static function deletionAnswer(array $deleted): array
	{
		$answer = [
			'deleted' => true,
			'id' => $deleted['id'],
			'name' => $deleted['name'],
		];
		if ($deleted['alreadyDeleted'])
		{
			$answer['already_deleted'] = true;
		}

		return $answer;
	}

	private function checkCreation(int $userId): ?Result
	{
		if (!Feature::isBuilderEnabled())
		{
			return self::builderDisabled();
		}

		$accessController = ($this->accessControllerFactory)($userId);
		if (!$accessController->check(ActionDictionary::ACTION_BIC_ACCESS))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied: ACTION_BIC_ACCESS is required.');
		}
		if (!$accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied: ACTION_BIC_DASHBOARD_EDIT is required.');
		}

		return null;
	}

	/**
	 * Dataset names are unique on the portal. Superset would reject the duplicate later anyway, but checking
	 * up front names the existing id instead of a generic failure. A point lookup by name keeps the cost
	 * independent of the number of datasets; a not-found answer carries errors and lets the creation go on.
	 */
	private static function checkNameIsFree(string $datasetName): ?Result
	{
		$existingResponse = IntegratorFactory::getInstance()->getDatasetByName($datasetName);
		if ($existingResponse->hasErrors())
		{
			return null;
		}

		$existingData = $existingResponse->getData();
		$existingId = is_array($existingData) ? (int)($existingData['id'] ?? 0) : 0;
		if ($existingId <= 0)
		{
			return null;
		}

		return Refusal::error(
			FailureCode::DomainRule,
			"Dataset with name '{$datasetName}' already exists (id={$existingId}). "
			. 'Dataset names must be unique on the portal. '
			. 'Pick a different name or reuse the existing dataset id when creating charts.',
		);
	}

	/**
	 * The checks of both update steps, in the order of update_dataset. Data: `id`, `name`, `columns`.
	 */
	private function inspectUpdate(
		int $datasetId,
		?array $columns,
		Actor $actor,
		?string $sql = null,
		?string $datasetName = null,
	): Result
	{
		$userId = $actor->userId;

		if (!Feature::isBuilderEnabled())
		{
			return self::builderDisabled();
		}

		$accessController = ($this->accessControllerFactory)($userId);
		if (!$accessController->check(ActionDictionary::ACTION_BIC_ACCESS))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied: ACTION_BIC_ACCESS is required.');
		}
		if (!$accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT))
		{
			return Refusal::error(
				FailureCode::AccessDenied,
				'Access denied: ACTION_BIC_DASHBOARD_EDIT is required to update datasets.',
			);
		}

		if ($datasetId <= 0)
		{
			return self::invalidArgument('datasetId is required and must be a positive integer.');
		}

		if ($columns === null && $sql === null && $datasetName === null)
		{
			return self::invalidArgument('Nothing to update: provide columns, sql or datasetName.');
		}
		$normalizedColumns = null;
		if ($columns !== null)
		{
			$normalized = self::normalizeColumns($columns);
			if (!$normalized->isSuccess())
			{
				return $normalized;
			}
			$normalizedColumns = $normalized->getData()['columns'];
		}
		$sql = $sql !== null ? trim($sql) : null;
		if ($sql === '')
		{
			return self::invalidArgument('sql must be a non-empty SELECT query.');
		}
		$datasetName = $datasetName !== null ? trim($datasetName) : null;
		if ($datasetName === '')
		{
			return self::invalidArgument('datasetName must be a non-empty name.');
		}
		if ($datasetName !== null && mb_strlen($datasetName) > self::MAX_DATASET_NAME_LENGTH)
		{
			return self::invalidArgument('datasetName must be at most 250 characters.')
				->setData(['argumentPath' => 'datasetName'])
			;
		}

		$identityResult = $sql !== null ? $this->identity->forWrite($userId) : $this->identity->forRead($userId);
		if (!$identityResult->isSuccess())
		{
			return $identityResult;
		}

		$lookup = (new EntityLookup())->dataset($datasetId, $identityResult->getData()['user']);
		if (!$lookup->isSuccess())
		{
			return $lookup;
		}

		$current = $lookup->getData()['entity'];

		$owned = self::checkOwned($userId, is_array($current['owners'] ?? null) ? $current['owners'] : []);
		if ($owned)
		{
			return $owned;
		}

		$currentName = (string)($current['table_name'] ?? '');
		if ($datasetName === $currentName)
		{
			$datasetName = null;
		}
		if (($sql !== null || $datasetName !== null) && trim((string)($current['sql'] ?? '')) === '')
		{
			$field = $sql !== null ? 'sql' : 'datasetName';

			return self::invalidArgument($field . ' can be changed only for a dataset made from SQL.')
				->setData(['argumentPath' => $field])
			;
		}
		if ($datasetName !== null)
		{
			$taken = self::checkNameIsFree($datasetName);
			if ($taken)
			{
				return $taken;
			}
		}

		return (new Result())->setData([
			'id' => $datasetId,
			'name' => $currentName,
			'columns' => $normalizedColumns,
			'sql' => $sql,
			'oldSql' => (string)($current['sql'] ?? ''),
			'newName' => $datasetName,
			'entity' => $current,
			'user' => $identityResult->getData()['user'],
		]);
	}

	/**
	 * The checks of both deletion steps, in the order of delete_dataset. Data: `name`, `alreadyDeleted`.
	 */
	private function inspectDeletion(int $datasetId, Actor $actor): Result
	{
		$userId = $actor->userId;

		if (!Feature::isBuilderEnabled())
		{
			return self::builderDisabled();
		}

		if ($datasetId <= 0)
		{
			return self::invalidArgument('datasetId is required and must be a positive integer.');
		}

		$accessController = ($this->accessControllerFactory)($userId);
		if (!$accessController->check(ActionDictionary::ACTION_BIC_ACCESS))
		{
			return Refusal::error(FailureCode::AccessDenied, 'Access denied: ACTION_BIC_ACCESS is required.');
		}
		if (!$accessController->check(ActionDictionary::ACTION_BIC_DASHBOARD_EDIT))
		{
			return Refusal::error(
				FailureCode::AccessDenied,
				'Access denied: ACTION_BIC_DASHBOARD_EDIT is required to delete datasets.',
			);
		}

		$identityResult = $this->identity->forRead($userId);
		if (!$identityResult->isSuccess())
		{
			return $identityResult;
		}

		$lookup = (new EntityLookup())->dataset($datasetId, $identityResult->getData()['user']);
		if (!$lookup->isSuccess())
		{
			if ($lookup->getErrors()[0]->getCode() === FailureCode::NotFound->value)
			{
				return (new Result())->setData(['name' => '', 'alreadyDeleted' => true]);
			}

			return $lookup;
		}

		$current = $lookup->getData()['entity'];

		$owned = self::checkOwned($userId, is_array($current['owners'] ?? null) ? $current['owners'] : []);
		if ($owned)
		{
			return $owned;
		}

		return (new Result())->setData([
			'name' => (string)($current['table_name'] ?? ''),
			'alreadyDeleted' => false,
		]);
	}

	/**
	 * Only an owner may modify or delete a dataset. Ownership is compared on CLIENT_ID, the user key shared
	 * by the box and the cloud: the owners of getDatasetById() are already CLIENT_IDs, and the caller's is
	 * resolved from the local link with Superset. A dataset without owners and a caller without the link
	 * are refused alike.
	 *
	 * @param array $datasetOwners Dataset owners as CLIENT_ID strings.
	 */
	private static function checkOwned(int $userId, array $datasetOwners): ?Result
	{
		if (!SupersetOwnership::isOwner($userId, $datasetOwners))
		{
			return Refusal::error(FailureCode::AccessDenied, 'You can modify or delete only datasets you own.');
		}

		return null;
	}

	/**
	 * Data: `columns` as a list of `{name, type}` with the name trimmed and the type upper-cased.
	 */
	private static function normalizeColumns(array $rawColumns): Result
	{
		if (empty($rawColumns))
		{
			return self::invalidArgument('At least one column must be provided.');
		}

		$columns = [];
		foreach ($rawColumns as $rawColumn)
		{
			if (!is_array($rawColumn))
			{
				return self::invalidArgument('Each column must be an object with `name` and `type`.');
			}

			$columnName = trim((string)($rawColumn['name'] ?? ''));
			$columnType = strtoupper(trim((string)($rawColumn['type'] ?? '')));

			if ($columnName === '')
			{
				return self::invalidArgument('Each column must have a non-empty `name`.');
			}
			if (!in_array($columnType, self::ALLOWED_COLUMN_TYPES, true))
			{
				return self::invalidArgument(
					"Unsupported column type '{$columnType}' for column '{$columnName}'. "
					. 'Allowed types: ' . implode(', ', self::ALLOWED_COLUMN_TYPES) . '.'
				);
			}

			$columns[] = [
				'name' => $columnName,
				'type' => $columnType,
			];
		}

		return (new Result())->setData(['columns' => $columns]);
	}

	/**
	 * Built over the limiter the service code holds at the moment of the call, never kept: a limiter
	 * replaced later (tests do it per case) would not reach a budget built earlier.
	 */
	private static function getDestructiveBudget(): DestructiveBudget
	{
		return new DestructiveBudget(ServiceLocator::getInstance()->get(self::LIMITER_SERVICE_CODE));
	}

	private static function deleted(int $datasetId, string $name, bool $alreadyDeleted): Result
	{
		return (new Result())->setData([
			'id' => $datasetId,
			'name' => $name,
			'alreadyDeleted' => $alreadyDeleted,
		]);
	}

	private static function builderDisabled(): Result
	{
		return Refusal::error(FailureCode::FeatureDisabled, 'BI Builder feature is not enabled on this portal.');
	}

	private static function invalidArgument(string $message): Result
	{
		return Refusal::error(FailureCode::InvalidArgument, $message);
	}

	public static function unavailableTableMessage(string $tableName): LocalizableMessage
	{
		return new LocalizableMessage(
			'BICONNECTOR_BUILDER_DATASET_TABLE_UNAVAILABLE',
			['#TABLE_NAME#' => $tableName],
			phraseSrcFile: __FILE__,
		);
	}

	private static function creationFailure(array $errors, array $context, ?array $sourceError = null): Result
	{
		$actAsRefusal = Refusal::actAsFailure($errors, $context);
		if ($actAsRefusal !== null)
		{
			return Refusal::withSourceError($actAsRefusal, $sourceError);
		}
		$rejection = Refusal::requestRejected($errors, $context);
		if ($rejection !== null)
		{
			$tableName = self::missingTableName($rejection->getError()->getMessage(), true);

			$result = $tableName === null
				? $rejection
				: (new Result())->addError(new Error(
					self::unavailableTableMessage($tableName),
					FailureCode::InvalidArgument->value,
				))
			;

			return Refusal::withSourceError($result, $sourceError);
		}

		AiToolsLogger::logWarning($errors, $context);

		$knownTable = $context['source_table'] ?? null;
		if (($sourceError['code'] ?? null) === SourceError::TABLE_NOT_FOUND && is_string($knownTable))
		{
			return Refusal::withSourceError(
				(new Result())
					->addError(new Error(self::unavailableTableMessage($knownTable), FailureCode::Unavailable->value))
					->setData([
						'reason' => self::TABLE_UNAVAILABLE_REASON,
						'tableName' => $knownTable,
						'retryAfter' => self::SQL_FAILURE_RETRY_AFTER,
					]),
				$sourceError,
			);
		}

		foreach ($errors as $error)
		{
			$tableName = self::missingTableName($error->getMessage(), false);
			if ($tableName !== null)
			{
				$result = (new Result())
					->addError(new Error(self::unavailableTableMessage($tableName), FailureCode::Unavailable->value))
					->setData([
						'reason' => self::TABLE_UNAVAILABLE_REASON,
						'tableName' => $tableName,
						'retryAfter' => self::SQL_FAILURE_RETRY_AFTER,
					])
				;

				return Refusal::withSourceError($result, $sourceError);
			}
		}

		$result = Refusal::error(
			FailureCode::Unavailable,
			self::UNAVAILABLE_BI_MESSAGE,
		)->setData(['retryAfter' => self::SQL_FAILURE_RETRY_AFTER]);

		return Refusal::withSourceError($result, $sourceError);
	}

	private static function missingTableName(string $message, bool $requestRejected): ?string
	{
		if (strlen($message) > 500)
		{
			return null;
		}

		if ($requestRejected)
		{
			$pattern = '/\A(?:' . self::MISSING_TABLE_TEXT
				. '|table: Table \[' . self::TABLE_IDENTIFIER . '\] could not be found, '
				. 'please double check your database connection, schema, and table name)\z/';
		}
		else
		{
			$pattern = '/\A(?:trino error: )?TrinoUserError\(type=USER_ERROR, name=TABLE_NOT_FOUND, '
				. 'message="' . self::MISSING_TABLE_TEXT . '"(?:, query_id=[A-Za-z0-9_]+)?\)\z/';
		}

		if (preg_match($pattern, $message, $matches) !== 1)
		{
			return null;
		}

		return $matches[2] ?? $matches[1];
	}
}
