<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Public\Provider;

use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Access\Service\TableGroupMembershipService;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\Access\Table\TableVisibilityService;
use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceDatasetRelationTable;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceSettingsTable;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionError;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\BIConnector\ExternalSource\Dataset\DatasetFieldsPreparation;
use Bitrix\BIConnector\ExternalSource\Dataset\RemoteDatasetPreview;
use Bitrix\BIConnector\ExternalSource\DatasetMetadataReader;
use Bitrix\BIConnector\ExternalSource\RemoteTableCatalog;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\BIConnector\ExternalSource\Source;
use Bitrix\BIConnector\ExternalSource\SourceManager;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\ExternalSource\FieldType;
use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionAccessChecker;
use Bitrix\BIConnector\Internal\Operation\DataConnection\CallerContext;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionAccess;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionArgumentContract;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionSkillCatalog;
use Bitrix\BIConnector\Integration\Superset\SupersetInitializer;
use Bitrix\BIConnector\Internal\Operation\DataConnection\ResourceReference;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DiskCsvFile;
use Bitrix\BIConnector\Internal\Operation\DataConnection\NativeCsvReader;
use Bitrix\BIConnector\Internal\Operation\DataConnection\Manifest;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class DataConnectionProvider
{
	private const LIST_PAGE_SIZE = 20;

	public function __construct(
		private readonly DataConnectionAccess $access = new DataConnectionAccess(),
		private readonly DiskCsvFile $files = new DiskCsvFile(),
		private readonly RemoteTableCatalog $catalog = new RemoteTableCatalog(),
		private readonly RemoteDatasetPreview $preview = new RemoteDatasetPreview(),
		private readonly ?\Closure $instanceStatusReader = null,
		private readonly ?\Closure $instanceWake = null,
		private readonly DataConnectionSkillCatalog $skillCatalog = new DataConnectionSkillCatalog(),
	)
	{
	}

	public function skill(CallerContext $caller, ?string $section, string $language): Result
	{
		$arguments = ['language' => $language] + ($section !== null ? ['section' => $section] : []);
		$valid = DataConnectionArgumentContract::validate('biconnector.connection.skill.get', $arguments, $caller->channel);
		if (!$valid->isSuccess())
		{
			return $valid;
		}
		$allowed = $this->access->checkReadiness($caller);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		if (!in_array($language, DataConnectionSkillCatalog::SHIPPED_LANGUAGES, true))
		{
			$language = 'en';
		}
		$phrases = $this->skillCatalog->ownPhrases($language);
		foreach ($this->skillCatalog->keys() as $key)
		{
			if (!isset($phrases[$key]) || trim($phrases[$key]) === '')
			{
				return $this->unavailable();
			}
		}
		$rules = $phrases[DataConnectionSkillCatalog::RULES];
		$edition = [];
		$sections = [];
		$position = null;
		foreach ($this->skillCatalog->sections() as $item)
		{
			$id = $item['id'];
			$prefix = DataConnectionSkillCatalog::PREFIX . strtoupper($id);
			$summary = $phrases[$prefix . '_SUMMARY'];
			$body = $phrases[$prefix . '_1'];
			if ($section === $id)
			{
				$position = count($edition);
			}
			$edition[] = [$id, $summary, $body];
			$sections[] = ['id' => $id, 'text' => $summary];
		}
		$data = [
			'revision' => substr(hash('sha256', Json::encode([$language, $rules, $edition])), 0, 16),
			'rules' => $rules,
			'sections' => $sections,
		];
		if ($section !== null)
		{
			if ($position === null)
			{
				return $this->unavailable();
			}
			$data['sections'] = [['id' => $section, 'text' => $edition[$position][2]]];
			if ($position + 1 < count($edition))
			{
				$data['next'] = $edition[$position + 1][0];
			}
		}

		return (new Result())->setData($data);
	}

	public function list(CallerContext $caller, ?string $cursor): Result
	{
		$allowed = $this->access->checkReadiness($caller);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$scope = Manifest::bodyHash([$caller->portalKey, $caller->userId, $caller->callerKey, $caller->appId]);
		$position = ['phase' => 0, 'lastId' => 0, 'scopeHash' => $scope];
		if ($cursor !== null)
		{
			try
			{
				$position = Json::decode((new Signer())->unsign($cursor, 'biconnector.data_connection.list'));
			}
			catch (\Bitrix\Main\Security\Sign\BadSignatureException|\Bitrix\Main\ArgumentException)
			{
				return $this->unavailable();
			}
			if (!is_array($position) || array_keys($position) !== ['phase', 'lastId', 'scopeHash']
				|| !is_int($position['phase']) || $position['phase'] < 0 || $position['phase'] > 1
				|| !is_int($position['lastId']) || $position['lastId'] < 0 || $position['scopeHash'] !== $scope)
			{
				return $this->unavailable();
			}
		}
		$data = ['resources' => []];
		$count = 0;
		$last = $position;
		$visibility = new TableVisibilityService($caller->userId);
		for ($phase = $position['phase']; $phase <= 1; $phase++)
		{
			$lastId = $phase === $position['phase'] ? $position['lastId'] : 0;
			do
			{
				$query = match ($phase) {
					0 => ExternalSourceTable::query()->setSelect(['ID'])
						->setFilter(['@TYPE' => ['1c', 'mysql', 'pgsql', 'clickhouse'],
							SourceAccessGuard::getUsableSourceFilter($caller->userId)]),
					1 => ExternalDatasetTable::query()->setSelect(['ID'])->where('TYPE', Type::Csv->value),
				};
				if ($phase === 1 && $visibility->getAllowedTableCodes() !== null)
				{
					$query->whereIn('NAME', $visibility->getAllowedTableCodes() ?: ['']);
				}
				$rows = $query->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(100)->fetchCollection();
				foreach ($rows as $row)
				{
					$lastId = $row->getId();
					$result = $this->get($caller, $phase === 0
						? new ResourceReference('external', sourceId: $lastId)
						: new ResourceReference('dataset', datasetId: $lastId));
					if (!$result->isSuccess())
					{
						continue;
					}
					if ($count === self::LIST_PAGE_SIZE)
					{
						$data['nextCursor'] = (new Signer())->sign(Json::encode($last),
							'biconnector.data_connection.list');
						return (new Result())->setData($data);
					}
					$data['resources'][] = $result->getData();
					$count++;
					$last = ['phase' => $phase, 'lastId' => $lastId, 'scopeHash' => $scope];
				}
			} while (count($rows) === 100);
		}
		return (new Result())->setData($data);
	}

	public function get(CallerContext $caller, ResourceReference $target): Result
	{
		$allowed = $this->access->checkReadiness($caller);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$allowed = $this->access->checkResource($caller, $target);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$reference = $target->toArray();
		$checker = new TableAccessChecker($caller->userId);
		$datasets = [];
		$credentialsSaved = false;
		$level = null;
		if ($target->kind === 'dataset')
		{
			$row = ExternalDatasetTable::query()->setSelect(['ID', 'NAME', 'VERBOSE_NAME', 'TYPE'])
				->where('ID', $target->datasetId)->where('TYPE', Type::Csv->value)->fetchObject();
			if ($row === null || !$checker->canDo(ActionDictionary::ACTION_BIC_TABLE_VIEW, $row->getName()))
			{
				return $this->unavailable();
			}
			$kind = 'csv';
			$title = $row->getVerboseName() ?: $row->getName();
			$datasets[] = $row;
			$executable = true;
		}
		else
		{
			$row = ExternalSourceTable::query()->setSelect(['ID', 'TITLE', 'TYPE', 'CODE', 'ACTIVE'])
				->where('ID', $target->sourceId)->fetchObject();
			if ($row === null || !in_array($row->getType(), ['1c', 'mysql', 'pgsql', 'clickhouse'], true))
			{
				return $this->unavailable();
			}
			$kind = $row->getType() === '1c' ? 'source1c' : $row->getType();
			$title = $row->getTitle();
			$executable = $row->getActive() && $row->getCode() === $row->getType() && match ($kind) {
				'source1c' => SourceManager::is1cConnectionsAvailable(),
				'clickhouse' => SourceManager::isExternalSqlConnectionsAvailable()
					&& SourceManager::isClickhouseConnectionsAvailable(),
				default => SourceManager::isExternalSqlConnectionsAvailable(),
			};
			$relations = ExternalSourceDatasetRelationTable::query()->setSelect(['DATASET_ID'])
				->where('SOURCE_ID', $target->sourceId)->fetchCollection();
			$ids = [];
			foreach ($relations as $relation)
			{
				$ids[] = $relation->getDatasetId();
			}
			if ($ids !== [])
			{
				$query = ExternalDatasetTable::query()->setSelect(['ID', 'NAME'])->whereIn('ID', $ids)
					->setOrder(['ID' => 'ASC']);
				$codes = (new TableVisibilityService($caller->userId))->getAllowedTableCodes();
				if ($codes !== null)
				{
					$query->whereIn('NAME', $codes ?: ['']);
				}
				foreach ($query->fetchCollection() as $dataset)
				{
					if ($checker->canDo(ActionDictionary::ACTION_BIC_TABLE_VIEW, $dataset->getName()))
					{
						$datasets[] = $dataset;
					}
				}
			}
			$level = SourceAccessService::getInstance()->getLevel($target->sourceId, $caller->userId)->value;
			$credentialsSaved = ExternalSourceSettingsTable::query()->setSelect(['ID'])
				->where('SOURCE_ID', $target->sourceId)->where('CODE', 'password')->fetchObject() !== null;
		}
		$datasetIds = [];
		$groups = [];
		foreach ($datasets as $dataset)
		{
			$datasetIds[] = $dataset->getId();
			foreach (TableGroupMembershipService::getGroupIdsByTableCode($dataset->getName()) as $groupId)
			{
				if ($checker->canUseGroup(ActionDictionary::ACTION_BIC_TABLE_VIEW, $groupId))
				{
					$groups[$groupId] = $groupId;
				}
			}
		}
		$data = [
			'resourceRef' => $reference, 'title' => $title, 'kind' => $kind,
			'capabilities' => ['create' => $kind !== 'csv' && $executable, 'schema' => $executable,
				'sample' => $executable, 'verify' => $executable],
			'datasetIds' => $datasetIds, 'visibility' => ['tableGroupIds' => array_values($groups),
				'sourceAccessLevel' => $level, 'private' => false], 'credentialsSaved' => $credentialsSaved,
		];
		if ($kind === 'csv')
		{
			// The title may repeat across datasets; the technical name is unique and is the name from manifest.
			$data['name'] = $datasets[0]->getName();
		}

		return (new Result())->setData($data);
	}

	public function capabilities(CallerContext $caller, ?string $kind, string $language): Result
	{
		$arguments = ['language' => $language];
		if ($kind !== null)
		{
			$arguments['kind'] = $kind;
		}
		$valid = DataConnectionArgumentContract::validate(
			'biconnector.connection.capabilities.get', $arguments, $caller->channel,
		);
		if (!$valid->isSuccess())
		{
			return $valid;
		}
		$allowed = $this->access->checkReadiness($caller);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}

		$status = $this->instanceStatusReader !== null
			? ($this->instanceStatusReader)() : SupersetInitializer::getSupersetStatus();
		$waiting = in_array($status, [SupersetInitializer::SUPERSET_STATUS_LOAD,
			SupersetInitializer::SUPERSET_STATUS_ERROR], true);
		if ($waiting)
		{
			$this->instanceWake !== null
				? ($this->instanceWake)() : SupersetInitializer::initializeOrCheckSupersetStatus();
		}

		$supported = [
			'csv' => true,
			'source1c' => SourceManager::is1cConnectionsAvailable(),
			'mysql' => SourceManager::isExternalSqlConnectionsAvailable(),
			'pgsql' => SourceManager::isExternalSqlConnectionsAvailable(),
			'clickhouse' => SourceManager::isExternalSqlConnectionsAvailable()
				&& SourceManager::isClickhouseConnectionsAvailable(),
		];
		$sourceKinds = [];
		foreach ($supported as $sourceKind => $available)
		{
			$sourceKinds[] = [
				'kind' => $sourceKind,
				'availability' => ['status' => $available ? 'available' : 'unavailable'],
				'capabilities' => ['create' => $sourceKind === 'csv' && $allowed->getData()['externalDataAdd'],
					'schema' => $available, 'sample' => $available, 'verify' => $available],
			];
		}
		$readiness = [
			'supportedPlacement' => ['status' => 'available'],
			'biAccess' => ['status' => $status === SupersetInitializer::SUPERSET_STATUS_READY
				? 'available' : ($waiting ? 'unknown' : 'unavailable')],
			'externalDataAdd' => ['status' => $allowed->getData()['externalDataAdd'] ? 'available' : 'unavailable'],
			'tariff' => ['status' => 'available'],
			'region' => ['status' => $kind === 'source1c' && !$supported['source1c']
				? 'unavailable' : 'available'],
			'sourceKinds' => $sourceKinds,
			'agentAvailability' => ['status' => (new DataConnectionAccessChecker())->isAvailable($caller->userId)
				? 'available' : 'unavailable'],
			'appContext' => ['status' => 'available'],
			'sqlVerification' => ['status' => 'unavailable'],
			'blockedBy' => [],
		];
		foreach ($readiness as $field => $check)
		{
			if ($field === 'sourceKinds')
			{
				if ($kind !== null && !$supported[$kind])
				{
					$readiness['blockedBy'][] = $field;
				}
			}
			elseif ($field !== 'blockedBy' && $check['status'] !== 'available')
			{
				$readiness['blockedBy'][] = $field;
			}
		}
		$data = ['readiness' => $readiness];
		if ($waiting)
		{
			$data['nextAction'] = ['state' => 'waiting_provider'];
		}

		return (new Result())->setData($data);
	}

	public function schema(
		CallerContext $caller, ResourceReference $target, ?string $cursor, ?string $tableId = null,
	): Result
	{
		if ($tableId !== null && ($tableId === '' || $cursor !== null || $target->kind !== 'external'))
		{
			return $this->unavailable();
		}
		if ($target->kind === 'file')
		{
			return $cursor === null ? $this->fileData($caller, $target, null) : $this->unavailable();
		}
		if ($target->kind === 'dataset')
		{
			$allowed = $this->access->checkResource($caller, $target);
			if (!$allowed->isSuccess())
			{
				return $allowed;
			}

			return $this->localSchema($caller, [['datasetId' => $target->datasetId,
				'externalTableId' => 'csv']], 'csv:' . $target->datasetId, $cursor);
		}
		$resolved = $this->resolve($caller, $target);
		if (!$resolved->isSuccess())
		{
			return $resolved;
		}
		if ($tableId !== null)
		{
			$selected = $this->selectedPreview($caller, $resolved->getData(), $tableId);
			if (!$selected->isSuccess())
			{
				return $selected;
			}
			$data = $selected->getData();

			return (new Result())->setData(['tables' => [[
				'externalTableId' => $tableId, 'title' => (string)$data['table']['TITLE'], 'fields' => $data['fields'],
			]]]);
		}
		try
		{
			$list = $this->catalog->search(
				$caller->userId, $resolved->getData()['type'], $resolved->getData()['sourceId'], null,
			);
			if (!$list->isSuccess())
			{
				return $this->unavailable();
			}
			$tables = $list->getData();
			$start = 0;
			if ($cursor !== null)
			{
				$start = null;
				foreach ($tables as $index => $table)
				{
					if (hash_equals($this->cursor($target, (string)$table['ID']), $cursor))
					{
						$start = $index + 1;

						break;
					}
				}
				if ($start === null)
				{
					return $this->unavailable();
				}
			}
			$page = array_map(static fn(array $table): array => [
				'externalTableId' => (string)$table['ID'], 'title' => (string)$table['TITLE'], 'fields' => [],
			], array_slice($tables, $start, 100));
			$data = ['tables' => $page];
			if ($start + count($page) < count($tables))
			{
				$data['nextCursor'] = $this->cursor($target, $page[array_key_last($page)]['externalTableId']);
			}

			return (new Result())->setData($data);
		}
		catch (\Exception $exception)
		{
			return $this->failure($caller, 'schema', $exception);
		}
	}

	public function sample(
		CallerContext $caller, ResourceReference $target, string $tableId, int $limit,
	): Result
	{
		if ($limit < 1 || $limit > 20 || $tableId === '')
		{
			return $this->unavailable();
		}
		if ($target->kind === 'file')
		{
			return $tableId === 'csv' ? $this->fileData($caller, $target, $limit) : $this->unavailable();
		}
		if ($target->kind === 'dataset')
		{
			if ($tableId !== 'csv')
			{
				return $this->unavailable();
			}
			$allowed = $this->access->checkResource($caller, $target);
			if (!$allowed->isSuccess())
			{
				return $allowed;
			}
			$read = (new DatasetMetadataReader())->readWithCsvPreview($caller->userId, $target->datasetId);
			if ($read['status'] !== 'ready')
			{
				return in_array($read['status'], ['missing', 'not_visible'], true)
					? $this->access->denied() : $this->unavailable();
			}
			if ($read['dataset']->getEnumType() !== Type::Csv)
			{
				return $this->access->denied();
			}
			if (($read['previewStatus'] ?? null) !== 'ready')
			{
				return $this->unavailable();
			}
			$indices = [];
			$fields = [];
			foreach ($read['fieldsSettings'] as $index => $field)
			{
				if (!$field['visible'])
				{
					continue;
				}
				if (FieldType::tryFrom($field['type']) === null)
				{
					return $this->unavailable();
				}
				$indices[] = $index;
				$fields[] = ['name' => $field['name'], 'type' => $field['type']]
					+ ($field['description'] !== '' ? ['description' => $field['description']] : []);
			}
			$rows = [];
			if ($fields !== [])
			{
				foreach (array_slice($read['previewRows'], 0, $limit) as $row)
				{
					if (count($row) !== count($read['fieldsSettings']))
					{
						return $this->unavailable();
					}
					$values = [];
					foreach ($indices as $index)
					{
						$value = $row[$index];
						if ($value !== null && !is_scalar($value))
						{
							return $this->unavailable();
						}
						$values[] = $value;
					}
					$rows[] = $values;
				}
			}

			return (new Result())->setData([
				'tableId' => 'csv', 'fields' => $fields, 'rows' => $rows,
				'limitations' => ['completenessKnown' => false, 'acceptedTruncation' => false, 'messages' => []],
			]);
		}

		$resolved = $this->resolve($caller, $target);
		if (!$resolved->isSuccess())
		{
			return $resolved;
		}
		$selected = $this->selectedPreview($caller, $resolved->getData(), $tableId);
		if (!$selected->isSuccess())
		{
			return $selected;
		}
		$data = $selected->getData();

		return (new Result())->setData([
			'tableId' => $tableId,
			'fields' => array_map(static fn(array $field): array => ['name' => $field['externalCode'],
				'type' => $field['type']] + (isset($field['description']) ? ['description' => $field['description']] : []),
				$data['fields']),
			'rows' => array_slice($data['rows'], 0, $limit),
			'limitations' => ['completenessKnown' => false, 'acceptedTruncation' => false, 'messages' => []],
		]);
	}

	private function selectedPreview(CallerContext $caller, array $resolved, string $tableId): Result
	{
		try
		{
			$table = null;
			// A table created after the catalog was cached is looked up by its name, as the interface search does.
			foreach ([null, $tableId] as $searchString)
			{
				$list = $this->catalog->search(
					$caller->userId, $resolved['type'], $resolved['sourceId'], $searchString, $searchString !== null,
				);
				if (!$list->isSuccess())
				{
					return $this->unavailable();
				}
				foreach ($list->getData() as $item)
				{
					if ((string)$item['ID'] === $tableId)
					{
						$table = $item;

						break 2;
					}
				}
			}
			if ($table === null)
			{
				return $this->unavailable();
			}
			$preview = $this->preview->view($caller->userId, $resolved['type']->value, [
				'datasetProperties' => ['name' => $table['DATASET_NAME'] ?? '',
					'externalCode' => $tableId, 'externalName' => $table['TITLE']],
				'fieldsSettings' => [],
				'dataFormats' => DatasetFieldsPreparation::getDefaultDataFormats(),
			], $resolved['sourceId'], true);
			if (!$preview->isSuccess())
			{
				return $this->unavailable();
			}
			$data = $preview->getData();
			$fields = [];
			foreach ($data['headers'] ?? [] as $header)
			{
				$field = ['externalCode' => $header['externalCode'], 'type' => $header['type']->value];
				if (($header['description'] ?? '') !== '')
				{
					$field['description'] = $header['description'];
				}
				$fields[] = $field;
			}
			if ($fields === [])
			{
				return $this->unavailable();
			}
			$codes = array_column($fields, 'externalCode');
			$rows = [];
			foreach ($data['data'] as $row)
			{
				if (count($row) !== count($codes))
				{
					return $this->unavailable();
				}
				$rows[] = array_values($row);
			}

			return (new Result())->setData(['table' => $table, 'fields' => $fields, 'rows' => $rows]);
		}
		catch (\Exception $exception)
		{
			return $this->failure($caller, 'sample', $exception);
		}
	}

	private function localSchema(
		CallerContext $caller, array $targets, string $identity, ?string $cursor,
	): Result
	{
		$start = 0;
		if ($cursor !== null)
		{
			$start = null;
			foreach ($targets as $index => $target)
			{
				if (hash_equals($this->localCursor($identity, $target['datasetId'], $index), $cursor))
				{
					$start = $index + 1;
					break;
				}
			}
			if ($start === null)
			{
				return $this->unavailable();
			}
		}
		$page = [];
		$reader = new DatasetMetadataReader();
		foreach (array_slice($targets, $start, 100) as $target)
		{
			$read = $reader->read($caller->userId, $target['datasetId']);
			if ($read['status'] !== 'ready')
			{
				return in_array($read['status'], ['not_visible', 'missing'], true)
					? $this->access->denied() : $this->unavailable();
			}
			$page[] = ['externalTableId' => $target['externalTableId'],
				'title' => $read['dataset']->getName() ?? '',
				'fields' => array_map(static function (array $field): array {
					$label = trim($field['description']) !== '' ? $field['description'] : $field['name'];

					return ['externalCode' => $field['externalCode'], 'type' => $field['type']]
						+ ($label !== '' ? ['label' => $label] : []);
				}, $read['fieldsSettings']),
			];
		}
		$data = ['tables' => $page];
		if ($start + count($page) < count($targets))
		{
			$last = $start + count($page) - 1;
			$data['nextCursor'] = $this->localCursor($identity, $targets[$last]['datasetId'], $last);
		}

		return (new Result())->setData($data);
	}

	private function localCursor(string $identity, int $datasetId, int $position): string
	{
		return hash('sha256', $identity . ':' . $datasetId . ':' . $position);
	}

	private function fileData(CallerContext $caller, ResourceReference $target, ?int $limit): Result
	{
		$allowed = $this->access->checkAdd($caller);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}

		return $this->files->withCopy($caller, $target->fileReference,
			function (#[\SensitiveParameter] string $path) use ($target, $limit): Result {
				// The preview of the interface is built once: the same read gives both the schema and the rows.
				$inspected = NativeCsvReader::read($path, $target->csv);
				if (!$inspected->isSuccess())
				{
					return $this->unavailable();
				}
				if ($limit === null)
				{
					return (new Result())->setData(['tables' => $inspected->getData()['tables']]);
				}
				$view = $inspected->getData()['view'];
				$fields = [];
				$indices = [];
				foreach ($view['headers'] as $index => $header)
				{
					if (!$header['visible'])
					{
						continue;
					}
					$indices[] = $index;
					$description = $header['description'] ?? '';
					$fields[] = ['name' => $header['name'], 'type' => $header['type']->value]
						+ ($description !== '' ? ['description' => $description] : []);
				}
				$rows = [];
				if ($fields !== [])
				{
					foreach (array_slice($view['data'], 0, $limit) as $row)
					{
						if (count($row) !== count($view['headers']))
						{
							return $this->unavailable();
						}
						$values = [];
						foreach ($indices as $index)
						{
							$value = $row[$index];
							if ($value !== null && !is_scalar($value))
							{
								return $this->unavailable();
							}
							$values[] = $value;
						}
						$rows[] = $values;
					}
				}

				return (new Result())->setData(Json::decode(Json::encode([
					'tableId' => 'csv', 'fields' => $fields, 'rows' => $rows,
					'limitations' => ['completenessKnown' => false, 'acceptedTruncation' => false, 'messages' => []],
				], Json::DEFAULT_OPTIONS)));
			});
	}

	protected function createSource(Type $type, int $sourceId): Source\Base
	{
		return Source\Factory::getSource($type, $sourceId);
	}

	private function resolve(CallerContext $caller, ResourceReference $target): Result
	{
		if ($target->kind !== 'external')
		{
			return $this->unavailable();
		}
		$allowed = $this->access->checkResource($caller, $target);
		if (!$allowed->isSuccess())
		{
			return $allowed;
		}
		$row = ExternalSourceTable::getById($target->sourceId)->fetchObject();
		if ($row === null || !$row->getActive())
		{
			return $this->unavailable();
		}
		$type = Type::tryFrom($row->getType());
		if (
			!in_array($type, [Type::Source1C, Type::Mysql, Type::Pgsql, Type::Clickhouse], true)
			|| $row->getCode() !== $type->value
			|| !in_array($type->value, array_column(SourceManager::getSupportedDatabases(), 'code'), true)
		)
		{
			return $this->unavailable();
		}

		return (new Result())->setData(['type' => $type, 'sourceId' => $target->sourceId]);
	}

	private function cursor(ResourceReference $target, string $tableId): string
	{
		return hash('sha256', $target->sourceId . ':' . $tableId);
	}

	private function failure(CallerContext $caller, string $cause, \Exception $exception): Result
	{
		AiToolsLogger::logErrors([new Error('Native source read failed.')], [
			'correlationId' => $caller->correlationId, 'cause' => $cause, 'exception' => $exception::class,
		]);

		return $this->unavailable()->setData(['status' => 'failed', 'correlationId' => $caller->correlationId]);
	}

	private function unavailable(): Result
	{
		return (new Result())
			->addError(new Error('Connection data is unavailable.', DataConnectionError::ERROR_UNAVAILABLE))
		;
	}
}
