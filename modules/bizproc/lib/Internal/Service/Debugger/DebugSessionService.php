<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\Debug;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugTrace;
use Bitrix\Bizproc\Internal\Entity\Debugger\Collections\DebugTraceCollection;
use Bitrix\Bizproc\Internal\Entity\Debugger\DocumentId;
use Bitrix\Bizproc\Internal\Entity\Debugger\Logs;
use Bitrix\Bizproc\Internal\Entity\Debugger\Metrics;
use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;
use Bitrix\Bizproc\Internal\Exception\Debugger\DebuggerException;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugSessionRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugTraceRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\Debugger\TestRunNodeSnapshotRepository;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugSessionOrmMapper;
use Bitrix\Bizproc\Internal\Service\TestRun\DecisionReason;
use Bitrix\Bizproc\Internal\Service\TestRun\IntentSanitizer;
use Bitrix\Bizproc\Public\Service\TestRun\TestRunService;
use Bitrix\Main\Application;
use Throwable;


final class DebugSessionService implements DebugSessionServiceInterface
{
	private const ERROR_KEY = 'CBPWorkflow::error';
	private const STATES = ['planned', 'started', 'resumed', 'suspended', 'completed', 'stopped'];
	private const RESULTS = ['succeeded', 'canceled', 'faulted'];
	private const SKIP_REASONS = ['deactivated', 'unresolved_document', 'condition', 'test_run_side_effect'];
	private const NODE_EVENTS = ['node_start', 'node_outcome', 'node_skip', 'test_run_decision', 'error'];

	/** The only log sources a protected test run keeps, by the closed code of their event. */
	private const TEST_RUN_TRACE_EVENTS = [
		'CBPWorkflow::stateChanged' => 'process_state',
		'CBPWorkflow::executeActivity' => 'node_start',
		'CBPWorkflow::closeActivity' => 'node_outcome',
		'CBPWorkflow::skipActivity' => 'node_skip',
		'CBPWorkflow::testRunDecision' => 'test_run_decision',
		'CBPWorkflow::sendExternalEvent' => 'external_event_received',
		'CBPWorkflow::externalEventUnhandled' => 'external_event_unhandled',
	];

	/**
	 * Keys of the DATA that carry the data of a node: the inputs and the outputs the journal computed, the
	 * discrepancies found in them and the record of a written variable. Every one of them is a value of the
	 * document, so none of them belongs to the journal of a test run.
	 */
	private const NODE_DATA_KEYS = [
		'values', 'issues', 'source', 'collect_failed', 'unobserved', 'unobserved_truncated', 'variable', 'value',
	];

	private null|DebugSession $debugSession = null;

	/** @var \WeakMap<DebugSession, \WeakMap<Throwable, bool>>|null */
	private ?\WeakMap $recordedThrowables = null;

	/** @var \WeakMap<DebugSession, string>|null the fields of a session as this hit has last stored them */
	private ?\WeakMap $storedSessionStates = null;

	private DebugSessionRepositoryInterface $debugSessionRepository;
	private DebugTraceRepositoryInterface $debugTraceRepository;
	private TestRunNodeSnapshotRepository $snapshotRepository;

	public function __construct(
		DebugSessionRepositoryInterface $debugSessionRepository,
		DebugTraceRepositoryInterface $debugTraceRepository,
		?TestRunNodeSnapshotRepository $snapshotRepository = null,
	)
	{
		$this->debugSessionRepository = $debugSessionRepository;
		$this->debugTraceRepository = $debugTraceRepository;
		$this->snapshotRepository = $snapshotRepository ?? new TestRunNodeSnapshotRepository();
	}

	public function createSession(Debug $debug, DocumentId $documentId): DebugSession
	{
		$session = DebugSession::create($documentId, $debug->getId(), $debug->getUserId(), $debug->getTemplateId());
		$this->debugSession = $session;

		return $session;
	}

	public function restoreSession(?DebugSession $session): void
	{
		$this->debugSession = $session;
	}

	public function findDebugSession(): ?DebugSession
	{
		return $this->debugSession;
	}

	public function recordUnexpectedThrowable(
		Throwable $throwable,
		string $source,
		?string $confirmedNode = null,
	): void
	{
		$session = $this->findDebugSession();
		if ($session === null || isset($this->recordedThrowables[$session][$throwable]))
		{
			return;
		}

		try
		{
			$source = match (true)
			{
				$source === 'start' => 'start',
				$source === 'node' && $confirmedNode !== null && $confirmedNode !== '' => 'node',
				default => 'process',
			};
			$key = match ($source)
			{
				'start' => 'CBPDocument::startWorkflow',
				'node' => 'CBPWorkflow::faultActivity',
				default => 'CBPWorkflow::unhandledException',
			};
			$context = ['error_code' => $source . '_failed', 'source' => $source, 'primary' => true];
			if ($source === 'node')
			{
				$context['name'] = $confirmedNode;
			}
			$session->addTrace(
				TraceType::Error,
				$key,
				TraceMessageCatalog::forTrace(
					TraceType::Error,
					$key,
					$context,
					$session->usesTestRunSideEffectsPolicy(),
				),
				$context,
				[],
			);
			$this->recordedThrowables ??= new \WeakMap();
			$this->recordedThrowables[$session] ??= new \WeakMap();
			$this->recordedThrowables[$session][$throwable] = true;
		}
		catch (Throwable)
		{
			// Recording a failure must preserve the result of the workflow and allow a later retry.
		}
	}

	public function hasRecordedThrowable(DebugSession $session): bool
	{
		return isset($this->recordedThrowables[$session]);
	}

	/** @return array{name: string, title: string, note: string}|null */
	public function sanitizeTestRunTrackingForWorkflow(
		string $workflowId,
		int $type,
		string $name,
		string $title,
		string $note,
	): ?array
	{
		$session = $this->findDebugSession();
		if (!$session?->usesTestRunSideEffectsPolicy() || $session->getWorkflowId() !== trim($workflowId))
		{
			return null;
		}

		return self::sanitizeTestRunTracking($type, trim($name), $title, $note);
	}

	/**
	 * @throws DebuggerException
	 */
	public function finish(): void
	{
		$this->getDebugSession()->end();
	}

	/**
	 * @throws DebuggerException
	 */
	public function getDebugSession(): DebugSession
	{
		if (!$this->debugSession) {
			throw DebuggerException::currentSessionNotSet();
		}

		return $this->debugSession;
	}

	/**
	 * @throws Throwable
	 */
	public function flush(): void
	{
		$this->saveSession($this->getDebugSession());
	}

	/**
	 * @throws Throwable
	 */
	public function flushTraces(): void
	{
		$this->saveSession($this->getDebugSession(), true);
	}

	/**
	 * Saves the session with its traces without making it the current one. The session, the snapshot of a new
	 * protected test run and the traces are written together or not at all; the traces written are left behind,
	 * so saving the session once more adds only what has been traced since. With `$keepUnchangedSession` the row of
	 * the session is not written again while its fields are the ones this hit has last stored.
	 *
	 * @throws Throwable
	 */
	public function saveSession(DebugSession $session, bool $keepUnchangedSession = false): void
	{
		$newSnapshot = $session->isNew() ? $session->getNodeSnapshot() : null;
		if ($session->usesTestRunSideEffectsPolicy())
		{
			$snapshot = $this->findNodeSnapshot($session);
			$session->setTraces(self::sanitizeTestRunTraces($session->getTraces(), $snapshot));
			if ($snapshot !== null)
			{
				$session->setWaitingBlockIds(array_values(array_filter(array_map(
					static fn(string $name): ?string => TestRunNodeSnapshotRepository::alias($snapshot, $name),
					$session->getWaitingBlockIds(),
				))));
			}
		}
		elseif ($session->isTestRun())
		{
			self::stripNodeDataOfTestRunTraces($session->getTraces());
		}

		self::sanitizeOutcomePorts($session->getTraces());

		$metadataBefore = $session->getMetadata();
		$this->storedSessionStates ??= new \WeakMap();
		$storedState = $keepUnchangedSession && !$session->isNew()
			? ($this->storedSessionStates[$session] ?? null)
			: null;
		$connection = Application::getConnection();
		// What an outer transaction stores may be rolled back with it, so it is not taken as stored.
		$isOwnTransaction = method_exists($connection, 'isTransactionActive') && !$connection->isTransactionActive();
		$connection->startTransaction();

		try
		{
			$state = $storedState;
			$sessionState = $session->isNew() ? null : self::getStoredState($session);
			// Stored inputs write the whole session once more in this transaction, after the traces.
			$isSuperseded = $keepUnchangedSession && $session->getNodeInputTraceUpdates() !== [];
			if ($sessionState === null || ($sessionState !== $storedState && !$isSuperseded))
			{
				$this->debugSessionRepository->save($session);
				$state = $sessionState ?? self::getStoredState($session);
			}
			if ($newSnapshot !== null)
			{
				$this->snapshotRepository->add((int)$session->getId(), $newSnapshot);
			}
			[$savedInputs, $state] = $this->saveTraces($session, $state, $keepUnchangedSession);

			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			$session->setMetadata($metadataBefore);
			unset($this->storedSessionStates[$session]);

			throw $exception;
		}
		if ($isOwnTransaction && $state !== null)
		{
			$this->storedSessionStates[$session] = $state;
		}
		else
		{
			unset($this->storedSessionStates[$session]);
		}

		foreach ($savedInputs as [$trace, $id, $name])
		{
			$trace->setId($id);
			if ($name !== null)
			{
				$session->rememberNodeInputTraceId($name, $id);
			}
		}
		$session->setTraces(new DebugTraceCollection());
		$session->clearNodeInputTraceUpdates();

		if ($session->isTestRun() && $session->isEnded())
		{
			try
			{
				TestRunService::resetActiveDocuments();
			}
			catch (Throwable)
			{
				// Cache cleanup must not turn a saved session into a journal failure.
			}
		}
	}

	/**
	 * The fields of the session as its row stores them.
	 */
	private static function getStoredState(DebugSession $session): string
	{
		return serialize((new DebugSessionOrmMapper())->convertToOrm($session)->collectValues());
	}

	/**
	 * New traces share one batch; only open inputs require identities for a later update.
	 *
	 * @return array{0: list<array{DebugTrace, int, ?string}>, 1: ?string} the saved inputs and the stored state of
	 * the session after them, null when it is not known
	 */
	private function saveTraces(DebugSession $session, ?string $state, bool $keepUnchangedSession): array
	{
		$updates = $session->getNodeInputTraceUpdates();
		$batch = new DebugTraceCollection();
		$pendingInputs = [];
		foreach ($session->getTraces() as $trace)
		{
			$copy = clone $trace;
			$copy->setDebugSessionId((int)$session->getId());
			$objectId = spl_object_id($trace);
			if (isset($updates[$objectId]))
			{
				$copy->preparePersistenceIdentity();
				$pendingInputs[] = [$trace, $copy, $copy->getContext()['name'] ?? null];
				unset($updates[$objectId]);
			}
			$batch->add($copy);
		}
		if (!$batch->isEmpty())
		{
			$this->debugTraceRepository->saveCollection($batch);
		}
		foreach ($updates as $trace)
		{
			$copy = clone $trace;
			$copy->setDebugSessionId((int)$session->getId());
			$this->debugTraceRepository->save($copy);
			$name = $copy->getContext()['name'] ?? null;
			$isOpen = is_string($name) && $session->getNodeInputTraceId($name) === $copy->getId();
			$pendingInputs[] = [$trace, $copy, $isOpen ? $name : null];
		}
		$savedInputs = [];
		$storedSession = clone $session;
		foreach ($pendingInputs as [$trace, $copy, $name])
		{
			$id = $copy->getId();
			if ($id === null)
			{
				throw new \LogicException('The persisted input trace has no identity');
			}
			$name = is_string($name) ? $name : null;
			if ($name !== null)
			{
				$storedSession->rememberNodeInputTraceId($name, $id);
			}
			$savedInputs[] = [$trace, $id, $name];
		}
		if ($savedInputs !== [])
		{
			$storedState = self::getStoredState($storedSession);
			if (!$keepUnchangedSession || $storedState !== $state)
			{
				$this->debugSessionRepository->save($storedSession);
			}
			$state = $storedState;
		}

		return [$savedInputs, $state];
	}

	/**
	 * The stored rows the protected projection keeps: any error, and a log of a known source alone. A page of the
	 * protected journal is cut out of these rows, otherwise the rows dropped by the projection make it short.
	 *
	 * @return array<string, string[]|null> the keys by the type of the row, null for any key
	 */
	public static function getTestRunTraceSources(): array
	{
		return [
			TraceType::Error->value => null,
			TraceType::Log->value => array_keys(self::TEST_RUN_TRACE_EVENTS),
		];
	}

	/** The snapshot of the launched version: of the session itself or, for a session loaded again, of the storage. */
	private function findNodeSnapshot(DebugSession $session): ?array
	{
		if (!$session->usesTestRunSideEffectsPolicy())
		{
			return null;
		}

		if ($session->getNodeSnapshot() === null && !$session->isNew())
		{
			$session->setNodeSnapshot($this->snapshotRepository->find((int)$session->getId()));
		}

		return $session->getNodeSnapshot();
	}

	/**
	 * The protected projection of the traces, for the save and for every read alike, so an old record goes out as
	 * safe as a new one: a known log source or an error keeps the closed code of its event, the allowed codes of its
	 * state, result and reason, and the alias of its node when the snapshot of the launched version proves the
	 * link. The message is a static phrase of that code; data and ports are dropped.
	 */
	public static function sanitizeTestRunTraces(
		DebugTraceCollection $traces,
		?array $snapshot = null,
	): DebugTraceCollection
	{
		$safeTraces = new DebugTraceCollection();
		foreach ($traces as $trace)
		{
			$type = $trace->getType();
			$key = (string)$trace->getKey();
			$event = match ($type)
			{
				TraceType::Error => 'error',
				TraceType::Log => self::TEST_RUN_TRACE_EVENTS[$key] ?? null,
				default => null,
			};
			if ($event === null)
			{
				continue;
			}

			$context = $trace->getContext() ?? [];
			$key = $event === 'error' ? self::ERROR_KEY : $key;
			$safeContext = self::projectContext($event, $context, $snapshot);

			$trace
				->setKey($key)
				->setContext($safeContext)
				->setData([])
				->setMessage(TraceMessageCatalog::forTrace($type, $key, $safeContext, true))
			;
			$safeTraces->add($trace);
		}

		return $safeTraces;
	}

	private static function projectContext(string $event, array $context, ?array $snapshot): array
	{
		$reason = $context['reason'] ?? null;
		$isPinned = $event === 'node_skip' && $reason === 'test_run_pin';
		$isSubstituted = $event === 'test_run_decision' && ($context['decision'] ?? null) === 'substituted';
		if ($isPinned || ($event === 'node_skip' && $reason === 'test_run_side_effect'))
		{
			$event = 'test_run_decision';
		}

		$safe = ['event_code' => $event];
		if ($event === 'process_state' && in_array($context['state'] ?? null, self::STATES, true))
		{
			$safe['state'] = $context['state'];
		}
		if ($event === 'node_outcome' && in_array($context['result'] ?? null, self::RESULTS, true))
		{
			$safe['result'] = $context['result'];
		}
		if ($isSubstituted)
		{
			$safe['result'] = 'substituted';
			$safe['reason'] = 'test_run_substitute';
			$safe['decision'] = 'substituted';
		}
		elseif ($event === 'node_skip' || $event === 'test_run_decision')
		{
			$safe['result'] = $isPinned ? 'pinned' : 'skipped';
			if ($isPinned)
			{
				$safe['reason'] = 'test_run_pin';
				$safe['decision'] = 'pinned';
			}
			elseif ($event === 'test_run_decision')
			{
				$safe['reason'] = 'test_run_side_effect';
				if (($context['decision'] ?? null) === 'skipped')
				{
					$safe['decision'] = 'skipped';
				}
			}
			elseif (in_array($reason, self::SKIP_REASONS, true))
			{
				$safe['reason'] = $reason;
			}
		}
		if (in_array($event, self::NODE_EVENTS, true))
		{
			$identity = $context['name'] ?? $context['activity_name'] ?? null;
			$alias = is_string($identity) ? TestRunNodeSnapshotRepository::alias($snapshot, $identity) : null;
			if ($alias !== null)
			{
				$safe['name'] = $alias;
			}
		}
		if ($event === 'test_run_decision')
		{
			$safe += self::projectDecisionDetails($context);
		}

		return $safe;
	}

	private static function projectDecisionDetails(array $context): array
	{
		$details = [];
		if (DecisionReason::isKnown($context['reason_code'] ?? null))
		{
			$details['reason_code'] = $context['reason_code'];
		}
		if (is_int($context['port'] ?? null) && $context['port'] >= 0)
		{
			$details['port'] = $context['port'];
		}
		$intent = IntentSanitizer::sanitize($context['intent'] ?? null);
		if ($intent !== null)
		{
			$details['intent'] = $intent;
		}

		return $details;
	}

	/** Historical DATA cannot supply a port that the outcome context did not validate. */
	public static function sanitizeOutcomePorts(DebugTraceCollection $traces): DebugTraceCollection
	{
		foreach ($traces as $trace)
		{
			if ($trace->getKey() !== 'CBPWorkflow::closeActivity')
			{
				continue;
			}
			$data = $trace->getData() ?? [];
			unset($data['output_port']);
			$trace->setData($data + NodeDataCollector::getOutcomePortData($trace));
		}

		return $traces;
	}

	/**
	 * Data of a node away from the journal of a test run, with the rest of every trace left as it is. A test run
	 * is watched over a document whose values its watcher may not be allowed to keep, so its inputs, outputs and
	 * variables never outlive the session - whatever the policy of the side effects of the run says, which rules
	 * what the run may do to the world around it, not who may read the document it ran over.
	 */
	public static function stripNodeDataOfTestRunTraces(DebugTraceCollection $traces): DebugTraceCollection
	{
		foreach ($traces as $trace)
		{
			$data = $trace->getData();
			if ($data === null)
			{
				continue;
			}

			foreach (self::NODE_DATA_KEYS as $key)
			{
				unset($data[$key]);
			}
			unset($data['output_port']);
			if ($trace->getKey() === 'CBPWorkflow::closeActivity')
			{
				$data += NodeDataCollector::getOutcomePortData($trace);
			}

			$trace->setData($data);
		}

		return $traces;
	}

	/** @return array{name: string, title: string, note: string} */
	public static function sanitizeTestRunTracking(
		int $type,
		string $name,
		string $title,
		string $note,
	): array
	{
		return [
			'name' => self::maskContacts($name),
			'title' => self::maskContacts($title),
			'note' => $type === \CBPTrackingType::SkipActivity ? self::maskContacts($note) : '',
		];
	}

	private static function maskContacts(string $value): string
	{
		$value = (string)preg_replace(
			'/[\p{L}0-9.!#$%&\'*+\/=?^_`{|}~-]+@[\p{L}0-9.-]+\.[\p{L}]{2,}/iu',
			'***',
			$value,
		);

		return (string)preg_replace('/(?<!\d)(?:\+?\d[\s().-]*){7,15}(?!\d)/u', '***', $value);
	}

	/**
	 * @throws DebuggerException
	 */
	public function addTrace(
		TraceType $type,
		string $key,
		string $message,
		array|null $context = null,
		array|null $data = null,
	): DebugTrace
	{
		return $this->getDebugSession()->addTrace($type, $key, $message, $context, $data);
	}

	/**
	 * @throws DebuggerException
	 */
	public function getLogs(): Logs
	{
		return $this->getDebugSession()->getLogs();
	}

	/**
	 * @throws DebuggerException
	 */
	public function getMetrics(): Metrics
	{
		return $this->getDebugSession()->getMetrics();
	}
}
