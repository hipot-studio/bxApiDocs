<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Activity;

use Bitrix\Bizproc\Activity\Enum\Joiner;
use Bitrix\Bizproc\Activity\Trigger\TriggerParameters;
use Bitrix\Bizproc\Activity\Trigger\TriggerRule;
use Bitrix\Bizproc\Internal\Config\FieldsFrameworkFeature;
use Bitrix\Bizproc\Internal\Entity\Workflow\ExecutionPayload;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Internal\Service\LastValues\CaptureService;
use Bitrix\Bizproc\Internal\Service\LastValues\RuntimeIntegration;
use Bitrix\Bizproc\Internal\Service\LastValues\TriggerContextResolver;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Internal\Entity\Workflow\TestRunContext;
use Bitrix\Bizproc\Public\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Public\Entity\Trigger\Section;
use Bitrix\Main\Loader;

abstract class BaseTrigger extends \CBPActivity implements \IBPTriggerActivity, \IBPConfigurableActivity
{
	private ?int $lastValuesCompletedEventId = null;

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors,
	): bool
	{
		return static::applyPropertiesDialogValues(
			$documentType,
			$activityName,
			$workflowTemplate,
			$workflowParameters,
			$workflowVariables,
			$currentValues,
			$errors,
		);
	}

	protected static function applyPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors,
	): bool
	{
		$currentValues = is_array($currentValues) ? $currentValues : [];
		$errors = [];
		$properties = [];

		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		$map = static::getPropertiesMap($documentType, $currentValues);
		$dependentSettingsErrors = [];
		if (FieldsFrameworkFeature::isEnabled())
		{
			$currentValues = static::applyDependentSettings($map, $currentValues, $dependentSettingsErrors);
		}

		foreach ($map as $id => $property)
		{
			$value = $documentService->getFieldInputValue(
				$documentType,
				$property,
				$property['FieldName'],
				$currentValues,
				$errors,
			);

			if (!empty($errors))
			{
				array_push($errors, ...$dependentSettingsErrors);

				return false;
			}

			$properties[$id] = $value;
		}

		$user = new \CBPWorkflowTemplateUser(\CBPWorkflowTemplateUser::CurrentUser);
		$errors = [...static::validateProperties($properties, $user), ...$dependentSettingsErrors];
		if ($errors)
		{
			return false;
		}

		$properties = static::preparePropertiesDialogValues($documentType, $properties, $currentValues);
		$currentActivity = &\CBPWorkflowTemplateLoader::findActivityByName($workflowTemplate, $activityName);
		$currentActivity['Properties'] = $properties;

		return true;
	}

	protected static function preparePropertiesDialogValues(
		array $documentType,
		array $properties,
		array $currentValues,
	): array
	{
		return $properties;
	}

	public function createApplyRules(): array
	{
		return ['Properties' => $this->getAllProperties()];
	}

	protected function getAllProperties(): array
	{
		$allProperties = $this->arProperties;
		unset($allProperties['Title']);

		$properties = [];
		foreach (array_keys($allProperties) as $key)
		{
			$properties[$key] = $this->arProperties[$key];
		}

		return $properties;
	}

	/**
	 * @param TriggerRule[] $rules
	 * @param TriggerParameters $parameters
	 *
	 * @return bool
	 */
	protected function checkRules(array $rules, TriggerParameters $parameters): bool
	{
		$items = [];
		// The first rule is always with an AND joiner because of the condition group
		// The second rule says which joiner is between it and the first rule, etc
		$isFirstRule = true;
		foreach ($rules as $rule)
		{
			$items[] = [
				'joiner' => $isFirstRule ? Joiner::And->getInt() : $rule->joiner->getInt(),
				'operator' => $rule->operator->value,
				'value' => $parameters->get($rule->parameterName),
				'valueToCheck' => $rule->value,
				'fieldType' => $rule->fieldType,
			];
			$isFirstRule = false;
		}

		$conditionGroup = new ConditionGroup(['items' => $items]);
		$evaluateResult = $conditionGroup->evaluate();

		foreach ($rules as $index => $rule)
		{
			$rule->setResult($conditionGroup->getEvaluateResults()[$index]);
		}

		return $evaluateResult;
	}

	public function getConfigurator(): \Bitrix\Bizproc\Public\Activity\Configurator
	{
		$configurator = parent::createConfigurator();
		$documentComplexType = $this->getEventDocumentComplexType();

		return $configurator
			->setDocumentComplexType($documentComplexType ? new DocumentComplexType(...$documentComplexType) : null)
			->setSections(...$this->getSections())
		;
	}

	/**
	 * Document type of the event this trigger reacts to, as `[moduleId, entity, documentType]`; the `Workflow`
	 * pseudo-type when the event carries no document of its own. Instance-level on purpose: a trigger of one
	 * class serves several document types, resolving its own from its properties.
	 *
	 * The same value the configurator carries, and thereby the very one
	 * {@see \Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable::upsert()} registers the
	 * trigger by. Reachable apart from the configurator because the editor asks for the document type alone
	 * ({@see \Bitrix\Bizproc\Internal\Service\Activity\ComplexActivityService::getPublishedDocumentTypeForNode()})
	 * and must not be made to build the section of a trigger to learn it.
	 */
	public function getEventDocumentComplexType(): array
	{
		//temporary
		if (static::getModuleId())
		{
			Loader::includeModule(static::getModuleId());
		}

		return $this->getDocumentComplexType();
	}

	protected static function getModuleId(): ?string
	{
		return null;
	}

	protected function getDocumentComplexType(): array
	{
		return \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType();
	}

	/**
	 * Returns the sections declared by this trigger without resolving its document type.
	 *
	 * @return Section[]
	 */
	public function getTriggerSections(): array
	{
		return $this->getSections();
	}

	protected function getSection(): ?Section
	{
		return null;
	}

	protected function getSections(): array
	{
		$section = $this->getSection();

		return $section === null ? [] : [$section];
	}

	/**
	 * Outputs a test run fills by itself from the document of the run and the user who started it
	 * ({@see self::resolveTestRunReturnValues()}), so the form of the run does not ask for them.
	 * Known before a document is chosen.
	 *
	 * @return string[]
	 */
	public static function getTestRunResolvedReturnNames(): array
	{
		return [];
	}

	/**
	 * The document of a test run on the given document type of the node, in the format of the description key
	 * {@see \Bitrix\Bizproc\Public\Service\TestRun\DocumentSourceResolver::DESCRIPTION_KEY}; it replaces
	 * the one of the description whole. Null leaves the description answering.
	 */
	public static function getTestRunDocumentDeclaration(array $documentType): ?array
	{
		return null;
	}

	/**
	 * Outputs the form of a test run asks for as a time of the run rather than as a value of their type.
	 *
	 * @return string[]
	 */
	public static function getTestRunTimeReturnNames(): array
	{
		return [];
	}

	/**
	 * Values of {@see self::getTestRunResolvedReturnNames()} for the document of a test run; they override
	 * whatever the form sent under the same names.
	 *
	 * @return array<string, mixed>
	 */
	public static function resolveTestRunReturnValues(array $complexDocumentId, int $userId): array
	{
		return [];
	}

	protected function getEventData(): array
	{
		return $this->getRootActivity()->{\CBPDocument::PARAM_TRIGGER_EVENT_DATA} ?? [];
	}

	/**
	 * A test run publishes the outputs of the trigger itself and never runs the logic of the node: no event
	 * has happened, so there is nothing for {@see self::execute()} to read, subscribe to or wait for. That
	 * holds for every trigger there is, of this module and of any other, without a line in the node.
	 *
	 * The chain of children is started the way the two phases of the engine start it
	 * ({@see \CBPActivity::executeWithPayload()}).
	 *
	 * Only the node a test run was started from is served this way ({@see TestRunContext}); an empty set of
	 * values is a legitimate one, a trigger may publish no outputs at all.
	 */
	public function executeWithPayload(ExecutionPayload $payload)
	{
		$testRun = $this->getTestRunContext();
		if ($testRun === null || !$testRun->isStartNode($this))
		{
			$this->captureManualLastValuesBeforeNative();

			return parent::executeWithPayload($payload);
		}

		$this->setProperties($testRun->values);
		$this->setPropertiesTypes($testRun->types);

		return $this->completeWithoutExecution($payload, $testRun->values, $testRun->types);
	}

	/** Only a trigger with an explicitly accepted source may return a capture for an external event. */
	public function prepareLastValuesEvent(array $params): ?LastValuesContext
	{
		return null;
	}

	public function canPrepareLastValuesEvent(): bool
	{
		return $this->executionStatus === \CBPActivityExecutionStatus::Executing
			&& !$this->childFlowStarted
			&& $this->canCaptureLastValues();
	}

	protected function onNativeLogicCompleted(): void
	{
		try
		{
			if ($this->childFlowStarted || !$this->canCaptureLastValues())
			{
				return;
			}
			$event = $this->getLastValuesContext()?->getEvent($this->getName());
			if ($event === null || $this->lastValuesCompletedEventId === $event['id'])
			{
				return;
			}
			$this->lastValuesCompletedEventId = $event['id'];
			(new CaptureService())->complete($this);
		}
		catch (\Throwable)
		{
			// Derived snapshots must not fail the native production trigger.
		}
	}

	private function canCaptureLastValues(): bool
	{
		return $this->getLastValuesContext() !== null
			&& $this->getTestRunContext() === null
			&& $this->isActivated() && !$this->skippedByEngine
			&& $this->workflow !== null && !$this->workflow->isDebug() && !$this->workflow->isAbandoned()
			&& $this->workflow->getRuntime()->getDebugSessionService() === null
			&& $this->getDocumentEventType() !== \CBPDocumentEventType::Debug;
	}

	private function captureManualLastValuesBeforeNative(): void
	{
		try
		{
			if ($this->getDocumentEventType() !== \CBPDocumentEventType::Manual
				|| !$this->canCaptureLastValues() || $this->childFlowStarted
				|| !RuntimeIntegration::isCaptureAllowed((int)$this->getWorkflowTemplateId()))
			{
				return;
			}
			$actual = $this->getLastValuesContext();
			$event = $actual->getEvent($this->getName());
			if ($event !== null && $event['id'] !== $this->lastValuesCompletedEventId)
			{
				return;
			}
			$template = WorkflowTemplateTable::getById($actual->templateId)->fetch();
			if (!$template)
			{
				return;
			}
			$version = TriggerContextResolver::describeVersion($template);
			if ($version === null || $version['modified']->getTimestamp() !== $actual->modified
				|| $version['executableHash'] !== $actual->executableHash)
			{
				return;
			}
			$resolver = new TriggerContextResolver();
			$source = $resolver->resolveAcceptedSource($template, $this->getName(),
				new TriggerParameters($this->getEventData()), $this->getDocumentId());
			$schema = $source === null ? null
				: $resolver->resolve($template, $this->getName(), $source, $version['executableHash']);
			if ($schema === null)
			{
				return;
			}
			$version['workflowId'] = (string)$this->getWorkflowInstanceId();
			$accepted = (new CaptureService())->beginAcceptedEvent($actual->templateId, $this->getName(),
				$source, $schema, $version);
			$event = $accepted?->getEvent($this->getName());
			if ($event !== null)
			{
				$this->setLastValuesContext($actual->withEvent($this->getName(), $event['id'], $event['workflowId']));
			}
		}
		catch (\Throwable)
		{
			// Derived snapshots must not fail the native production trigger.
		}
	}
}
