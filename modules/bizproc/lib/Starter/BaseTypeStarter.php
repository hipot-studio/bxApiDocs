<?php

namespace Bitrix\Bizproc\Starter;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;
use Bitrix\Bizproc\Internal\Service\LastValues\CaptureService;
use Bitrix\Bizproc\Internal\Service\WorkflowStart\SystemParameters;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\Starter\Dto\ParentWorkflowDto;
use Bitrix\Bizproc\Starter\Dto\StarterConfigDto;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Bizproc\Workflow\Entity\WorkflowMetadataTable;
use Bitrix\Main\ErrorableImplementation;
use Bitrix\Main\ErrorCollection;

abstract class BaseTypeStarter
{
	use ErrorableImplementation;

	protected ?ModuleSettings $moduleSettings = null;

	public readonly StarterConfigDto $config;
	protected ?Document $document = null;
	protected ?Parameters $parameters = null;
	protected ?MetaData $metaData = null;
	protected ?Context $context = null;
	protected ?ParentWorkflowDto $parentWorkflow = null;
	/** @var array<int, Event>  */
	protected array $events = [];
	protected array $templateIds = [];
	protected int $userId = 0;
	protected ?int $delay = null;
	protected bool $isTriggerApplied = false;
	protected array $systemParameters = [];
	// set while the values of a manual trigger event, which come from the user, are validated
	protected bool $validatesUserEvent = false;

	protected array $startedWorkflows = [];
	protected array $startedTemplateWorkflows = [];

	public function __construct(StarterConfigDto $dto)
	{
		$this->errorCollection = new ErrorCollection();
		$this->config = $dto;
	}

	public function setDocument(Document $document): self
	{
		$this->document = $document;

		if ($this->document->complexType)
		{
			$this->moduleSettings =
				\CBPRuntime::getRuntime()->getDocumentService()
					->getStarterModuleSettings($this->document->complexType)
			;
		}

		return $this;
	}

	public function setParameters(Parameters $parameters): self
	{
		$this->parameters = $parameters;

		return $this;
	}

	public function setUser(int $userId): self
	{
		$this->userId = $userId;

		return $this;
	}

	public function setMetaData(MetaData $metaData): self
	{
		$this->metaData = $metaData;

		return $this;
	}

	public function setParentWorkflow(ParentWorkflowDto $parentWorkflow): self
	{
		$this->parentWorkflow = $parentWorkflow;

		return $this;
	}

	public function setTemplateIds(array $templateIds): self
	{
		$this->templateIds = $templateIds;

		return $this;
	}

	public function setContext(Context $context): self
	{
		$this->context = $context;

		return $this;
	}

	public function setDelay(?int $delay = null): self
	{
		$this->delay = $delay;

		return $this;
	}

	/**
	 * Server-side values of the system start parameters. Unlike the values of setParameters()
	 * they are never shielded, so only trusted server code may pass them.
	 */
	public function setSystemParameters(array $values): self
	{
		$this->systemParameters = array_filter(
			$values,
			static fn($name): bool => SystemParameters::isSystem($name),
			ARRAY_FILTER_USE_KEY,
		);

		return $this;
	}

	public function addEvent(Event $event): self
	{
		$this->events[] = $event;

		return $this;
	}

	public function run(): StartResult
	{
		$this->runEventScenario();
		if ($this->config->scenario === Scenario::onEvent)
		{
			return !$this->getErrors() ? $this->getSuccessResult() : $this->getFailedResult();
		}

		if ($this->config->checkFeature && !$this->checkFeature())
		{
			$this->errorCollection->add([ErrorMessage::FEATURE_DISABLED->getError()]);

			return $this->getFailedResult();
		}

		if ($this->config->checkLimits && $this->isOverLimited())
		{
			$this->errorCollection->add([ErrorMessage::OVER_LIMITED->getError()]);

			return $this->getFailedResult();
		}

		$result = match ($this->config->scenario)
		{
			Scenario::onRest => $this->runRestScenario(),
			Scenario::onManual => $this->runManualScenario(),
			Scenario::onDocumentAdd,
			Scenario::onDocumentInnerAdd
				=> $this->runOnAddScenario(),
			Scenario::onDocumentUpdate,
			Scenario::onDocumentInnerUpdate
				=> $this->runOnUpdateScenario(),
			Scenario::onScript => $this->runOnScriptScenario(),
			default => true,
		};

		return $result ? $this->getSuccessResult() : $this->getFailedResult();
	}

	abstract protected function checkFeature(?ModuleSettings $moduleSettings = null): bool;
	abstract protected function isOverLimited(?ModuleSettings $moduleSettings = null): bool;

	abstract protected function runRestScenario(): bool;

	abstract protected function runManualScenario(): bool;

	abstract protected function runOnAddScenario(): bool;

	abstract protected function runOnUpdateScenario(): bool;

	abstract protected function runEventScenario(): bool;

	abstract protected function runOnScriptScenario(): bool;

	abstract protected function getTemplatesByScenario(): array;

	protected function checkConstantsTuned(int $templateId): bool
	{
		if (!$this->config->checkConstants || $templateId <= 0)
		{
			return true;
		}

		if (\CBPWorkflowTemplateLoader::isConstantsTuned($templateId))
		{
			return true;
		}

		$this->errorCollection->add([ErrorMessage::CONSTANTS_NOT_TUNED->getError()]);

		return false;
	}

	protected function validateParameters(int $templateId, array $templateParameters, ?array $complexDocumentType = null): ?array
	{
		if (!$this->parameters)
		{
			$parameters = Parameters::createFromTemplateParameters($templateId, $templateParameters);

			return $parameters->getValues($templateId, $templateParameters);
		}

		if (!$this->config->validateParameters)
		{
			return $this->parameters->getValues($templateId, $templateParameters);
		}

		$complexDocumentType ??= $this->document?->complexType;
		if (!$complexDocumentType)
		{
			return [];
		}

		$result = $this->parameters->getValidatedValues(
			$templateId,
			$templateParameters,
			$complexDocumentType,
			excludeSystemParameters: $this->validatesUserEvent || $this->isUserInputScenario(),
		);
		if ($result->isSuccess())
		{
			return $result->getData()['values'];
		}

		$this->errorCollection->add($result->getErrors());

		return null;
	}

	protected function isUserInputScenario(): bool
	{
		return in_array($this->config->scenario, [Scenario::onManual, Scenario::onRest], true);
	}

	/**
	 * User values lose the system keys, then the trusted server values and the scenario values take over.
	 */
	protected function composeStartParameters(
		array $values,
		array $templateParameters,
		array $startParameters,
		bool $isUserInput,
	): array
	{
		return array_merge(
			$isUserInput ? SystemParameters::shield($values, $templateParameters) : $values,
			$this->systemParameters,
			$startParameters,
		);
	}

	protected function runMultiWorkflows(array $startParameters = []): bool
	{
		$templates = $this->getTemplatesByScenario();

		$result = true;
		foreach ($templates as $template)
		{
			$workflowId = $this->runWorkflow($template, $startParameters);
			if ($workflowId === null)
			{
				$result = false;
			}
		}

		return $result;
	}

	protected function runWorkflow(array $template, array $startParameters = []): ?string
	{
		if (!$this->document?->complexId)
		{
			return null;
		}

		$templateId = (int)$template['ID'];
		if (!$this->checkConstantsTuned($templateId))
		{
			return null;
		}

		$templateParameters = $template['PARAMETERS'];

		$parameters = $this->validateParameters($templateId, $templateParameters);
		if ($parameters === null)
		{
			return null;
		}

		$parameters = $this->composeStartParameters(
			$parameters,
			$templateParameters,
			$startParameters,
			$this->isUserInputScenario(),
		);

		return $this->startWorkflow($templateId, $this->document->complexId, $parameters);
	}

	protected function startWorkflow(int $templateId, array $complexDocumentId, array $parameters,
		?LastValuesContext $lastValuesContext = null): ?string
	{
		$errors = [];
		$createdMetadataId = null;

		if ($this->metaData)
		{
			$metadataWorkflowId =
				$parameters[\CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID]
				?? \CBPRuntime::generateWorkflowId()
			;
			$parameters[\CBPDocument::PARAM_PRE_GENERATED_WORKFLOW_ID] = $metadataWorkflowId;
			$createdMetadataId = $this->sendMetaData($metadataWorkflowId);
		}

		$parameters[\CBPDocument::PARAM_START_WORKFLOW_DELAY] = $this->delay;
		$workflowId = \CBPDocument::startWorkflow(
			$templateId,
			$complexDocumentId,
			$parameters,
			$errors,
			$this->parentWorkflow?->toArray(),
			lastValuesContext: $lastValuesContext,
		);
		if ($errors)
		{
			$this->errorCollection->add(
				array_map(static fn($error) => new Error($error['message'], $error['code']), $errors)
			);
		}

		if (($errors || !$workflowId) && $createdMetadataId !== null)
		{
			WorkflowMetadataTable::delete($createdMetadataId);
		}

		if (!$workflowId && $lastValuesContext !== null)
		{
			(new CaptureService())->discard($lastValuesContext);
		}
		if ($workflowId)
		{
			$this->addWorkflowIdToCache($workflowId, $templateId);
		}

		return $workflowId;
	}

	protected function addWorkflowIdToCache(string $workflowId, ?int $templateId = null): void
	{
		$this->startedWorkflows[$workflowId] = true;
		if ($templateId > 0)
		{
			$this->startedTemplateWorkflows[$templateId] = $workflowId;
		}
	}

	protected function sendMetaData(string $workflowId): ?int
	{
		return $this->metaData?->saveToWorkflowId($workflowId);
	}

	protected function getTargetUserForStartParameters(): ?string
	{
		return $this->userId > 0 ? 'user_' . $this->userId : null;
	}

	protected function getDocumentTypeForStartParameters(): ?array
	{
		return $this->document?->complexType ?: null;
	}

	protected function getFailedResult(): StartResult
	{
		return
			(new StartResult())
				->addErrors($this->getErrors())
				->setWorkflowIds(array_keys($this->unsetWorkflowIds()))
				->setTemplateWorkflowIds($this->unsetTemplateWorkflowIds())
				->setTriggerApplied($this->isTriggerApplied)
		;
	}

	protected function getSuccessResult(): StartResult
	{
		return
			StartResult::createOk()
				->setWorkflowIds(array_keys($this->unsetWorkflowIds()))
				->setTemplateWorkflowIds($this->unsetTemplateWorkflowIds())
				->setTriggerApplied($this->isTriggerApplied)
		;
	}

	protected function unsetWorkflowIds(): array
	{
		$workflowIds = $this->startedWorkflows;
		$this->startedWorkflows = [];

		return $workflowIds;
	}

	protected function unsetTemplateWorkflowIds(): array
	{
		$templateWorkflowIds = $this->startedTemplateWorkflows;
		$this->startedTemplateWorkflows = [];

		return $templateWorkflowIds;
	}
}
