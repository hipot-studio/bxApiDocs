<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\Configuration\DataTimezone;
use Bitrix\BIConnector\ExternalSource\Dataset\ExternalDatasetCreate;
use Bitrix\BIConnector\ExternalSource\Dataset\DatasetFieldsPreparation;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSource;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\ExternalSource\SupersetServiceIntegration;
use Bitrix\BIConnector\LimitManager;
use Bitrix\BIConnector\Manager;
use Bitrix\BIConnector\Public\Provider\DataConnectionProvider;
use Bitrix\BIConnector\Services\ApacheSuperset;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\TimeSigner;
use Bitrix\Main\Web\Json;

final class NativeConnectionOperations
{
	private const MANIFEST_SALT = 'biconnector.data_connection.manifest';

	public function __construct(
		private readonly DataConnectionProvider $provider = new DataConnectionProvider(),
		private readonly DataConnectionAccess $access = new DataConnectionAccess(),
		private readonly DiskCsvFile $files = new DiskCsvFile(),
	)
	{
	}

	public function prepareExternal(
		CallerContext $caller, ResourceReference $target, Manifest $manifest, array $tableGroupIds,
	): Result
	{
		if ($target->kind !== 'external')
		{
			return $this->refused();
		}
		$allowed = $this->checkExternal($caller, $target->sourceId, $tableGroupIds);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$schema = $this->readSchema($caller, $target, $manifest->tables);
		if (!$schema->isSuccess())
		{
			return $schema;
		}
		$tables = $schema->getData()['tables'];
		$normalized = $manifest->normalize($tables, $this->nameTaken($caller));
		if (!$normalized->isSuccess())
		{
			return $normalized;
		}
		sort($tableGroupIds, SORT_NUMERIC);
		$manifest = new Manifest($normalized->getData()['tables'], $manifest->acceptedTruncation);
		$limitations = $this->externalLimitations();
		$resourceRef = ['kind' => 'external', 'sourceId' => $target->sourceId];
		$signature = $this->manifestSignature($caller, $resourceRef, $tableGroupIds, $limitations,
			$manifest->acceptedTruncation, $manifest->hash($tableGroupIds, $limitations, Manifest::bodyHash($tables)));

		return (new Result())->setData([
			'manifestHash' => $this->signManifest($signature),
			'manifest' => ['tables' => $manifest->tables, 'acceptedTruncation' => $manifest->acceptedTruncation],
			'tableGroupIds' => $tableGroupIds, 'limitations' => $limitations, 'resourceRef' => $resourceRef,
		]);
	}

	public function applyExternal(
		CallerContext $caller, ResourceReference $target, Manifest $manifest, string $manifestHash,
		array $tableGroupIds,
	): Result
	{
		sort($tableGroupIds, SORT_NUMERIC);
		$resourceRef = ['kind' => $target->kind, 'sourceId' => $target->sourceId];
		$signed = $this->unsignManifest($manifestHash);
		if (
			$target->kind !== 'external' || $signed === null
			|| ($signed['owner'] ?? null) !== self::ownerHash($caller)
			|| ($signed['resourceRef'] ?? null) !== $resourceRef || ($signed['tableGroupIds'] ?? null) !== $tableGroupIds
		)
		{
			return $this->refused();
		}
		$allowed = $this->checkExternal($caller, $target->sourceId, $tableGroupIds);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$schema = $this->readSchema($caller, $target, $manifest->tables);
		if (!$schema->isSuccess())
		{
			return $this->refused();
		}
		$schema = $schema->getData();
		$limitations = $this->externalLimitations();
		$expected = $this->manifestSignature($caller, $resourceRef, $tableGroupIds, $limitations,
			$manifest->acceptedTruncation,
			$manifest->hash($tableGroupIds, $limitations, Manifest::bodyHash($schema['tables'])));
		if ($signed !== $expected)
		{
			return $this->refused();
		}
		$source = ExternalSourceTable::getById($target->sourceId)->fetchObject();
		$datasetIds = [];
		foreach ($manifest->tables as $table)
		{
			$step = $this->createExternalDataset($caller, $target, $source, $table, $tableGroupIds,
				$schema['hashes'][(string)$table['externalTableId']]);
			if (!$step->isSuccess())
			{
				return $datasetIds === [] ? $step
					: $step->setData(['createdDatasetIds' => $datasetIds, 'correlationId' => $caller->correlationId]);
			}
			$datasetIds[] = (int)$step->getData()['id'];
		}

		return (new Result())->setData([
			'datasetIds' => $datasetIds, 'resourceRef' => $resourceRef, 'limitations' => $limitations,
			'acceptedTruncation' => $manifest->acceptedTruncation, 'correlationId' => $caller->correlationId,
		]);
	}

	private function createExternalDataset(
		CallerContext $caller, ResourceReference $target, ExternalSource $source, array $table, array $groups,
		string $schemaHash,
	): Result
	{
		try
		{
			// Each step rereads only its own table: the schema may change after the check before the loop.
			$current = $this->readTableSchema($caller, $target, (string)$table['externalTableId']);
			if (!$current->isSuccess() || !hash_equals($schemaHash, Manifest::bodyHash($current->getData())))
			{
				return $this->refused();
			}
			// The form shows the source table by its title, so the rechecked title is kept as in the interface.
			$title = (string)($current->getData()[0]['title'] ?? '');
			$result = (new ExternalDatasetCreate())->create($caller->userId, $source->getType(),
				$this->buildRawUiFields($table, $title), $source->getId(), $groups);
		}
		catch (\Exception $exception)
		{
			AiToolsLogger::logErrors([new Error('Data connection apply step failed.')], [
				'correlationId' => $caller->correlationId, 'cause' => 'apply', 'exception' => $exception::class,
			]);

			return $this->refused();
		}

		return $result->isSuccess() ? $result : $this->createRefusal($table, $result);
	}

	public function prepareFile(
		CallerContext $caller, ResourceReference $target, Manifest $manifest, array $tableGroupIds,
	): Result
	{
		if ($target->kind !== 'file')
		{
			return $this->refused();
		}
		$allowed = $this->checkFile($caller, $tableGroupIds);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		sort($tableGroupIds, SORT_NUMERIC);

		return $this->files->withCopy($caller, $target->fileReference,
			function (#[\SensitiveParameter] string $path, string $fileHash) use (
				$caller, $target, $manifest, $tableGroupIds,
			): Result {
				$inspected = NativeCsvReader::inspect($path, $target->csv);
				if (!$inspected->isSuccess())
				{
					return $inspected;
				}
				$input = $inspected->getData();
				$normalized = $manifest->normalize($input['tables'], $this->nameTaken($caller), true);
				if (!$normalized->isSuccess())
				{
					return $normalized;
				}
				$prepared = new Manifest($normalized->getData()['tables'], $manifest->acceptedTruncation);
				$validated = NativeCsvReader::validate($path, $input['csv'], $prepared->tables[0]);
				if (!$validated->isSuccess())
				{
					return $validated;
				}
				$limitations = $this->fileLimitations($input);
				$signature = $this->manifestSignature($caller, $target->toArray(), $tableGroupIds, $limitations,
					$prepared->acceptedTruncation,
					$prepared->hash($tableGroupIds, $limitations, $this->fileFingerprint($input, $fileHash)));

				return (new Result())->setData([
					'manifestHash' => $this->signManifest($signature),
					'manifest' => ['tables' => $prepared->tables, 'acceptedTruncation' => $prepared->acceptedTruncation],
					'tableGroupIds' => $tableGroupIds, 'limitations' => $limitations,
					'resourceRef' => $target->toArray(),
				]);
			});
	}

	public function applyFile(
		CallerContext $caller, ResourceReference $target, Manifest $manifest, string $manifestHash,
		array $tableGroupIds,
	): Result
	{
		sort($tableGroupIds, SORT_NUMERIC);
		$signed = $this->unsignManifest($manifestHash);
		if (
			$target->kind !== 'file' || $signed === null || count($manifest->tables) !== 1
			|| ($signed['owner'] ?? null) !== self::ownerHash($caller)
			|| ($signed['resourceRef'] ?? null) !== DataConnectionArgumentContract::canonicalize($target->toArray())
			|| ($signed['tableGroupIds'] ?? null) !== $tableGroupIds
		)
		{
			return $this->refused();
		}
		$allowed = $this->checkFile($caller, $tableGroupIds);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		// The import is committed outside of a caller transaction, as in the interface.
		if (Application::getConnection()->isTransactionActive())
		{
			return $this->refused();
		}
		$limitations = null;
		$created = $this->files->withCopy($caller, $target->fileReference,
			function (#[\SensitiveParameter] string $path, string $fileHash) use (
				$caller, $target, $manifest, $tableGroupIds, $signed, &$limitations,
			): Result {
				$inspected = NativeCsvReader::inspect($path, $target->csv);
				if (!$inspected->isSuccess())
				{
					return $this->refused();
				}
				$input = $inspected->getData();
				$limitations = $this->fileLimitations($input);
				$table = $manifest->tables[0];
				$expected = $this->manifestSignature($caller, $target->toArray(), $tableGroupIds, $limitations,
					$manifest->acceptedTruncation,
					$manifest->hash($tableGroupIds, $limitations, $this->fileFingerprint($input, $fileHash)));
				if ($signed !== $expected || !Manifest::matchesCsvFields($table['fields'], $input['tables'][0]['fields']))
				{
					return $this->refused();
				}
				$limit = $limitations['rowLimit'];
				if ($limit > 0 && $input['rowCount'] > $limit && !$manifest->acceptedTruncation)
				{
					return $this->refused();
				}
				$valid = NativeCsvReader::validate($path, $input['csv'], $table);
				if (!$valid->isSuccess())
				{
					return $valid;
				}

				return $this->createCsvDataset($caller, $table, $tableGroupIds, ['path' => $path] + $input['csv']);
			});
		if (!$created->isSuccess())
		{
			return $created;
		}
		$id = $created->getData()['id'];

		return (new Result())->setData([
			'datasetIds' => [$id], 'resourceRef' => ['kind' => 'dataset', 'datasetId' => $id],
			'limitations' => $limitations, 'acceptedTruncation' => $manifest->acceptedTruncation,
			'correlationId' => $caller->correlationId,
		]);
	}

	private function createCsvDataset(
		CallerContext $caller, array $table, array $groups, #[\SensitiveParameter] array $file,
	): Result
	{
		$datasetId = null;
		$result = (new ExternalDatasetCreate())->create($caller->userId, 'csv', $this->buildRawUiFields($table), null,
			$groups, static function (int $id) use (&$datasetId): void {
				$datasetId = $id;
			}, $file);
		if ($result->isSuccess())
		{
			return (new Result())->setData(['id' => (int)$result->getData()['id']]);
		}
		$error = $result->getErrors()[0];
		if ($datasetId !== null && in_array($error->getCode(), ['IMPORT_ERROR', 'IMPORT_ERROR_EXCEPTION'], true))
		{
			// The dataset stays as in the interface; the agent learns it and does not create it again.
			return (new Result())
				->addError(new UserFacingError($error->getMessage(), 'IMPORT_ERROR'))
				->setData(['createdDatasetIds' => [$datasetId], 'correlationId' => $caller->correlationId])
			;
		}

		return $this->createRefusal($table, $result);
	}

	private function createRefusal(array $table, Result $result): Result
	{
		$error = $result->getErrors()[0];
		if (!$error instanceof UserFacingError)
		{
			return $this->refused();
		}
		// The shared preparation reports a table already known to BI without a code; the agent gets a name conflict.
		if ((string)$error->getCode() === '0' || $error->getCode() === '')
		{
			if (in_array($table['name'], SupersetServiceIntegration::getTableList(), true))
			{
				return (new Result())->addError(new UserFacingError($error->getMessage(), 'DATASET_ALREADY_EXIST'));
			}
		}

		return $result;
	}

	private function buildRawUiFields(array $table, ?string $externalName = null): array
	{
		return [
			'datasetProperties' => [
				'name' => $table['name'], 'verboseName' => $table['verboseName'],
				'description' => $table['description'], 'externalCode' => $table['externalTableId'],
			] + ($externalName !== null ? ['externalName' => $externalName] : []),
			'fieldsSettings' => array_map(
				// the short label of the agent is kept as the field description
				static fn(array $field): array => array_key_exists('label', $field)
					? ['description' => $field['label']] + $field : $field,
				$table['fields'],
			),
			'dataFormats' => array_column($table['formats'], 'format', 'type')
				+ DatasetFieldsPreparation::getDefaultDataFormats(),
		];
	}

	private function checkExternal(CallerContext $caller, int $sourceId, array $groups): Result
	{
		foreach ([
			fn(): Result => $this->access->checkReadiness($caller),
			fn(): Result => $this->access->checkUse($caller, $sourceId),
			fn(): Result => $this->access->checkGroups($caller, $groups),
		] as $check)
		{
			$allowed = $check();
			if (!$allowed->isSuccess())
			{
				return $allowed;
			}
		}

		return new Result();
	}

	private function checkFile(CallerContext $caller, array $groups): Result
	{
		foreach ([
			fn(): Result => $this->access->checkReadiness($caller),
			fn(): Result => $this->access->checkAdd($caller),
			fn(): Result => $this->access->checkGroups($caller, $groups),
		] as $check)
		{
			$allowed = $check();
			if (!$allowed->isSuccess())
			{
				return $allowed;
			}
		}

		return new Result();
	}

	private function nameTaken(CallerContext $caller): \Closure
	{
		$checker = new TableAccessChecker($caller->userId);
		$systemNames = SupersetServiceIntegration::getTableList();

		return static fn(string $name): bool => in_array($name, $systemNames, true)
			|| ExternalDatasetTable::getCount(['=NAME' => $name]) > 0 || !$checker->canTakeTableCode($name)
		;
	}

	private function fileLimitations(array $input): array
	{
		return $this->externalLimitations() + ['sourceCount' => $input['rowCount']];
	}

	/**
	 * The inspected schema, row count and parsing settings together with the hash of the very bytes read.
	 */
	private function fileFingerprint(array $input, string $fileHash): string
	{
		return Manifest::bodyHash([
			'tables' => $input['tables'], 'rowCount' => $input['rowCount'], 'csv' => $input['csv'],
			'fileHash' => $fileHash,
		]);
	}

	private function externalLimitations(): array
	{
		// BI Builder reads datasets through the Superset service, which has a row limit of its own.
		$service = Manager::getInstance()->createService(ApacheSuperset::getServiceId());
		$rowLimit = $service === null ? 0 : LimitManager::getInstance()->setService($service)->getLimit();

		return ['rowLimit' => $rowLimit, 'completeness' => 'unknown'];
	}

	private static function ownerHash(CallerContext $caller): string
	{
		return Manifest::bodyHash([$caller->portalKey, $caller->userId, $caller->callerKey, $caller->appId]);
	}

	private function manifestSignature(
		CallerContext $caller, array $resourceRef, array $groups, array $limitations, bool $acceptedTruncation,
		string $hash,
	): array
	{
		return DataConnectionArgumentContract::canonicalize([
			'owner' => self::ownerHash($caller), 'resourceRef' => $resourceRef, 'manifestHash' => $hash,
			'tableGroupIds' => $groups, 'limitations' => $limitations, 'acceptedTruncation' => $acceptedTruncation,
			// Date and time values without an offset are imported in the time zone of the BI settings.
			'timezone' => DataTimezone::getTimezone(),
		]);
	}

	private function signManifest(array $signature): string
	{
		return (new TimeSigner())->sign(Json::encode($signature), '+1 day', self::MANIFEST_SALT);
	}

	private function unsignManifest(string $manifestHash): ?array
	{
		try
		{
			$signed = Json::decode((new TimeSigner())->unsign($manifestHash, self::MANIFEST_SALT));
		}
		catch (BadSignatureException|ArgumentException)
		{
			return null;
		}

		return is_array($signed) ? DataConnectionArgumentContract::canonicalize($signed) : null;
	}

	private function tableIds(array $selectedTables): array
	{
		$ids = array_values(array_unique(array_map('strval', array_column($selectedTables, 'externalTableId'))));
		sort($ids, SORT_STRING);

		return $ids;
	}

	private function readTableSchema(CallerContext $caller, ResourceReference $reference, string $id): Result
	{
		$page = $this->provider->schema($caller, $reference, null, $id);

		return $page->isSuccess() ? (new Result())->setData($page->getData()['tables']) : $page;
	}

	private function readSchema(CallerContext $caller, ResourceReference $reference, array $selectedTables): Result
	{
		$tables = [];
		$hashes = [];
		foreach ($this->tableIds($selectedTables) as $id)
		{
			$page = $this->readTableSchema($caller, $reference, $id);
			if (!$page->isSuccess())
			{
				return $page;
			}
			$hashes[$id] = Manifest::bodyHash($page->getData());
			array_push($tables, ...$page->getData());
		}

		return (new Result())->setData(['tables' => $tables, 'hashes' => $hashes]);
	}

	private function refused(): Result
	{
		return (new Result())
			->addError(new Error('Connection manifest is unavailable.', DataConnectionError::ERROR_CONFLICT))
		;
	}
}
