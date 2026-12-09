<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\Collections\DebugTraceCollection;
use Bitrix\Bizproc\Internal\Entity\EntityInterface;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class DebugSession implements EntityInterface
{
	public const TEST_RUN_SIDE_EFFECTS_METADATA_KEY = 'testRunSideEffects';
	private const NODE_DATA_SOURCES_METADATA_KEY = '_nodeDataSources';
	private const NODE_INPUT_TRACES_METADATA_KEY = '_nodeInputTraces';
	public const NODE_TRACE_REVISION_METADATA_KEY = '_nodeTraceRevision';
	private const START_FAILED_METADATA_KEY = '_startFailed';
	private const START_FAILURE_CODE_METADATA_KEY = '_startFailureCode';
	private const MAX_NODE_DATA_DOCUMENTS = 128;
	private const MAX_NODE_INPUT_TRACES = 512;
	private const MAX_METADATA_BYTES = 49152;

	private ?int $id = null;
	private ?array $nodeSnapshot = null;
	private ?int $userId = null;
	private ?int $debugId = null;
	private ?DocumentId $documentId = null;
	private ?string $workflowId = null;
	private ?int $templateId = null;
	private ?Timestamp $startTime = null;
	private ?Timestamp $endTime = null;
	private array $metadata = [];
	private bool $nodeDataSourceDocumentsCached = false;
	private ?array $nodeDataSourceDocuments = null;
	private Logs $logs;
	private Metrics $metrics;
	private DebugTraceCollection $traces;
	/** @var array<int, DebugTrace> */
	private array $nodeInputTraceUpdates = [];

	private function __construct()
	{
		$this->logs = new Logs();
		$this->metrics = new Metrics();
		$this->traces = new DebugTraceCollection();
	}

	public static function mapFromArray(array $props): self
	{
		$debug = new self();

		if (isset($props['id']))
		{
			$debug->setId((int)$props['id']);
		}

		if (isset($props['user_id']))
		{
			$debug->userId = (int)$props['user_id'];
		}

		if (isset($props['debug_id']))
		{
			$debug->debugId = (int)$props['debug_id'];
		}

		if (isset($props['module_id'], $props['entity'], $props['document_id']))
		{
			$debug->documentId = new DocumentId(
				(string)$props['module_id'],
				(string)$props['entity'],
				(string)$props['document_id'],
			);
		}

		if (isset($props['workflow_id']))
		{
			$debug->workflowId = (string)$props['workflow_id'];
		}

		if (isset($props['template_id']))
		{
			$debug->templateId = (int)$props['template_id'];
		}

		if (isset($props['start_time']))
		{
			$debug->startTime = Timestamp::tryFromFloat((float)$props['start_time']);
		}

		if (isset($props['end_time']))
		{
			$debug->endTime = Timestamp::tryFromFloat((float)$props['end_time']);
		}

		if (isset($props['metadata']) && is_array($props['metadata']))
		{
			$debug->setMetadata($props['metadata']);
		}

		$logs = $props['logs'] ?? [];
		if (!is_array($logs))
		{
			throw new ArgumentException('Logs must be an array of entries.', 'logs');
		}
		$debug->logs = Logs::fromArray($logs);

		$metrics = $props['metrics'] ?? [];
		if ($metrics instanceof Metrics)
		{
			$metrics = $metrics->toArray();
		}
		if (!is_array($metrics))
		{
			throw new ArgumentException('Metrics must be an array of entries.', 'metrics');
		}
		$debug->metrics = Metrics::fromArray($metrics);

		return $debug;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function setId(int $id): self
	{
		$this->id = $id;

		foreach ($this->traces as $trace)
		{
			$trace->setDebugSessionId($id);
		}

		return $this;
	}

	public function addTrace(
		TraceType $type,
		string $key,
		string $message,
		array|null $context = null,
		array|null $data = null,
	): DebugTrace
	{
		$trace = DebugTrace::create($type, $key, $message)
			->setContext($context)
			->setData($data)
		;

		if ($this->id !== null)
		{
			$trace->setDebugSessionId($this->id);
		}

		$this->traces->add($trace);

		return $trace;
	}

	public static function create(DocumentID $documentId, int $debugId, int $userId, int $templateId): self
	{
		$debug = new self();
		$debug->debugId = $debugId;
		$debug->userId = $userId;
		$debug->documentId = $documentId;
		$debug->templateId = $templateId;
		$debug->startTime = Timestamp::now();
		$debug->setMetadata([
			self::NODE_DATA_SOURCES_METADATA_KEY => [
				'version' => 1,
				'complete' => true,
				'documents' => [],
			],
		]);
		$debug->addNodeDataSourceDocument($documentId->toArray());

		return $debug;
	}

	public function putTraces(DebugTraceCollection $traceCollection): self
	{
		foreach ($traceCollection as $trace)
		{
			$this->putTrace($trace);
		}

		return $this;
	}

	public function putTrace(DebugTrace $trace): self
	{
		$this->traces[] = $trace;

		return $this;
	}

	public function addMetrics(string $key, string $value): void
	{
		$this->metrics[] = [
			'key' => $key,
			'value' => $value,
			'timestamp' => Timestamp::now()->getValue(),
		];
	}

	public function isNew(): bool
	{
		return $this->id === null;
	}

	public function getUserId(): ?int
	{
		return $this->userId;
	}

	public function getDebugId(): ?int
	{
		return $this->debugId;
	}

	public function setDebugId(?int $debugId): self
	{
		$this->debugId = $debugId;

		return $this;
	}

	public function getDocumentId(): ?DocumentId
	{
		return $this->documentId;
	}

	public function getWorkflowId(): ?string
	{
		return $this->workflowId;
	}

	public function setWorkflowId(string $value): self
	{
		$this->workflowId = $value;

		return $this;
	}

	public function getTemplateId(): ?int
	{
		return $this->templateId;
	}

	public function getStartTime(): ?Timestamp
	{
		return $this->startTime;
	}

	public function getEndTime(): ?Timestamp
	{
		return $this->endTime;
	}

	public function getNodeSnapshot(): ?array
	{
		return $this->nodeSnapshot;
	}

	public function setNodeSnapshot(?array $snapshot): self
	{
		$this->nodeSnapshot = $snapshot;

		return $this;
	}

	public function markStartFailed(): void
	{
		$this->metadata[self::START_FAILED_METADATA_KEY] = true;
		$this->metadata[self::START_FAILURE_CODE_METADATA_KEY] = 'start_failed';
		$this->invalidateNodeDataSourceDocuments();
	}

	public function isStartFailed(): bool
	{
		return ($this->metadata[self::START_FAILED_METADATA_KEY] ?? false) === true;
	}

	public function getMetadata(): array
	{
		return $this->metadata;
	}

	public function setMetadata(array $metadata): self
	{
		$this->metadata = $metadata;
		$this->invalidateNodeDataSourceDocuments();

		return $this;
	}

	/** Sources are only extended when the entire historical provenance was already known. */
	public function addNodeDataSourceDocument(array $documentId): void
	{
		if (!$this->canCollectNodeData())
		{
			return;
		}

		$documents = $this->getNodeDataSourceDocuments();
		if ($documents === null)
		{
			return;
		}

		try
		{
			$documentId = self::normalizeSourceDocumentId($documentId);
			if (in_array($documentId, $documents, true))
			{
				return;
			}

			if (count($documents) >= self::MAX_NODE_DATA_DOCUMENTS)
			{
				$this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['stopped'] = true;
				$this->invalidateNodeDataSourceDocuments();

				return;
			}

			$documents[] = $documentId;
			$this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['documents'] = $documents;
			if (self::metadataSize($this->metadata) > self::MAX_METADATA_BYTES)
			{
				array_pop($documents);
				$this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['documents'] = $documents;
				$this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['stopped'] = true;
			}
			$this->invalidateNodeDataSourceDocuments();
		}
		catch (\Throwable)
		{
			$this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY] = [
				'version' => 1,
				'complete' => false,
				'documents' => [],
			];
			$this->invalidateNodeDataSourceDocuments();
		}
	}

	public function canCollectNodeData(): bool
	{
		return !$this->isTestRun()
			&& ($this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['stopped'] ?? false) !== true
			&& $this->getNodeDataSourceDocuments() !== null;
	}

	private static function metadataSize(array $metadata): int
	{
		$revision = $metadata[self::NODE_TRACE_REVISION_METADATA_KEY] ?? null;
		if (is_string($revision) && preg_match('/^[a-f0-9]{32}$/D', $revision) === 1)
		{
			unset($metadata[self::NODE_TRACE_REVISION_METADATA_KEY]);
		}
		if (($metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['stopped'] ?? false) === true)
		{
			unset($metadata[self::NODE_DATA_SOURCES_METADATA_KEY]['stopped']);
		}

		return strlen(Json::encode($metadata));
	}

	/** @return list<array{string, string, string}>|null Null means historical sources are unproven. */
	public function getNodeDataSourceDocuments(): ?array
	{
		if (!$this->nodeDataSourceDocumentsCached)
		{
			$this->nodeDataSourceDocuments = $this->loadNodeDataSourceDocuments();
			$this->nodeDataSourceDocumentsCached = true;
		}

		return $this->nodeDataSourceDocuments;
	}

	private function invalidateNodeDataSourceDocuments(): void
	{
		$this->nodeDataSourceDocumentsCached = false;
		$this->nodeDataSourceDocuments = null;
	}

	private function loadNodeDataSourceDocuments(): ?array
	{
		$sources = $this->metadata[self::NODE_DATA_SOURCES_METADATA_KEY] ?? null;
		if (
			!is_array($sources)
			|| ($sources['version'] ?? null) !== 1
			|| ($sources['complete'] ?? null) !== true
			|| !is_array($sources['documents'] ?? null)
			|| count($sources['documents']) > self::MAX_NODE_DATA_DOCUMENTS
		)
		{
			return null;
		}

		try
		{
			if (self::metadataSize($this->metadata) > self::MAX_METADATA_BYTES)
			{
				return null;
			}

			$documents = [];
			foreach ($sources['documents'] as $document)
			{
				if (!is_array($document))
				{
					return null;
				}

				$document = self::normalizeSourceDocumentId($document);
				if (!in_array($document, $documents, true))
				{
					$documents[] = $document;
				}
			}

			return $documents;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private static function normalizeSourceDocumentId(array $document): array
	{
		if (array_keys($document) !== [0, 1, 2])
		{
			throw new ArgumentException('Invalid trace source document');
		}
		foreach ($document as $part)
		{
			if (!is_string($part) && !is_int($part))
			{
				throw new ArgumentException('Invalid trace source document');
			}
		}

		return \CBPHelper::parseDocumentId($document);
	}

	/** An input trace may have been flushed before a later property consumption updates it. */
	public function queueNodeInputTraceUpdate(DebugTrace $trace): void
	{
		$this->nodeInputTraceUpdates[spl_object_id($trace)] = $trace;
	}

	/** @return array<int, DebugTrace> */
	public function getNodeInputTraceUpdates(): array
	{
		return $this->nodeInputTraceUpdates;
	}

	public function clearNodeInputTraceUpdates(): void
	{
		$this->nodeInputTraceUpdates = [];
	}

	public function getNodeInputTraceId(string $name): ?int
	{
		$id = $this->metadata[self::NODE_INPUT_TRACES_METADATA_KEY][$name] ?? null;

		return is_int($id) && $id > 0 ? $id : null;
	}

	public function rememberNodeInputTraceId(string $name, int $id): void
	{
		$metadata = $this->metadata;
		$bindings = $metadata[self::NODE_INPUT_TRACES_METADATA_KEY] ?? [];
		if (!is_array($bindings) || (count($bindings) >= self::MAX_NODE_INPUT_TRACES && !isset($bindings[$name])))
		{
			return;
		}

		$bindings[$name] = $id;
		$metadata[self::NODE_INPUT_TRACES_METADATA_KEY] = $bindings;
		if (self::metadataSize($metadata) <= self::MAX_METADATA_BYTES)
		{
			$this->metadata = $metadata;
			$this->invalidateNodeDataSourceDocuments();
		}
	}

	public function forgetNodeInputTrace(string $name, ?DebugTrace $trace = null): void
	{
		unset($this->metadata[self::NODE_INPUT_TRACES_METADATA_KEY][$name]);
		$this->invalidateNodeDataSourceDocuments();
		if ($trace?->isNew())
		{
			unset($this->nodeInputTraceUpdates[spl_object_id($trace)]);
		}
	}

	/** A test run of the designer {@see \Bitrix\Bizproc\Public\Service\TestRun\TestRunService}. */
	public function isTestRun(): bool
	{
		return ($this->metadata['testRun'] ?? false) === true;
	}

	public function usesTestRunSideEffectsPolicy(): bool
	{
		return $this->isTestRun()
			&& ($this->metadata[self::TEST_RUN_SIDE_EFFECTS_METADATA_KEY] ?? false) === true;
	}

	/** @return string[] the delays the process of the run waits in, as its last save has left them */
	public function getWaitingBlockIds(): array
	{
		return array_map('strval', (array)($this->metadata['waitingBlockIds'] ?? []));
	}

	/** @param array<string|int> $blockIds */
	public function setWaitingBlockIds(array $blockIds): self
	{
		if ($blockIds === [])
		{
			unset($this->metadata['waitingBlockIds']);
		}
		else
		{
			$this->metadata['waitingBlockIds'] = array_values(array_map('strval', $blockIds));
		}
		$this->invalidateNodeDataSourceDocuments();

		return $this;
	}

	public function getLogs(): Logs
	{
		return $this->logs;
	}

	public function getMetrics(): Metrics
	{
		return $this->metrics;
	}

	public function end(): self
	{
		if (!$this->isEnded())
		{
			$this->endTime = Timestamp::now();
		}

		return $this;
	}

	public function isEnded(): bool
	{
		return $this->endTime !== null;
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'user_id' => $this->userId,
			'debug_id' => $this->debugId,
			'module_id' => $this->documentId?->moduleId,
			'entity' => $this->documentId?->entity,
			'document_id' => $this->documentId?->documentId,
			'workflow_id' => $this->workflowId,
			'template_id' => $this->templateId,
			'start_time' => $this->startTime?->getValue(),
			'end_time' => $this->endTime?->getValue(),
			'duration' => $this->getDuration(),
			'metadata' => $this->getPublicMetadata(),
			'logs' => $this->usesTestRunSideEffectsPolicy() ? [] : $this->logs->toArray(),
			'metrics' => $this->usesTestRunSideEffectsPolicy() ? [] : $this->metrics,
			'traces' => $this->usesTestRunSideEffectsPolicy() ? [] : $this->traces->toArray(),
		];
	}

	private function getPublicMetadata(): array
	{
		if (!$this->usesTestRunSideEffectsPolicy())
		{
			$metadata = $this->metadata;
			unset($metadata[self::NODE_DATA_SOURCES_METADATA_KEY], $metadata[self::NODE_INPUT_TRACES_METADATA_KEY]);
			unset($metadata[self::NODE_TRACE_REVISION_METADATA_KEY]);
			unset($metadata[self::START_FAILED_METADATA_KEY], $metadata[self::START_FAILURE_CODE_METADATA_KEY]);

			return $metadata;
		}

		return array_intersect_key($this->metadata, array_flip([
			'testRun', self::TEST_RUN_SIDE_EFFECTS_METADATA_KEY,
			'draftId', 'draftRevision',
		]));
	}

	public function getDuration(): float
	{
		$startValue = $this->startTime?->getValue() ?? 0;

		if ($this->endTime === null)
		{
			return microtime(true) - $startValue;
		}

		return $this->endTime->getValue() - $startValue;
	}

	public function setTraces(DebugTraceCollection $traces): self
	{
		$this->traces = $traces;

		return $this;
	}

	public function getTraces(): DebugTraceCollection
	{
		return $this->traces;
	}
}
