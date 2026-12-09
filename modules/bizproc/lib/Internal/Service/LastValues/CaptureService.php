<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\Document\ValueCollection;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Config\LastValues;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Internal\Model\LastValues\WorkflowLastValuesTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Psr\Log\LoggerInterface;

/**
 * Captures accepted trigger events in two stages, and keeps terminal snapshots for classic workflows.
 * The document belongs to the acceptance ID; publishing outputs never rereads or replaces that input.
 */
class CaptureService
{
	private const LOGGER_ID = 'bizproc.last_values';

	private const TEMPLATE_VERSIONS_LIMIT = 256;
	private const SCHEMA_FORMAT = 2;

	/**
	 * Template versions read within the process, null for a template that is not captured at all. A capture
	 * that follows a template resave in the same process stores the previous version key, and the reader
	 * discards such a snapshot as outdated - but it never overwrites a snapshot already stored for a newer
	 * version. The map is dropped as a whole once it outgrows the limit, so a long-lived process does not
	 * keep a version of every template that has passed through it.
	 *
	 * @var array<int, DateTime|null>
	 */
	private static array $templateVersions = [];

	/** @var array<int, array{modified: int, executableHash: string}> */
	private static array $executableHashes = [];

	private LastValues $config;
	private ?ValuesCollector $collector;
	private ?LoggerInterface $logger = null;
	private readonly \Closure $readDocument;

	public function __construct(?LastValues $config = null, ?ValuesCollector $collector = null,
		?\Closure $readDocument = null)
	{
		$this->config = $config ?? new LastValues();
		$this->collector = $collector;
		$this->readDocument = $readDocument ?? static fn(array $id, array $type, array $fields) =>
			(new \CBPDocumentService())->getDocument($id, $type, $fields);
	}

	/** Reserves the acceptance order before reading the historical input. Never throws into the starter. */
	public function beginAcceptedEvent(int $templateId, string $blockId, array $sourceId, array $schema,
		array $version, bool $supersede = true): ?LastValuesContext
	{
		$id = null;
		try
		{
			if (!$this->config->isEarlyCaptureEnabled() || $templateId <= 0 || $blockId === ''
				|| strlen($blockId) > 255 || !$this->isCompleteDocumentId($sourceId)
				|| !$this->isCompleteDocumentId($schema['documentType'] ?? [])
				|| $sourceId[0] !== $schema['documentType'][0] || $sourceId[1] !== $schema['documentType'][1]
				|| !($version['modified'] ?? null) instanceof DateTime
				|| !preg_match('/^[a-f0-9]{64}$/D', (string)($version['executableHash'] ?? ''))
				|| (string)($version['workflowId'] ?? '') === '' || strlen($version['workflowId']) > 32)
			{
				return null;
			}

			$context = new LastValuesContext($templateId, $version['modified']->getTimestamp(),
				$version['executableHash']);
			if (!$this->isCurrentVersion($context))
			{
				return null;
			}

			$createProperties = array_diff_key($schema['replayCreateProperties'] ?? [],
				array_flip($schema['notReplayableCreateFields'] ?? []));
			$storedSchema = [
				'schemaHash' => $schema['schemaHash'], 'documentType' => $schema['documentType'],
				'returnProperties' => $this->compactTypes($schema['replayReturnProperties'] ?? []),
				'format' => self::SCHEMA_FORMAT,
				'captured' => [
					'document' => array_map('strval', array_keys($createProperties)),
					'trigger' => array_map('strval', array_keys($schema['replayReturnProperties'] ?? [])),
				],
			];
			$schemaData = Json::encode($storedSchema);
			$fitsRecord = strlen($schemaData) + strlen('{}') * 3 <= $this->config->getSnapshotSizeLimit();

			$now = new DateTime();
			$result = WorkflowLastValuesTable::add([
				'TEMPLATE_ID' => $templateId, 'BLOCK_ID' => $blockId,
				'VERSION_KEY' => $version['modified'], 'VERSION_HASH' => $context->executableHash,
				'CAPTURE_KIND' => 'trigger', 'CAPTURE_STATE' => $fitsRecord ? 'pending' : 'failed',
				'WORKFLOW_ID' => $version['workflowId'], 'MODULE_ID' => (string)$sourceId[0],
				'ENTITY' => (string)$sourceId[1], 'DOCUMENT_ID' => (string)$sourceId[2],
				'TRIGGERED_AT' => $now, 'UPDATED_AT' => $now,
				'STATUS' => \CBPWorkflowStatus::Running, 'VALUES_DATA' => '{}',
			]);
			if (!$result->isSuccess())
			{
				return null;
			}

			$id = (int)$result->getId();
			$context = $context->withEvent($blockId, $id, $version['workflowId']);
			if (!$fitsRecord)
			{
				$this->pruneEvents($context, $blockId, 'pending');

				return null;
			}
			$document = [];
			if (($schema['needsDocument'] ?? true) && $createProperties !== [])
			{
				$valuesClass = $schema['createValuesClass'] ?? null;
				$document = $valuesClass !== null
					? $valuesClass::getTestRunDocumentValues($schema['documentType'], $sourceId)
					: ($this->readDocument)($sourceId, $schema['documentType'], array_keys($createProperties))
				;
				if ($document instanceof ValueCollection)
				{
					$values = [];
					foreach (array_keys($createProperties) as $name)
					{
						if ($document->offsetExists($name))
						{
							$values[$name] = $document->offsetGet($name);
						}
					}
					$document = $values;
				}
				if (!is_array($document))
				{
					throw new \UnexpectedValueException('Source document is unavailable');
				}
			}
			$input = $this->getCollector()->collectReplay($document, $createProperties);
			$omitted = [
				'document' => $this->describeOmissions($input, $schema['createProperties'] ?? [], $createProperties),
				'trigger' => $this->describeOmissions(['omitted' => [], 'totalCount' => 0],
					$schema['returnProperties'] ?? [], $schema['replayReturnProperties'] ?? []),
			];
			$documentData = $this->fitReplay($input['values'], $createProperties, $omitted, 'document',
				strlen($schemaData) + strlen('{}') * 2);
			$fields = ['DOCUMENT_DATA' => $documentData, 'SCHEMA_DATA' => $schemaData,
				'OMITTED_DATA' => Json::encode($this->boundOmissions($omitted))];
			if (!$this->isCurrentVersion($context)
				|| WorkflowLastValuesTable::updateByFilter($this->eventFilter($context, $blockId), $fields) === 0)
			{
				$this->failEvent($context, $blockId);
				return null;
			}
			if (!$this->isCurrentVersion($context))
			{
				$this->discard($context);
				return null;
			}
			if ($supersede)
			{
				$this->pruneEvents($context, $blockId, 'pending');
			}

			return $context;
		}
		catch (\Throwable)
		{
			if ($id !== null)
			{
				try
				{
					$this->failEvent($context, $blockId);
					$this->pruneEvents($context, $blockId, 'pending');
				}
				catch (\Throwable)
				{
					// A failed derived capture must not fail the accepted production event.
				}
			}
			return null;
		}
	}

	/** Publishes the frozen pair before children execute; it never reads the live document. */
	public function complete(\CBPActivity $trigger): void
	{
		try
		{
			if (!$this->config->isEarlyCaptureEnabled() || !$this->isProductionRun($trigger))
			{
				return;
			}
			$context = $trigger->getLastValuesContext();
			$blockId = $trigger->getName();
			$event = $context?->getEvent($blockId);
			if (!$context instanceof LastValuesContext || !$event
				|| $context->templateId !== (int)$trigger->getWorkflowTemplateId()
				|| $event['workflowId'] !== (string)$trigger->getWorkflowInstanceId()
				|| !$this->isCurrentVersion($context))
			{
				return;
			}

			$row = WorkflowLastValuesTable::getList([
				'select' => ['TRIGGERED_AT', 'DOCUMENT_DATA', 'SCHEMA_DATA', 'OMITTED_DATA'],
				'filter' => $this->eventFilter($context, $blockId), 'limit' => 1,
			])->fetch();
			if (!$row || $row['DOCUMENT_DATA'] === null || $row['SCHEMA_DATA'] === null)
			{
				return;
			}
			if ($this->getTimestamp($row['TRIGGERED_AT']) < time() - $this->config->getPendingTtl())
			{
				$this->failEvent($context, $blockId);
				return;
			}

			$schema = Json::decode($row['SCHEMA_DATA']);
			$raw = [];
			foreach ($schema['returnProperties'] as $name => $property)
			{
				if ($trigger->isPropertyExists($name))
				{
					$raw[$name] = $trigger->{$name};
				}
			}
			$output = $this->getCollector()->collectReplay($raw, $schema['returnProperties']);
			$omitted = Json::decode($row['OMITTED_DATA']);
			$extra = $this->describeOmissions($output, $schema['returnProperties'], $schema['returnProperties']);
			$omitted['trigger']['fields'] = [...$omitted['trigger']['fields'], ...$extra['fields']];
			$omitted['trigger']['totalCount'] += $extra['totalCount'];
			$triggerData = $this->fitReplay($output['values'], $schema['returnProperties'], $omitted, 'trigger',
				strlen($row['DOCUMENT_DATA']) + strlen($row['SCHEMA_DATA']) + strlen('{}'));
			$omittedData = Json::encode($this->boundOmissions($omitted));
			$inspectorBudget = $this->config->getSnapshotSizeLimit() - strlen($row['DOCUMENT_DATA'])
				- strlen($row['SCHEMA_DATA']) - strlen($triggerData) - strlen($omittedData);
			$inspector = $this->getCollector()->collectAtTrigger($trigger);
			$inspectorData = Json::encode($inspector);
			if (strlen($inspectorData) > $inspectorBudget)
			{
				$inspectorData = $this->getCollector()->shrink($inspector, $inspectorBudget);
			}
			$fields = [
				'DOCUMENT_DATA' => $row['DOCUMENT_DATA'], 'SCHEMA_DATA' => $row['SCHEMA_DATA'],
				'TRIGGER_VALUES_DATA' => $triggerData, 'OMITTED_DATA' => $omittedData,
				'VALUES_DATA' => $inspectorData,
				'CAPTURE_STATE' => 'ready', 'UPDATED_AT' => new DateTime(),
			];
			$this->assertPayloadFits($fields);
			if ($this->isCurrentVersion($context) && $this->isProductionRun($trigger))
			{
				$published = WorkflowLastValuesTable::updateByFilter($this->eventFilter($context, $blockId), $fields);
				if (!$this->isCurrentVersion($context))
				{
					$this->discard($context);
					return;
				}
				if ($published > 0)
				{
					$this->pruneEvents($context, $blockId, 'ready');
				}
			}
		}
		catch (\Throwable)
		{
			if (isset($context, $blockId) && $context instanceof LastValuesContext)
			{
				try
				{
					$this->failEvent($context, $blockId);
				}
				catch (\Throwable)
				{
					// Failure of derived data must not affect the native trigger.
				}
			}
		}
	}

	/** Invalidates a rejected start without exposing the preceding ready event of the same version. */
	public function discard(LastValuesContext $context): void
	{
		foreach ($context->getEvents() as $blockId => $event)
		{
			try
			{
				$filter = $this->eventFilter($context, $blockId);
				if ($this->isCurrentVersion($context))
				{
					if (WorkflowLastValuesTable::updateByFilter($filter,
						['CAPTURE_STATE' => 'failed', 'UPDATED_AT' => new DateTime()]) > 0)
					{
						$this->pruneEvents($context, $blockId, 'pending');
					}
				}
				else
				{
					unset($filter['=CAPTURE_STATE']);
					WorkflowLastValuesTable::deleteByFilter($filter);
				}
			}
			catch (\Throwable)
			{
				// Discarding a derived capture must not affect the workflow start.
			}
		}
	}

	/** Lets the events bound to the actual workflow replace the preceding unfinished events of their version. */
	public function supersede(LastValuesContext $accepted): void
	{
		foreach (array_keys($accepted->getEvents()) as $blockId)
		{
			try
			{
				$this->pruneEvents($accepted, (string)$blockId, 'pending');
			}
			catch (\Throwable)
			{
				// Pruning a derived capture must not affect the workflow start.
			}
		}
	}

	/** Removes the reservation of an event executed by another version, so the latest ready event stays visible. */
	public function dropEvents(LastValuesContext $accepted): void
	{
		foreach ($accepted->getEvents() as $blockId => $event)
		{
			try
			{
				WorkflowLastValuesTable::deleteByFilter([
					'=ID' => $event['id'], '=TEMPLATE_ID' => $accepted->templateId, '=BLOCK_ID' => $blockId,
					'=WORKFLOW_ID' => $event['workflowId'], '=CAPTURE_STATE' => 'pending',
				]);
			}
			catch (\Throwable)
			{
				// Dropping a derived capture must not affect the workflow start.
			}
		}
	}

	private function isProductionRun(\CBPActivity $activity): bool
	{
		return $activity->getTestRunContext() === null && !$activity->workflow?->isDebug()
			&& !$activity->workflow?->isAbandoned();
	}

	public static function forgetTemplateVersion(int $templateId): void
	{
		unset(self::$executableHashes[$templateId]);
	}

	private function isCurrentVersion(LastValuesContext $context): bool
	{
		$stamp = WorkflowTemplateTable::getList([
			'select' => ['MODIFIED', 'SYSTEM_CODE'], 'filter' => ['=ID' => $context->templateId], 'limit' => 1,
		])->fetch();
		if (!$stamp || (string)($stamp['SYSTEM_CODE'] ?? '') !== '' || !$stamp['MODIFIED'] instanceof DateTime
			|| $stamp['MODIFIED']->getTimestamp() !== $context->modified)
		{
			return false;
		}

		return self::getExecutableHash($context->templateId, $context->modified) === $context->executableHash;
	}

	public static function getExecutableHash(int $templateId, int $modified): ?string
	{
		$known = self::$executableHashes[$templateId] ?? null;
		if ($known !== null && $known['modified'] === $modified)
		{
			return $known['executableHash'];
		}
		$template = WorkflowTemplateTable::getList([
			'select' => ['MODIFIED', 'TEMPLATE', 'VARIABLES', 'PARAMETERS', 'CONSTANTS'],
			'filter' => ['=ID' => $templateId], 'limit' => 1,
		])->fetch();
		$version = $template ? TriggerContextResolver::describeVersion($template) : null;
		if ($version === null || $version['modified']->getTimestamp() !== $modified)
		{
			return null;
		}
		if (count(self::$executableHashes) >= self::TEMPLATE_VERSIONS_LIMIT)
		{
			self::$executableHashes = [];
		}
		self::$executableHashes[$templateId] = ['modified' => $modified,
			'executableHash' => $version['executableHash']];

		return $version['executableHash'];
	}

	private function eventFilter(LastValuesContext $context, string $blockId): array
	{
		$event = $context->getEvent($blockId);
		return ['=ID' => $event['id'], '=TEMPLATE_ID' => $context->templateId, '=BLOCK_ID' => $blockId,
			'=WORKFLOW_ID' => $event['workflowId'], '=VERSION_KEY' => DateTime::createFromTimestamp($context->modified),
			'=VERSION_HASH' => $context->executableHash, '=CAPTURE_KIND' => 'trigger', '=CAPTURE_STATE' => 'pending'];
	}

	private function failEvent(LastValuesContext $context, string $blockId): void
	{
		WorkflowLastValuesTable::updateByFilter($this->eventFilter($context, $blockId),
			['CAPTURE_STATE' => 'failed', 'UPDATED_AT' => new DateTime()]);
	}

	/** @param 'ready'|'pending' $group */
	private function pruneEvents(LastValuesContext $context, string $blockId, string $group): void
	{
		WorkflowLastValuesTable::deleteByFilter([
			'=TEMPLATE_ID' => $context->templateId, '=BLOCK_ID' => $blockId,
			'=VERSION_HASH' => $context->executableHash,
			'=VERSION_KEY' => DateTime::createFromTimestamp($context->modified), '=CAPTURE_KIND' => 'trigger',
			($group === 'ready' ? '=CAPTURE_STATE' : '!=CAPTURE_STATE') => 'ready',
			'<ID' => $context->getEvent($blockId)['id'],
		]);
	}

	/** Field forms are rendered from the actual describe; the schema hash alone guards compatibility. */
	private function compactTypes(array $properties): array
	{
		$types = [];
		foreach ($properties as $name => $property)
		{
			$types[$name] = array_intersect_key(FieldType::normalizeProperty($property),
				array_flip(['Type', 'BaseType', 'Multiple']));
		}

		return $types;
	}

	private function describeOmissions(array $result, array $full, array $replay): array
	{
		$fields = [];
		foreach ($result['omitted'] as $omitted)
		{
			$property = $full[$omitted['name']] ?? [];
			$fields[] = $omitted + ['type' => (string)($property['BaseType'] ?? $property['Type'] ?? '')];
		}
		$totalCount = $result['totalCount'];
		foreach (array_diff_key($full, $replay) as $name => $property)
		{
			$type = (string)($property['BaseType'] ?? $property['Type'] ?? '');
			$fields[] = ['name' => (string)$name, 'type' => $type,
				'reason' => in_array($type, ['file', 'document'], true) ? 'unsupported_type' : 'not_replayable'];
			++$totalCount;
		}
		return ['fields' => $fields, 'totalCount' => $totalCount];
	}

	private function boundOmissions(array $omitted): array
	{
		$result = [];
		foreach ($omitted as $name => $group)
		{
			$result[$name] = ['fields' => [], 'totalCount' => $group['totalCount']];
		}
		$size = strlen(Json::encode($result));
		$count = 0;
		foreach ($omitted as $name => $group)
		{
			foreach ($group['fields'] as $field)
			{
				$size += strlen(Json::encode($field)) + ($result[$name]['fields'] === [] ? 0 : 1);
				if (++$count > 100 || $size > 4096)
				{
					return $result;
				}
				$result[$name]['fields'][] = $field;
			}
		}
		return $result;
	}

	/** Replay values are omitted whole; the document fixed at acceptance always keeps priority. */
	private function fitReplay(array $values, array $types, array &$omitted, string $group, int $otherBytes): string
	{
		$limit = $this->config->getSnapshotSizeLimit() - $otherBytes;
		if (array_filter(array_keys($values), is_int(...)) === [])
		{
			$sizes = [];
			foreach ($values as $name => $value)
			{
				$sizes[$name] = strlen(Json::encode((string)$name)) + strlen(Json::encode($value)) + 2;
			}
			$valuesSize = 1 + array_sum($sizes);
			while ($values !== [] && $valuesSize + strlen(Json::encode($this->boundOmissions($omitted))) > $limit)
			{
				$name = array_key_last($values);
				$valuesSize -= $sizes[$name];
				$this->omitReplayValue($values, $types, $omitted, $group);
			}
		}
		while (true)
		{
			$json = Json::encode($values);
			if (strlen($json) + strlen(Json::encode($this->boundOmissions($omitted))) <= $limit)
			{
				return $json;
			}
			if ($values === [])
			{
				throw new \LengthException('Early snapshot schema exceeds the configured record size');
			}
			$this->omitReplayValue($values, $types, $omitted, $group);
		}
	}

	private function omitReplayValue(array &$values, array $types, array &$omitted, string $group): void
	{
		$name = array_key_last($values);
		unset($values[$name]);
		$omitted[$group]['fields'][] = ['name' => (string)$name,
			'type' => $types[$name]['BaseType'] ?? $types[$name]['Type'], 'reason' => 'snapshot_limit'];
		++$omitted[$group]['totalCount'];
	}

	private function assertPayloadFits(array $fields): void
	{
		$size = 0;
		foreach ($fields as $name => $value)
		{
			if (str_ends_with($name, '_DATA'))
			{
				$size += strlen($value);
			}
		}
		if ($size > $this->config->getSnapshotSizeLimit())
		{
			throw new \LengthException('Early snapshot exceeds the configured record size');
		}
	}

	/**
	 * Stores the snapshot of the finished run. Never throws: a snapshot is derived data and its loss
	 * must not break the completion of the process.
	 *
	 * @param \CBPActivity $rootActivity root activity of the finished run
	 * @param int $status CBPWorkflowStatus of the completion
	 */
	public function capture(\CBPActivity $rootActivity, int $status): void
	{
		try
		{
			if ($rootActivity->getType() === NodesToTemplate::ROOT_NODE_TYPE)
			{
				$this->enrichInspector($rootActivity, $status);
			}
			else
			{
				$this->captureSnapshot($rootActivity, $status);
			}
		}
		catch (\Throwable $exception)
		{
			// identifiers only: captured values must never reach the log
			$this->getLogger()?->warning(
				'Bizproc last values capture failed for template {templateId}, workflow {workflowId}: {exceptionType}',
				[
					'templateId' => $rootActivity->getWorkflowTemplateId(),
					'workflowId' => $rootActivity->getWorkflowInstanceId(),
					'exceptionType' => $exception::class,
				],
			);
		}
	}

	/** Enriches only the accepted ready events of this run, without changing their replay payloads. */
	public function enrichInspector(\CBPActivity $root, int $status): void
	{
		try
		{
			if (!$this->config->isEarlyCaptureEnabled() || !$this->isProductionRun($root)
				|| !in_array($status, [\CBPWorkflowStatus::Completed, \CBPWorkflowStatus::Terminated], true))
			{
				return;
			}
			$context = $root->getLastValuesContext();
			if ($context === null || $context->templateId !== (int)$root->getWorkflowTemplateId()
				|| !$this->isCurrentVersion($context))
			{
				return;
			}
			$values = null;
			foreach ($context->getEvents() as $blockId => $event)
			{
				if ($event['workflowId'] !== (string)$root->getWorkflowInstanceId())
				{
					continue;
				}
				$filter = $this->eventFilter($context, $blockId);
				$filter['=CAPTURE_STATE'] = 'ready';
				$filter['=COMPLETED_AT'] = null;
				$row = WorkflowLastValuesTable::getList([
					'select' => ['DOCUMENT_DATA', 'TRIGGER_VALUES_DATA', 'SCHEMA_DATA', 'OMITTED_DATA'],
					'filter' => $filter, 'limit' => 1,
				])->fetch();
				if (!$row)
				{
					continue;
				}
				$frozenSize = 0;
				foreach (['DOCUMENT_DATA', 'TRIGGER_VALUES_DATA', 'SCHEMA_DATA', 'OMITTED_DATA'] as $field)
				{
					if (!is_string($row[$field]))
					{
						continue 2;
					}
					$frozenSize += strlen($row[$field]);
				}
				$budget = $this->config->getSnapshotSizeLimit() - $frozenSize;
				if ($budget < strlen('{}'))
				{
					continue;
				}
				$values ??= $this->getCollector()->collect($root);
				$inspectorData = $this->getCollector()->shrink($values, $budget);
				if (strlen($inspectorData) > $budget)
				{
					continue;
				}
				if ($this->isCurrentVersion($context) && $this->isProductionRun($root))
				{
					WorkflowLastValuesTable::updateByFilter($filter, [
						'VALUES_DATA' => $inspectorData,
						'COMPLETED_AT' => new DateTime(),
						'STATUS' => $status,
					]);
				}
			}
		}
		catch (\Throwable)
		{
			// Inspector data must not fail completion or invalidate the frozen replay pair.
		}
	}

	private function captureSnapshot(\CBPActivity $rootActivity, int $status): void
	{
		if (!$this->config->isCaptureEnabled() || !$this->isProductionRun($rootActivity))
		{
			return;
		}

		$templateId = (int)$rootActivity->getWorkflowTemplateId();
		if ($templateId <= 0)
		{
			return;
		}

		$documentId = (array)$rootActivity->getDocumentId();
		if (!$this->isCompleteDocumentId($documentId))
		{
			// the reader never gives out such a snapshot, so the row would only hold the throttle window
			return;
		}

		$versionKey = $this->getTemplateVersion($templateId);
		if ($versionKey === null)
		{
			return;
		}

		$row = $this->getStoredSnapshotState($templateId);
		$now = time();

		if ($row && $this->getTimestamp($row['VERSION_KEY']) > $versionKey->getTimestamp())
		{
			// a snapshot of a newer template version is already stored: a memoized version key of a
			// long-lived process must not overwrite it
			return;
		}

		if ($row && $this->isThrottled($row, $versionKey, $now))
		{
			return;
		}

		$startedAt = $this->getInstanceStartTime($rootActivity) ?? $now;
		if ($versionKey->getTimestamp() > $startedAt)
		{
			// the run went by the previous version of the template, its values are not mixed in
			return;
		}

		if ($row && !$this->reserveCapture($rootActivity, (int)$row['ID'], $versionKey, $now))
		{
			return;
		}

		$values = $this->getCollector()->collect($rootActivity);
		if ($values === [])
		{
			return;
		}

		$fields = $this->buildSnapshotFields(
			$rootActivity,
			$documentId,
			$versionKey,
			$status,
			$this->encodeValues($values),
		);

		// only an existing row can be reserved and rewritten conditionally; the first snapshot of a
		// template has no row to reserve, and a placeholder row created up front would be a snapshot of
		// its own - a capture that collects nothing or fails would leave it behind
		if ($row)
		{
			$this->rewriteSnapshot((int)$row['ID'], $versionKey, $fields);
		}
		else
		{
			$this->insertTerminalSnapshot($templateId, $fields);
		}
	}

	/**
	 * Atomically reserves the right to capture: the version of the stored snapshot and the throttle
	 * interval are checked by the write itself, so out of several completions of one template inside the
	 * interval only one goes on to walk the tree. WORKFLOW_ID is set along with the stamp on purpose -
	 * MySQL counts changed rows and not matched ones, so with throttling off two completions within the
	 * same second would otherwise both look like a lost reservation.
	 */
	private function reserveCapture(
		\CBPActivity $rootActivity,
		int $id,
		DateTime $versionKey,
		int $now,
	): bool
	{
		$filter = ['=ID' => $id, '<=VERSION_KEY' => $versionKey, '=CAPTURE_KIND' => 'terminal'];
		$interval = $this->config->getThrottleInterval();
		if ($interval > 0)
		{
			$filter[] = ['LOGIC' => 'OR', '!=VERSION_KEY' => $versionKey,
				'>UPDATED_AT' => DateTime::createFromTimestamp($now),
				'<=UPDATED_AT' => DateTime::createFromTimestamp($now - $interval)];
		}

		return WorkflowLastValuesTable::updateByFilter($filter, [
			'WORKFLOW_ID' => (string)$rootActivity->getWorkflowInstanceId(),
			'UPDATED_AT' => DateTime::createFromTimestamp($now),
		]) > 0;
	}

	/**
	 * The whole identifier of the source document is what makes the row readable: the reader denies a
	 * snapshot without MODULE_ID, ENTITY and DOCUMENT_ID by default (ALG-02), so the writer does not
	 * create one.
	 */
	private function isCompleteDocumentId(array $documentId): bool
	{
		return (string)($documentId[0] ?? '') !== ''
			&& (string)($documentId[1] ?? '') !== ''
			&& (string)($documentId[2] ?? '') !== ''
		;
	}

	/**
	 * Only the timestamps the decision needs: VALUES_DATA of the previous capture is not read on the
	 * completion path.
	 *
	 * @return array{VERSION_KEY: DateTime, UPDATED_AT: DateTime}|null
	 */
	private function getStoredSnapshotState(int $templateId): ?array
	{
		return WorkflowLastValuesTable::query()
			->setSelect(['ID', 'VERSION_KEY', 'UPDATED_AT'])
			->where('TEMPLATE_ID', $templateId)
			->where('CAPTURE_KIND', 'terminal')
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch() ?: null
		;
	}

	/**
	 * Throttling is counted inside a template version and only against a snapshot that is really
	 * stored: the interval runs from UPDATED_AT of the row, so nothing keeps a capture back once the
	 * row is gone. A stamp ahead of the local clock (skew between cluster nodes, a manual edit) is not a
	 * write time to count the interval from, so it does not hold the capture back: the next capture rewrites
	 * UPDATED_AT with the local time and the interval counts from it again. An interval of 0 turns
	 * throttling off completely.
	 */
	private function isThrottled(array $row, DateTime $versionKey, int $now): bool
	{
		$interval = $this->config->getThrottleInterval();
		if ($interval <= 0 || $this->getTimestamp($row['VERSION_KEY']) !== $versionKey->getTimestamp())
		{
			return false;
		}

		$updatedAt = $this->getTimestamp($row['UPDATED_AT']);

		return $updatedAt <= $now && $updatedAt + $interval > $now;
	}

	/**
	 * @param array<string, Dto\CapturedValue> $values
	 */
	private function encodeValues(array $values): string
	{
		$limit = $this->config->getSnapshotSizeLimit();
		$json = Json::encode($values);

		return strlen($json) > $limit ? $this->getCollector()->shrink($values, $limit) : $json;
	}

	/**
	 * The snapshot is written at the moment of the completion, so both stamps hold the same write time:
	 * COMPLETED_AT is the base of the retention period, UPDATED_AT the base of the throttling.
	 *
	 * @return array<string, mixed> column => value, without the primary key
	 */
	private function buildSnapshotFields(
		\CBPActivity $rootActivity,
		array $documentId,
		DateTime $versionKey,
		int $status,
		string $values,
	): array
	{
		$now = new DateTime();

		return [
			'VERSION_KEY' => $versionKey,
			'WORKFLOW_ID' => (string)$rootActivity->getWorkflowInstanceId(),
			'MODULE_ID' => (string)$documentId[0],
			'ENTITY' => (string)$documentId[1],
			'DOCUMENT_ID' => (string)$documentId[2],
			'STATUS' => $status,
			'COMPLETED_AT' => $now,
			'UPDATED_AT' => $now,
			'VALUES_DATA' => $values,
		];
	}

	/**
	 * Final write of a reserved capture. The version condition is repeated here because the tree is walked
	 * outside the reservation: another process may have stored a snapshot of a newer template version
	 * meanwhile, and that snapshot wins. No row is updated then - a lost race is a regular outcome of the
	 * capture, not a failure.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function rewriteSnapshot(int $id, DateTime $versionKey, array $fields): void
	{
		WorkflowLastValuesTable::updateByFilter([
			'=ID' => $id, '<=VERSION_KEY' => $versionKey,
			'=CAPTURE_KIND' => 'terminal', '=WORKFLOW_ID' => $fields['WORKFLOW_ID'],
		], $fields);
	}

	/**
	 * The very first snapshot of a template: there is no row to reserve and no stored version to lose a
	 * race to, and the template lock serializes parallel first insertions.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function insertTerminalSnapshot(int $templateId, array $fields): void
	{
		$connection = Application::getConnection();
		$lockName = 'bizproc_last_values_terminal_' . $templateId;
		if (!$connection->lock($lockName, 0))
		{
			return;
		}

		try
		{
			$row = $this->getStoredSnapshotState($templateId);
			if ($row)
			{
				$version = $fields['VERSION_KEY'];
				if ($this->getTimestamp($row['VERSION_KEY']) > $version->getTimestamp()
					|| $this->isThrottled($row, $version, time()))
				{
					return;
				}
				// The first-insert race is resolved under the lock; a newer version still wins.
				WorkflowLastValuesTable::updateByFilter([
					'=ID' => (int)$row['ID'], '<=VERSION_KEY' => $version, '=CAPTURE_KIND' => 'terminal',
				], $fields);
			}
			else
			{
				WorkflowLastValuesTable::add(['TEMPLATE_ID' => $templateId] + $fields);
			}
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function getCollector(): ValuesCollector
	{
		return $this->collector ??= new ValuesCollector($this->config);
	}

	/**
	 * Version key of a template worth capturing, null when there is nothing to capture for: the template
	 * is already deleted, or it is a system one (non-empty SYSTEM_CODE), and the editor never resolves such
	 * a template, so its snapshot would be stored without a reader.
	 */
	private function getTemplateVersion(int $templateId): ?DateTime
	{
		if (!array_key_exists($templateId, self::$templateVersions))
		{
			if (count(self::$templateVersions) >= self::TEMPLATE_VERSIONS_LIMIT)
			{
				self::$templateVersions = [];
			}

			$template = WorkflowTemplateTable::query()
				->setSelect(['MODIFIED', 'SYSTEM_CODE'])
				->where('ID', $templateId)
				->setLimit(1)
				->fetch() ?: []
			;

			$modified = $template['MODIFIED'] ?? null;
			$isSystemTemplate = (string)($template['SYSTEM_CODE'] ?? '') !== '';

			self::$templateVersions[$templateId] = !$isSystemTemplate && $modified instanceof DateTime
				? $modified
				: null
			;
		}

		return self::$templateVersions[$templateId];
	}

	private function getInstanceStartTime(\CBPActivity $rootActivity): ?int
	{
		$instanceId = (string)$rootActivity->getWorkflowInstanceId();
		if ($instanceId === '')
		{
			return null;
		}

		$started = WorkflowInstanceTable::query()
			->setSelect(['STARTED'])
			->where('ID', $instanceId)
			->setLimit(1)
			->fetch()['STARTED'] ?? null
		;

		return $started instanceof DateTime ? $started->getTimestamp() : null;
	}

	private function getTimestamp(mixed $value): int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}

	/**
	 * Null while the logger is switched off in the registry: there is nothing to write the diagnostics to,
	 * so the capture skips it instead of feeding a NullLogger.
	 */
	private function getLogger(): ?LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
