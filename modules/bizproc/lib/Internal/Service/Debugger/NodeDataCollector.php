<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\BaseType\Value\UserIterator;
use Bitrix\Bizproc\Calc\Parser;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugTrace;
use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugTraceRepository;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Bizproc\Internal\Service\Debugger\Dto\NodePropertyNames;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

/**
 * What the debug journal learns about one node: inputs observed during execution, inputs whose values remain
 * unknown to the journal, the discrepancies found in observed values, outputs and variable writes.
 *
 * The collector is the single reader of the debug session on this path and writes nothing but the DATA of the
 * traces the engine itself creates. It is reached only through the gate of the runtime
 * ({@see \CBPRuntime::getNodeDataCollector()}), so outside an active session nothing of this is built and no
 * value of the document is ever computed for the journal.
 *
 * Collecting never breaks the run being watched: an exception of a single property leaves that property out of
 * the journal and its name among `collect_failed`, and an exception of the whole collection is swallowed. The
 * budget of the values is just as hard a rule - the DATA of a trace is a `text` column of about 64 KB and the
 * session is flushed with all its traces in one transaction, so an overflow would lose the whole flush.
 */
final class NodeDataCollector
{
	public const MAX_VALUE_BYTES = 8192;
	public const MAX_VALUES_BYTES = 49152;
	private const MAX_UNOBSERVED_BYTES = 4096;

	private const MAX_ARRAY_DEPTH = 512;
	private const MAX_ARRAY_ITEMS = 65536;

	private const SOURCE_ENGINE = 'engine';
	private const SOURCE_ACTIVITY = 'activity';

	private const VARIABLE_TRACE_KEY = 'CBPActivity::setVariable';

	/** Keys of the DATA this collector owns; whatever else a trace carries is left in place. */
	private const OWN_DATA_KEYS = [
		'values', 'issues', 'source', 'output_port', 'collect_failed', 'unobserved', 'unobserved_truncated',
	];

	/** @var array<string, DebugTrace> start trace of a node, by activity name */
	private array $startTraces = [];

	/** @var array<string, array<string, mixed>> RETURN maps for the remembered node entries */
	private array $inputReturnProperties = [];

	/** @var array<string, array<string, array>> bounded prefixes of consumed map entries */
	private array $inputCollections = [];

	/** @var array<string, array<string, string>> proven failed calculations for the remembered node entries */
	private array $failedInputCalculations = [];

	private ?DebugSession $rememberedSession = null;

	public function __construct(
		private readonly DebugSessionServiceInterface $session,
		private readonly NodePropertyClassifier $classifier,
		private readonly NodeValueIssueDetector $detector,
		private readonly ?TraceValueNormalizer $normalizer = null,
	)
	{
	}

	/**
	 * Starts the node input trace without evaluating configured values. Later real reads replace the unknown
	 * markers in this trace, including after an asynchronous resume.
	 */
	public function captureEngineInputs(\CBPActivity $activity, DebugTrace $startTrace): void
	{
		try
		{
			$session = $this->session->findDebugSession();
			if ($session === null || !$session->canCollectNodeData())
			{
				return;
			}

			$this->forgetTracesOfPreviousSession();
			$name = $activity->getName();
			$session->forgetNodeInputTrace($name, $this->startTraces[$name] ?? null);
			$this->startTraces[$name] = $startTrace;
			unset($this->inputReturnProperties[$name], $this->failedInputCalculations[$name]);
			$this->inputCollections[$name] = [];

			$propertyNames = $activity->getRawPropertyNames();
			$rawProperties = $this->readRawProperties($activity, $propertyNames);
			$returnProperties = $this->findReturnProperties($activity, $rawProperties);
			$this->inputReturnProperties[$name] = $returnProperties;
			$inputNames = $this->classifyProperties($activity, $propertyNames, $returnProperties)->inputs;
			$this->writeInputs($activity, $startTrace, [], [], self::SOURCE_ENGINE, $inputNames);
		}
		catch (\Throwable)
		{
			// the journal is an observer: a node runs and closes the same way whether its data was collected
		}
	}

	/** An already computed input: the observer never evaluates the raw value handed alongside it. */
	public function captureConsumedInput(
		\CBPActivity $activity,
		string $name,
		mixed $value,
		mixed $raw = null,
	): void
	{
		try
		{
			$trace = $this->findInputTrace($activity);
			if ($trace === null || !$this->isInput($activity, $name) || !$this->canCollect())
			{
				return;
			}

			$activityName = $activity->getName();
			unset($this->inputCollections[$activityName][$name], $this->failedInputCalculations[$activityName][$name]);
			$failed = $this->isFailedCalculation($activity, $raw, $value);
			if ($failed)
			{
				$this->failedInputCalculations[$activityName][$name] = $value;
			}
			$issues = $this->detector->check([$name => $value], $this->findPropertiesMap($activity), [$name => $failed]);
			if (!$this->canCollect())
			{
				return;
			}
			$remainingItems = self::MAX_ARRAY_ITEMS;
			if (is_array($value) && !$this->isSupportedArray($value, 1, [], $remainingItems))
			{
				$this->writeConsumedInput($trace, $name, null, $issues, true);

				return;
			}

			$normalized = $this->normalizeValue($value, $activity->getPropertyType($name) ?? []);
			$this->writeConsumedInput($trace, $name, $normalized, $issues);
		}
		catch (\Throwable)
		{
			$this->captureInputFailure($activity, $name);
		}
	}

	/** Final converted entries of a raw input map are observed in the original execution order. */
	public function captureConsumedInputItem(
		\CBPActivity $activity,
		string $name,
		string|int $key,
		mixed $value,
		mixed $raw = null,
	): void
	{
		try
		{
			$trace = $this->findInputTrace($activity);
			if ($trace === null || !$this->isInput($activity, $name) || !$this->canCollect())
			{
				return;
			}

			$activityName = $activity->getName();
			$state = $this->inputCollections[$activityName][$name] ?? [
				'values' => [], 'captured' => null, 'empty' => true, 'unresolved' => false, 'failed' => false,
			];
			$this->inputCollections[$activityName][$name] = $state;
			if ($state['failed'])
			{
				$this->captureInputFailure($activity, $name);

				return;
			}

			$issues = $this->detector->check([$name => [$value]], $this->findPropertiesMap($activity));
			if (!$this->canCollect())
			{
				return;
			}
			$state['empty'] = $state['empty'] && in_array(
				['code' => NodeValueIssueDetector::CODE_REQUIRED_EMPTY, 'property' => $name],
				$issues,
				true,
			);
			$state['unresolved'] = $state['unresolved'] || $this->isFailedCalculation($activity, $raw, $value)
				|| in_array(
					['code' => NodeValueIssueDetector::CODE_UNRESOLVED_EXPRESSION, 'property' => $name],
					$issues,
					true,
				);
			$remainingItems = self::MAX_ARRAY_ITEMS;
			if (is_array($value) && !$this->isSupportedArray($value, 1, [], $remainingItems))
			{
				$this->captureInputFailure($activity, $name);

				return;
			}

			$type = $activity->getPropertyType($name) ?? [];
			if (!$this->canCollect())
			{
				return;
			}
			if ($this->normalizer === null)
			{
				$state['values'][$key] = $value;
				if (strlen(Json::encode($state['values'])) > self::MAX_VALUE_BYTES)
				{
					$this->captureInputFailure($activity, $name);

					return;
				}
				$normalized = $state['values'];
			}
			else
			{
				$state['captured'] = $this->normalizer->appendCollectionValue(
					$state['captured'],
					$value,
					(string)($type['Type'] ?? ''),
				);
				if (!$this->canCollect())
				{
					return;
				}
				$normalized = $state['captured']?->jsonSerialize();
				if (($normalized === null && !$this->isIntentionalEmptyValue($value))
					|| strlen(Json::encode($normalized)) > self::MAX_VALUE_BYTES)
				{
					$this->captureInputFailure($activity, $name);

					return;
				}
			}

			$issues = [];
			if ($state['empty'])
			{
				$issues[] = ['code' => NodeValueIssueDetector::CODE_REQUIRED_EMPTY, 'property' => $name];
			}
			if ($state['unresolved'])
			{
				$issues[] = ['code' => NodeValueIssueDetector::CODE_UNRESOLVED_EXPRESSION, 'property' => $name];
			}
			if (!$this->writeConsumedInput($trace, $name, $normalized, $issues))
			{
				$state['values'] = [];
				$state['captured'] = null;
				$state['failed'] = true;
			}
			$this->inputCollections[$activityName][$name] = $state;
		}
		catch (\Throwable)
		{
			$this->captureInputFailure($activity, $name);
		}
	}

	public function captureInputFailure(\CBPActivity $activity, string $name): void
	{
		try
		{
			$trace = $this->findInputTrace($activity);
			if ($trace !== null && $this->isInput($activity, $name))
			{
				if (isset($this->inputCollections[$activity->getName()][$name]))
				{
					$this->inputCollections[$activity->getName()][$name]['values'] = [];
					$this->inputCollections[$activity->getName()][$name]['captured'] = null;
					$this->inputCollections[$activity->getName()][$name]['failed'] = true;
				}
				$this->writeConsumedInput($trace, $name, null, [], true);
			}
		}
		catch (\Throwable)
		{
			// Observation failures never alter activity execution.
		}
	}

	private function writeConsumedInput(
		DebugTrace $trace,
		string $name,
		mixed $normalized,
		array $issues,
		bool $failed = false,
	): bool
	{
		if (!$this->canCollect())
		{
			return false;
		}

		$data = $trace->getData() ?? [];
		$values = is_array($data['values'] ?? null) ? $data['values'] : [];
		unset($values[$name]);
		$size = strlen(Json::encode($normalized));
		if (!$failed && $size <= self::MAX_VALUE_BYTES)
		{
			$values[$name] = $normalized;
			$totalSize = 0;
			foreach ($values as $value)
			{
				$totalSize += strlen(Json::encode($value));
			}
			if ($totalSize > self::MAX_VALUES_BYTES)
			{
				unset($values[$name]);
				$failed = true;
			}
		}
		else
		{
			$failed = true;
		}
		$failures = array_values(array_diff($data['collect_failed'] ?? [], [$name]));
		if ($failed)
		{
			$failures[] = $name;
		}
		$data['values'] = $this->serializableValues($values);
		$data['issues'] = array_merge(array_values(array_filter(
			$data['issues'] ?? [],
			static fn(array $issue): bool => ($issue['property'] ?? null) !== $name,
		)), $issues);
		$data['source'] = self::SOURCE_ENGINE;
		$unobserved = array_values(array_diff($data['unobserved'] ?? [], [$name]));
		unset($data['unobserved']);
		if ($unobserved !== [])
		{
			$data['unobserved'] = $unobserved;
		}
		unset($data['collect_failed']);
		if ($failures !== [])
		{
			$data['collect_failed'] = array_values(array_unique($failures));
		}
		if (!$this->canCollect())
		{
			return false;
		}
		$trace->setData($data);
		$this->session->findDebugSession()?->queueNodeInputTraceUpdate($trace);

		return !$failed;
	}

	public function recordSourceDocument(array $documentId, ?\CBPActivity $owner = null): void
	{
		$session = $this->session->findDebugSession();
		$wasCollecting = $session?->canCollectNodeData() ?? false;
		$session?->addNodeDataSourceDocument($documentId);
		if ($wasCollecting && !$session->canCollectNodeData() && $owner !== null)
		{
			$trace = $this->findInputTrace($owner, true);
			if ($trace !== null)
			{
				$this->writeTraceData($trace, []);
				unset($this->inputCollections[$owner->getName()], $this->failedInputCalculations[$owner->getName()]);
				$session->queueNodeInputTraceUpdate($trace);
			}
		}
	}

	private function canCollect(): bool
	{
		return $this->session->findDebugSession()?->canCollectNodeData() ?? false;
	}

	private function isInput(\CBPActivity $activity, string $name): bool
	{
		$names = $this->classifyProperties(
			$activity,
			[$name],
			$this->inputReturnProperties[$activity->getName()] ?? null,
		);

		return in_array($name, $names->inputs, true);
	}

	private function findInputTrace(\CBPActivity $activity, bool $allowStopped = false): ?DebugTrace
	{
		$session = $this->session->findDebugSession();
		if ($session === null || $session->isTestRun()
			|| (!$allowStopped && !$session->canCollectNodeData())
			|| $activity->executionStatus === \CBPActivityExecutionStatus::Closed)
		{
			return null;
		}

		$this->forgetTracesOfPreviousSession();
		$name = $activity->getName();
		if (isset($this->startTraces[$name]))
		{
			return $this->startTraces[$name];
		}

		$session = $this->session->findDebugSession();
		$id = $session?->getNodeInputTraceId($name);
		if ($id === null)
		{
			return null;
		}

		$trace = (new DebugTraceRepository())->first($id);
		if (
			$trace?->getDebugSessionId() !== $session->getId()
			|| $trace->getKey() !== 'CBPWorkflow::executeActivity'
			|| ($trace->getContext()['name'] ?? null) !== $name
		)
		{
			return null;
		}

		$this->startTraces[$name] = $trace;
		$this->inputReturnProperties[$name] = $this->findReturnProperties($activity);

		return $trace;
	}

	/**
	 * Values the activity prepared for itself. They replace the whole set of the inputs of the node, because
	 * they are what its logic really ran on.
	 *
	 * @param array<string, mixed> $preparedProperties
	 */
	public function captureActivityInputs(\CBPActivity $activity, array $preparedProperties): void
	{
		try
		{
			if (!$this->canCollect())
			{
				return;
			}

			$this->forgetTracesOfPreviousSession();

			$startTrace = $this->findInputTrace($activity);
			if ($startTrace === null)
			{
				return;
			}

			$names = $this->classifyProperties(
				$activity,
				array_keys($preparedProperties),
				$this->inputReturnProperties[$activity->getName()] ?? [],
			);
			$this->writeInputs(
				$activity,
				$startTrace,
				$names->inputs,
				$preparedProperties,
				self::SOURCE_ACTIVITY,
				$startTrace->getData()['unobserved'] ?? [],
			);
		}
		catch (\Throwable)
		{
			// as in captureEngineInputs(): collecting the data of a node never breaks the run
		}
	}

	/**
	 * What the node returned and the port the flow leaves it by, written into the trace of its outcome. Only
	 * the outputs of the node reach it: its inputs are the matter of the trace of the start.
	 */
	public function captureOutputs(\CBPActivity $activity, DebugTrace $outcomeTrace): void
	{
		try
		{
			if (!$this->canCollect())
			{
				$this->writeTraceData($outcomeTrace, self::getOutcomePortData($outcomeTrace));

				return;
			}

			$names = $this->classifyProperties($activity, $activity->getRawPropertyNames());
			$collected = $this->collectValues($activity, $names->outputs);
			if (!$this->canCollect())
			{
				$this->writeTraceData($outcomeTrace, self::getOutcomePortData($outcomeTrace));

				return;
			}

			$data = ['values' => $this->serializableValues($collected['values'])]
				+ self::getOutcomePortData($outcomeTrace);
			if ($collected['failed'] !== [])
			{
				$data['collect_failed'] = $collected['failed'];
			}

			$this->writeTraceData($outcomeTrace, $data);
		}
		catch (\Throwable)
		{
			// as in captureEngineInputs(): collecting the data of a node never breaks the run
		}
		finally
		{
			$this->freezeInputs($activity);
		}
	}

	private function freezeInputs(\CBPActivity $activity): void
	{
		$this->forgetTracesOfPreviousSession();
		$name = $activity->getName();
		$this->session->findDebugSession()?->forgetNodeInputTrace($name, $this->startTraces[$name] ?? null);
		unset(
			$this->startTraces[$name], $this->inputReturnProperties[$name],
			$this->inputCollections[$name], $this->failedInputCalculations[$name],
		);
	}

	/**
	 * One trace per written variable: its name, the value as the journal keeps it and the node that wrote it.
	 * A value beyond the budget leaves the trace without the `value` key at all - the name of the variable is
	 * still worth knowing, the overflown value is not worth the whole flush of the session.
	 */
	public function traceVariable(\CBPActivity $activity, string $name, mixed $value): void
	{
		try
		{
			if (!$this->canCollect())
			{
				$data = ['activity_name' => $activity->getName()];
			}
			else
			{
				$captured = $this->captureVariableValue($activity, $name, $value);

				if (!$this->canCollect())
				{
					return;
				}

				$data = ['variable' => $name];
				if ($captured['written'])
				{
					$data['value'] = $captured['value'];
				}
				$data['activity_name'] = $activity->getName();
				if (!$captured['written'])
				{
					$data['collect_failed'] = [$name];
				}
			}

			$this->session->addTrace(
				TraceType::Variable,
				self::VARIABLE_TRACE_KEY,
				self::variableTraceMessage(),
				null,
				$data,
			);
		}
		catch (\Throwable)
		{
			// as in captureEngineInputs(): writing the record of a variable never breaks the run
		}
	}

	/** @return array{output_port?: string} */
	public static function getOutcomePortData(DebugTrace $trace): array
	{
		$context = $trace->getContext() ?? [];
		$port = $context['output_port'] ?? null;
		if (($context['result'] ?? null) !== 'succeeded' || !is_int($port) || $port < 0)
		{
			return [];
		}

		return ['output_port' => 'o' . $port];
	}

	/** @param list<string> $inputNames */
	private function writeInputs(
		\CBPActivity $activity,
		DebugTrace $trace,
		array $inputNames,
		array $given,
		string $source,
		array $unobserved,
	): void
	{
		$collected = $this->collectValues($activity, $inputNames, $given);
		if (!$this->canCollect())
		{
			return;
		}
		$name = $activity->getName();
		$failedCalculations = [];
		foreach ($this->failedInputCalculations[$name] ?? [] as $property => $expression)
		{
			if (($collected['computed'][$property] ?? null) === $expression)
			{
				$failedCalculations[$property] = true;
			}
		}

		$data = [
			'values' => $this->serializableValues($collected['values']),
			'issues' => $this->detector->check(
				$collected['computed'],
				$this->findPropertiesMap($activity),
				$failedCalculations,
			),
			'source' => $source,
		];
		$failed = $collected['failed'];
		if ($failed !== [])
		{
			$data['collect_failed'] = $failed;
		}
		$this->addUnobserved($data, array_values(array_diff($unobserved, $inputNames)));
		if (($trace->getData()['unobserved_truncated'] ?? false) === true)
		{
			$data['unobserved_truncated'] = true;
		}

		if ($this->canCollect())
		{
			$this->writeTraceData($trace, $data);
			$this->session->findDebugSession()?->queueNodeInputTraceUpdate($trace);
		}
	}

	/** @param list<string> $names */
	private function addUnobserved(array &$data, array $names): void
	{
		$bounded = [];
		$size = 2;
		foreach ($names as $name)
		{
			$nextSize = $size + strlen(Json::encode($name)) + ($bounded === [] ? 0 : 1);
			if ($nextSize > self::MAX_UNOBSERVED_BYTES)
			{
				$data['unobserved_truncated'] = true;

				break;
			}
			$size = $nextSize;
			$bounded[] = $name;
		}
		if ($bounded !== [])
		{
			$data['unobserved'] = $bounded;
		}
	}

	/**
	 * Values of the named properties: the computed ones for the detector, the normalized ones for the journal
	 * and the names of those that reached neither.
	 *
	 * @param list<string> $names
	 * @param array<string, mixed>|null $given already computed values; null reads raw output values
	 * @return array{computed: array, values: array, failed: list<string>, failedCalculations: array<string, bool>}
	 */
	private function collectValues(
		\CBPActivity $activity,
		array $names,
		?array $given = null,
	): array
	{
		$computed = [];
		$values = [];
		$failed = [];
		$failedCalculations = [];
		$budget = self::MAX_VALUES_BYTES;

		foreach ($names as $name)
		{
			if (!$this->canCollect())
			{
				break;
			}
			try
			{
				if ($given !== null)
				{
					$value = $given[$name] ?? null;
				}
				else
				{
					$raw = $activity->getRawPropertyValue($name);
					if (!$this->canCollect())
					{
						break;
					}
					$remainingItems = self::MAX_ARRAY_ITEMS;
					if (is_array($raw) && !$this->isSupportedArray($raw, 1, [], $remainingItems))
					{
						throw new \InvalidArgumentException('Trace array exceeds supported traversal bounds');
					}

					$value = $raw;
				}
				if (!$this->canCollect())
				{
					break;
				}
				$computed[$name] = $value;
				$normalized = $this->normalizeValue($value, $activity->getPropertyType($name) ?? []);

				$size = strlen(Json::encode($normalized));
				if ($size > self::MAX_VALUE_BYTES || $size > $budget)
				{
					$failed[] = $name;

					continue;
				}

				$budget -= $size;
				$values[$name] = $normalized;
			}
			catch (\Throwable)
			{
				$failed[] = $name;
			}
		}

		return [
			'computed' => $computed,
			'values' => $values,
			'failed' => $failed,
			'failedCalculations' => $failedCalculations,
		];
	}

	private function isFailedCalculation(\CBPActivity $activity, mixed $raw, mixed $computed): bool
	{
		if (
			!is_string($raw)
			|| $raw !== $computed
			|| strlen($raw) > self::MAX_VALUE_BYTES
			|| preg_match(\CBPActivity::CalcPattern, $raw) !== 1
		)
		{
			return false;
		}

		$parser = new Parser($activity);
		if ($parser->parse($raw) !== false)
		{
			return false;
		}

		foreach ($parser->getErrors() as [$code])
		{
			if (in_array($code, [3, 4, 5], true))
			{
				return true;
			}
		}

		return false;
	}

	/** A3 enumerates every leaf, including those beyond its prefix, so shared arrays need a work bound too. */
	private function isSupportedArray(array $value, int $depth, array $referencePath, int &$remainingItems): bool
	{
		if ($depth > self::MAX_ARRAY_DEPTH)
		{
			return false;
		}

		foreach ($value as $key => $item)
		{
			if ($remainingItems-- <= 0)
			{
				return false;
			}

			if (!is_array($item))
			{
				continue;
			}

			$childPath = $referencePath;
			$referenceId = \ReflectionReference::fromArrayElement($value, $key)?->getId();
			if ($referenceId !== null)
			{
				if (isset($childPath[$referenceId]))
				{
					return false;
				}

				$childPath[$referenceId] = true;
			}

			if (!$this->isSupportedArray($item, $depth + 1, $childPath, $remainingItems))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Value of one written variable, with the same normalization and the same budget the values of a node get.
	 *
	 * @return array{written: bool, value: mixed}
	 */
	private function captureVariableValue(\CBPActivity $activity, string $name, mixed $value): array
	{
		try
		{
			$normalized = $this->normalizeValue($value, $activity->getVariableType($name) ?? []);
			if (strlen(Json::encode($normalized)) > self::MAX_VALUE_BYTES)
			{
				return ['written' => false, 'value' => null];
			}

			return ['written' => true, 'value' => $normalized];
		}
		catch (\Throwable)
		{
			return ['written' => false, 'value' => null];
		}
	}

	/**
	 * Value as the journal keeps it. The meaningful cut belongs to the normalizer; with none at hand the value
	 * is written exactly as it was computed.
	 *
	 * @param array $fieldType type descriptor of the property or of the variable
	 */
	private function normalizeValue(mixed $value, array $fieldType): mixed
	{
		if (!$this->canCollect())
		{
			throw new \LogicException('Node data collection has stopped');
		}

		$remainingItems = self::MAX_ARRAY_ITEMS;
		if (is_array($value) && !$this->isSupportedArray($value, 1, [], $remainingItems))
		{
			throw new \InvalidArgumentException('Trace array exceeds supported traversal bounds');
		}

		if ($this->normalizer === null && !$value instanceof UserIterator)
		{
			return $value;
		}

		// a chain of employees is never written as it is: its object encodes to its issued steps only
		$captured = ($this->normalizer ?? new TraceValueNormalizer())->capture(
			$value,
			(string)($fieldType['Type'] ?? ''),
			\CBPHelper::getBool($fieldType['Multiple'] ?? null),
			mode: 'trace',
		);
		if (!$this->canCollect())
		{
			throw new \LogicException('Node data collection has stopped');
		}
		if ($captured === null && !$this->isIntentionalEmptyValue($value))
		{
			throw new \InvalidArgumentException('Trace value cannot be normalized');
		}

		return $captured?->jsonSerialize();
	}

	private function isIntentionalEmptyValue(mixed $value): bool
	{
		return is_array($value)
			? array_filter($value, static fn($item) => $item !== null && $item !== '') === []
			: $value === null || $value === '';
	}

	/**
	 * The phrase of the trace lives next to the legacy class that writes a variable: the mechanics moved here,
	 * the translations of every locale did not.
	 */
	private static function variableTraceMessage(): string
	{
		Loc::loadMessages(dirname(__DIR__, 4) . '/classes/general/activity.php');

		return Loc::getMessage('BPGA_DEBUG_TRACE_SET_VARIABLE') ?? '';
	}

	/** @param list<string> $propertyNames */
	private function classifyProperties(
		\CBPActivity $activity,
		array $propertyNames,
		?array $returnProperties = null,
	): NodePropertyNames
	{
		return $this->classifier->classify(
			$propertyNames,
			$returnProperties ?? $this->findReturnProperties($activity),
			Container::instance()->getUnifiedPanelDescriptorProvider()->getServicePropertyNames(),
		);
	}

	/**
	 * RETURN map of the activity with ADDITIONAL_RESULT expanded. The expanded part is declared inside the
	 * properties of the node itself, which is the only reason they are handed over; a property whose value
	 * cannot be read is left out of the map instead of costing the whole verdict.
	 *
	 * @return array<string, mixed>
	 */
	private function findReturnProperties(\CBPActivity $activity, ?array $properties = null): array
	{
		return \CBPRuntime::getRuntime()->getActivityReturnProperties([
			'Type' => $activity->getType(),
			'Properties' => $properties ?? $this->readRawProperties($activity, $activity->getRawPropertyNames()),
		]);
	}

	/** @param list<string> $names */
	private function readRawProperties(\CBPActivity $activity, array $names): array
	{
		$properties = [];
		foreach ($names as $name)
		{
			if (!$this->canCollect())
			{
				break;
			}
			try
			{
				$properties[$name] = $activity->getRawPropertyValue($name);
			}
			catch (\Throwable)
			{
				// a property that cannot even be read tells the map nothing; the rest of the verdict stands
			}
		}

		return $properties;
	}

	/** @return array<string, array> settings form map of the activity, the source of `Required` */
	private function findPropertiesMap(\CBPActivity $activity): array
	{
		return $activity instanceof BaseActivity ? $activity::getPropertiesDialogMap() : [];
	}

	/**
	 * An empty set of values is written as an object: `Json::encode()` of an empty PHP array gives `[]`, and
	 * the journal reads `values` as a map of property names.
	 *
	 * @param array<string, mixed> $values
	 */
	private function serializableValues(array $values): array|\stdClass
	{
		return $values === [] ? (object)[] : $values;
	}

	/** @param array<string, mixed> $data */
	private function writeTraceData(DebugTrace $trace, array $data): void
	{
		$existing = $trace->getData() ?? [];
		foreach (self::OWN_DATA_KEYS as $key)
		{
			unset($existing[$key]);
		}

		$trace->setData(array_merge($existing, $data));
	}

	/**
	 * The map of the start traces belongs to one session: the traces of a session that is no longer current
	 * are forgotten, so the values of this run never reach the journal of another one.
	 */
	private function forgetTracesOfPreviousSession(): void
	{
		$currentSession = $this->session->findDebugSession();
		if ($currentSession === $this->rememberedSession)
		{
			return;
		}

		$this->startTraces = [];
		$this->inputReturnProperties = [];
		$this->inputCollections = [];
		$this->failedInputCalculations = [];
		$this->rememberedSession = $currentSession;
	}
}
