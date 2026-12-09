<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Internal\Entity\Activity\Interface\FlowCompositeActivity;
use Bitrix\Bizproc\Internal\Entity\Activity\Interface\FlowOutputMultiplicity;
use Bitrix\Bizproc\Internal\Entity\Activity\Interface\FlowOutputSnapshots;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Public\Activity\Structure\FlowDirectedActivity;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockInputService;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockValueService;
use Bitrix\Main\Localization\Loc;

final class CBPNodeSubWorkflowActivity extends FlowDirectedActivity implements
	FlowCompositeActivity,
	FlowOutputMultiplicity,
	FlowOutputSnapshots
{
	public const NO_OUTPUT_PORT = -1;
	public const EXEC_LIMIT = 1000;

	private array $queuePortIds = [];
	private int $execCounter = 0;
	private int $execCycle = 0;
	private ?string $outputEndpoint = null;
	private int $outputMultiplicity = 0;
	private array $outputFrames = [];
	private bool $contractValuesEvaluated = false;
	private array $clearedInputIds = [];
	private int $completedPasses = 0;
	private ?int $admittedSnapshotGeneration = null;
	/** Snapshots up to this generation are superseded by a later completed pass admitted with one of them. */
	private int $supersededSnapshotGeneration = 0;

	public function __construct(string $name)
	{
		parent::__construct($name);
		$this->arProperties += [
			'DefinitionId' => '',
			'InputValues' => [],
			'InputTypes' => [],
			'Outputs' => [],
			'InputNames' => [],
			'OutputNames' => [],
			'MaterializationError' => '',
		];
	}

	public function initializeFromArray($arParams)
	{
		parent::initializeFromArray($arParams);
		if (!is_array($arParams))
		{
			return;
		}
		foreach (['TemplateBlockInputPolicy', 'InputRules', 'ConnectedInputPorts'] as $name)
		{
			if (array_key_exists($name, $arParams))
			{
				$this->arProperties[$name] = $arParams[$name];
			}
		}
	}

	public function executeWithPayload(ExecutionPayload $payload): int
	{
		$this->queuePortIds[] = $payload->getInputPort();

		return $this->execute();
	}

	public function __get($name)
	{
		if ($this->contractValuesEvaluated)
		{
			$inputs = $this->getRawProperty('InputTypes');
			$outputs = $this->getRawProperty('Outputs');
			if (isset($inputs[$name]) || isset($outputs[$name]))
			{
				// Contract values are already evaluated; a string pair may resemble a legacy reference.
				return $this->getRawPropertyValue($name);
			}
		}

		return parent::__get($name);
	}

	protected function getRawProperty($name)
	{
		if (isset($this->clearedInputIds[$name]))
		{
			// Null must mask an older carrier in the root's read-only property storage too.
			return null;
		}

		return parent::getRawProperty($name);
	}

	public function prepareFlowAdmission(?ExecutionPayload $payload): void
	{
		if ($payload !== null)
		{
			$this->admittedSnapshotGeneration = $payload->getPropertyContextGeneration($this->getName());
		}

		parent::prepareFlowAdmission($payload);
	}

	public function isOutputSnapshotCurrent(int $generation): bool
	{
		return $generation > $this->supersededSnapshotGeneration;
	}

	protected function reInitialize()
	{
		$this->contractValuesEvaluated = false;
		$this->clearedInputIds = [];
		parent::reInitialize();
	}

	public function execute(): int
	{
		$this->contractValuesEvaluated = false;
		$this->execCounter = 0;
		$this->execCycle = $this->getExecutionCycle();
		$this->outputPortId = self::NO_OUTPUT_PORT;
		$this->outputEndpoint = null;
		$this->outputMultiplicity = 0;
		$this->outputFrames = [];
		$inputTypes = $this->getRawProperty('InputTypes');
		$outputs = $this->getRawProperty('Outputs');
		$this->setPropertiesTypes([...$inputTypes, ...$outputs]);
		$portPolicy = array_key_exists('TemplateBlockInputPolicy', $this->arProperties);
		if ($portPolicy)
		{
			$inputIds = array_keys($inputTypes);
			$this->clearedInputIds = array_fill_keys($inputIds, true);
			foreach ($inputIds as $id)
			{
				$this->arProperties[$id] = null;
			}
			$port = $this->queuePortIds[0] ?? 0;
			$rules = $this->getRawProperty('InputRules');
			$selected = null;
			if ($this->getRawProperty('TemplateBlockInputPolicy') === 1 && is_array($rules)
				&& is_array($this->getRawProperty('InputValues')))
			{
				try
				{
					TemplateBlockInputService::validateMaterializedRules($inputTypes, $rules);
					$selected = TemplateBlockInputService::forMaterializedPort($inputTypes, $rules, 'i' . $port);
				}
				catch (\Bitrix\Main\ArgumentException)
				{
					$selected = null;
				}
			}
			if ($selected === null)
			{
				$this->writeToTrackingService(Loc::getMessage('BPNSWA_MATERIALIZATION_ERROR'));
				$this->setStatus(CBPActivityExecutionStatus::Faulting);
				$this->queuePortIds = [];

				return CBPActivityExecutionStatus::Closed;
			}
			$this->queuePortIds = [$port];
			$inputTypes = $selected;
		}
		$values = $this->getRawProperty('InputValues');
		foreach ($inputTypes as $id => $type)
		{
			if ($portPolicy || (int)$this->getRawProperty('TemplateBlockValuePolicy') === 1)
			{
				$valueService = $this->valueService();
				$resolved = $valueService->resolve($type, $values, $id,
					fn(mixed $value): mixed => $this->evaluateInput($value, $type['Type']));
				if (!$resolved->isSuccess())
				{
					$this->writeToTrackingService(implode('; ', $resolved->getErrorMessages()));
					$this->executionResult = CBPActivityExecutionResult::Faulted;
					if ($portPolicy)
					{
						$this->setStatus(CBPActivityExecutionStatus::Faulting);
						$this->queuePortIds = [];
					}

					return CBPActivityExecutionStatus::Closed;
				}
				$this->arProperties[$id] = $valueService->normalize($type, $resolved->getData()['value']);
				if ($this->arProperties[$id] !== null)
				{
					unset($this->clearedInputIds[$id]);
				}
			}
			else
			{
				$this->arProperties[$id] = $this->evaluateValue($values[$id] ?? null, $type);
			}
		}
		foreach ($outputs as $id => $output)
		{
			$this->arProperties[$id] = null;
		}
		$this->contractValuesEvaluated = true;
		$this->trackPort('BPNSWA_TRACK_ENTRY', implode(', ', array_map(
			static fn(int $port): string => 'i' . $port,
			$this->queuePortIds,
		)));

		if ($this->startChildFlow())
		{
			return CBPActivityExecutionStatus::Executing;
		}

		$this->finishPass();

		return CBPActivityExecutionStatus::Closed;
	}

	protected function getStartActivityNames(): array
	{
		$inputs = $this->getRawProperty('InputNames');
		$names = [];
		foreach ($this->queuePortIds as $port)
		{
			array_push($names, ...(array)($inputs[$port] ?? []));
		}

		return $names;
	}

	protected function onDeadEndReached(CBPActivity $lastActivity): array
	{
		$this->selectOutputPort($lastActivity);

		return [];
	}

	public function onEvent(CBPActivity $sender, $arEventParameters = []): void
	{
		if ($sender->executionResult === CBPActivityExecutionResult::Succeeded)
		{
			$this->selectOutputPort($sender);
			$endpoint = static::createOutputName($sender->getName(), $sender->getOutputPortId());
			if ($this->outputEndpoint === $endpoint)
			{
				$this->outputMultiplicity++;
				$this->captureOutputFrame();
			}
		}

		parent::onEvent($sender, $arEventParameters);
	}

	public function getOutputMultiplicity(): int
	{
		return max(1, $this->outputMultiplicity);
	}

	public function getOutputFrames(): array
	{
		return array_map(static fn(ExecutionPayload $frame): ExecutionPayload => clone $frame, $this->outputFrames);
	}

	private function captureOutputFrame(): void
	{
		$fields = [];
		foreach ($this->getRawProperty('Outputs') as $id => $output)
		{
			$fields[$id] = ['type' => $output, 'value' => $this->evaluateValue($output['Source'], $output)];
		}
		$this->outputFrames[] = (new ExecutionPayload())
			->setParentName($this->getName())
			->setParentPort($this->outputPortId)
			->setPropertyContextFrom($this->getFlowAdmission())
			->setPropertyContextEntry($this->getName(), $fields, $this->completedPasses + 1)
		;
	}

	protected function executeActivity(CBPActivity $sender, CBPActivity $activity, int $inputPort): void
	{
		// The limit holds within one run of the process, as the one of the root does: a loop that waits is
		// resumed in a new run and starts counting anew.
		$cycle = $this->getExecutionCycle();
		if ($cycle !== $this->execCycle)
		{
			$this->execCycle = $cycle;
			$this->execCounter = 0;
		}
		if (++$this->execCounter > self::EXEC_LIMIT)
		{
			throw new CBPInvalidOperationException(Loc::getMessage('BPNSWA_EXEC_LIMIT'));
		}

		parent::executeActivity($sender, $activity, $inputPort);
	}

	protected function close(): void
	{
		$this->finishPass();
		parent::close();
	}

	public static function validateProperties(
		$arTestProperties = [], ?CBPWorkflowTemplateUser $user = null,
		?TemplateBlockValueService $valueService = null,
	): array
	{
		$errors = [];
		if (array_key_exists('TemplateBlockInputPolicy', $arTestProperties))
		{
			$errors = self::validatePortInputs($arTestProperties, $valueService);
		}
		else
		{
			foreach ($arTestProperties['InputTypes'] ?? [] as $id => $type)
			{
				if (($arTestProperties['TemplateBlockValuePolicy'] ?? null) === 1)
				{
					$resolved = ($valueService ?? new TemplateBlockValueService())
						->resolve($type, $arTestProperties['InputValues'] ?? [], $id)
					;
					foreach ($resolved->getErrors() as $error)
					{
						$errors[] = (array)$error->getCustomData() + ['code' => $error->getCode(),
							'message' => $error->getMessage(), 'parameter' => 'InputValues.' . $id];
					}
				}
				else
				{
					if (CBPHelper::getBool($type['Required'] ?? false)
						&& CBPHelper::isEmptyValue($arTestProperties['InputValues'][$id] ?? null))
					{
						$errors[] = [
							'code' => 'NotExist',
							'parameter' => 'InputValues.' . $id,
							'message' => Loc::getMessage('BPNSWA_REQUIRED_INPUT', ['#NAME#' => $type['Name'] ?? $id]),
						];
					}
				}
			}
		}
		if (!empty($arTestProperties['MaterializationError']))
		{
			$errors[] = [
				'code' => 'MaterializationError',
				'parameter' => 'DefinitionId',
				'message' => Loc::getMessage('BPNSWA_MATERIALIZATION_ERROR'),
			];
		}

		return [...$errors, ...parent::validateProperties($arTestProperties, $user)];
	}

	private static function validatePortInputs(
		array $properties,
		?TemplateBlockValueService $valueService,
	): array
	{
		$rules = $properties['InputRules'] ?? null;
		$connected = $properties['ConnectedInputPorts'] ?? null;
		$catalog = $properties['InputTypes'] ?? null;
		$invalid = static fn(mixed $port = '', mixed $field = ''): array => [[
			'code' => 'MaterializationError', 'message' => Loc::getMessage('BPNSWA_MATERIALIZATION_ERROR'),
			'parameter' => 'InputRules', 'portId' => is_string($port) ? $port : '',
			'fieldId' => is_string($field) ? $field : '',
		]];
		if ($properties['TemplateBlockInputPolicy'] !== 1 || !is_array($rules)
			|| !is_array($connected) || !array_is_list($connected) || !is_array($catalog)
			|| !is_array($properties['InputValues'] ?? []))
		{
			return $invalid();
		}
		try
		{
			TemplateBlockInputService::validateMaterializedRules($catalog, $rules);
		}
		catch (\Bitrix\Main\ArgumentException $error)
		{
			$issue = method_exists($error, 'getErrors') ? $error->getErrors()[0] : [];

			return $invalid($issue['portId'] ?? '', $issue['fieldId'] ?? '');
		}
		foreach ($connected as $portId)
		{
			if (!is_string($portId) || !array_key_exists($portId, $rules))
			{
				return $invalid($portId);
			}
		}
		$errors = [];
		$valueService ??= new TemplateBlockValueService();
		foreach (array_unique($connected) as $portId)
		{
			$descriptors = TemplateBlockInputService::forMaterializedPort($catalog, $rules, $portId);
			foreach ($descriptors as $id => $descriptor)
			{
				$resolved = $valueService->resolve($descriptor, $properties['InputValues'] ?? [], $id);
				foreach ($resolved->getErrors() as $error)
				{
					$errors[] = array_replace((array)$error->getCustomData(), [
						'code' => $error->getCode(), 'message' => $error->getMessage(),
						'parameter' => 'InputValues.' . $id, 'portId' => $portId, 'fieldId' => $id,
					]);
				}
			}
		}

		return $errors;
	}

	public static function validateChild($childActivity, $bFirstChild = false, $childActivityData = []): array
	{
		static::includeActivityFile($childActivity);
		$class = 'CBP' . $childActivity;
		$isForbidden = is_a($class, IBPTriggerActivity::class, true) || is_a($class, self::class, true);
		if (!$isForbidden && !empty($childActivityData['Children']))
		{
			$isForbidden = !static::isServedByUnifiedPanel($childActivity)
				&& !is_a($class, FlowCompositeActivity::class, true)
			;
		}
		$errors = [];
		if ($isForbidden)
		{
			$errors[] = [
				'code' => 'WrongChildType',
				'message' => Loc::getMessage('BPNSWA_INVALID_CHILD'),
			];
		}

		return [...$errors, ...parent::validateChild($childActivity, $bFirstChild, $childActivityData)];
	}

	private function getExecutionCycle(): int
	{
		$root = $this->getRootActivity();

		return $root instanceof CBPNodeWorkflowActivity ? $root->getExecutionCycle() : 0;
	}

	private function selectOutputPort(CBPActivity $activity): void
	{
		$outputs = $this->getRawProperty('OutputNames');
		$name = static::createOutputName($activity->getName(), $activity->getOutputPortId());
		if ($this->outputPortId === self::NO_OUTPUT_PORT && isset($outputs[$name]))
		{
			$this->outputPortId = (int)$outputs[$name];
			$this->outputEndpoint = $name;
		}
	}

	private function finishPass(): void
	{
		$finalFields = [];
		foreach ($this->getRawProperty('Outputs') as $id => $output)
		{
			$this->arProperties[$id] = $this->evaluateValue($output['Source'], $output);
			$finalFields[$id] = ['type' => $output, 'value' => $this->arProperties[$id]];
		}
		if ($this->outputMultiplicity === 1)
		{
			// A single boundary completion may precede an internal branch supplying the final outputs.
			$this->outputFrames[0]->setPropertyContextEntry($this->getName(), $finalFields, $this->completedPasses + 1);
		}
		$this->completedPasses++;
		if ($this->admittedSnapshotGeneration !== null)
		{
			$this->supersededSnapshotGeneration = max(
				$this->supersededSnapshotGeneration,
				$this->admittedSnapshotGeneration,
			);
			$this->admittedSnapshotGeneration = null;
		}
		$this->queuePortIds = [];
		$this->trackPort(
			$this->outputPortId === self::NO_OUTPUT_PORT ? 'BPNSWA_TRACK_NO_EXIT' : 'BPNSWA_TRACK_EXIT',
			'o' . $this->outputPortId,
		);
	}

	private function valueService(): TemplateBlockValueService
	{
		$root = $this->getRootActivity();

		return new TemplateBlockValueService(
			function (array $source) use ($root): array|false|null {
				switch ($source[0])
				{
					case \Bitrix\Bizproc\Workflow\Template\SourceType::Variable:
						return $root->getVariableType($source[1]) ?: false;
					case \Bitrix\Bizproc\Workflow\Template\SourceType::Constant:
						return $root->getConstantType($source[1]) ?: false;
					case \Bitrix\Bizproc\Workflow\Template\SourceType::Parameter:
						return $root->getTemplatePropertyType($source[1]) ?: false;
					case \Bitrix\Bizproc\Workflow\Template\SourceType::DocumentField:
						$fields = $this->workflow->getService('DocumentService')->getDocumentFields($this->getDocumentType());

						$service = TemplateBlockValueService::class;

						return $service::findDocumentField((array)$fields, $source[1]);
					case \Bitrix\Bizproc\Workflow\Template\SourceType::GlobalVariable:
						return \Bitrix\Bizproc\Workflow\Type\GlobalVar::getVisibleById($source[1], $this->getDocumentType()) ?: false;
					case \Bitrix\Bizproc\Workflow\Template\SourceType::GlobalConstant:
						return \Bitrix\Bizproc\Workflow\Type\GlobalConst::getVisibleById($source[1], $this->getDocumentType()) ?: false;
					case \Bitrix\Bizproc\Workflow\Template\SourceType::System:
						return \Bitrix\Bizproc\Workflow\Template\SystemValueCatalog::getValueType(
							$source[1],
							$source[2],
						) ?? false;
					case \Bitrix\Bizproc\Workflow\Template\SourceType::Activity:
						if ($source[1] === 'TemplateBlockInput')
						{
							return false;
						}
						foreach ($root->walkRecursive() as $activity)
						{
							if ($activity->getName() === $source[1])
							{
								for ($parent = $activity->parent; $parent !== null; $parent = $parent->parent)
								{
									if ($parent instanceof self)
									{
										return false;
									}
								}

								return $activity->getPropertyType($source[2]) ?: false;
							}
						}

						return null;
				}

				return false;
			},
			$this->getDocumentType(),
		);
	}

	/**
	 * A formula is typed by the engine only when given the type, as a property of that type is, while a reference
	 * is read as is. A list is evaluated item by item, merging an expression result as the engine merges it.
	 */
	private function evaluateInput(mixed $value, string $type): mixed
	{
		$isLiteral = static fn(mixed $item): bool => is_string($item) && !self::isExpression($item)
			&& self::findExpressions($item) === [] && preg_match(self::CalcInlinePattern, $item) !== 1;
		// Only two literal strings may name an [object, field] source; computed items stay values.
		$isPair = is_array($value) && count($value) === 2
			&& $isLiteral($value[0] ?? null) && $isLiteral($value[1] ?? null);
		if (!is_array($value) || !array_is_list($value) || $isPair)
		{
			return $this->parseValue(
				$value,
				is_string($value) && preg_match(self::CalcPattern, $value) === 1 ? $type : null,
			);
		}
		$result = [];
		foreach ($value as $item)
		{
			$evaluated = $this->evaluateInput($item, $type);
			if (is_string($item) && is_array($evaluated))
			{
				$result = array_merge($result, $evaluated);
			}
			else
			{
				$result[] = $evaluated;
			}
		}

		return $result;
	}

	private function evaluateValue(mixed $value, array $type): mixed
	{
		$value = $this->parseValue($value, $type['Type']);
		$documentService = $this->workflow->getService('DocumentService');
		$fieldType = $documentService->getFieldTypeObject($this->getDocumentType(), $type);
		if ($fieldType !== null)
		{
			$fieldType->setValue($value);
			$value = $fieldType->getValue();
		}

		return $value;
	}

	private function trackPort(string $key, string $port): void
	{
		$this->writeToTrackingService(Loc::getMessage($key, ['#TITLE#' => $this->Title, '#PORT#' => $port]));
	}
}
