<?php

namespace Bitrix\Bizproc\Controller\Workflow;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CheckStartWorkflowRequest;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateService\PrepareParametersRequest;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateService\PrepareStartParametersRequest;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateService\SetConstantsRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Api\Service\WorkflowTemplateService;
use Bitrix\Bizproc\Controller\Base;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\Internal\Service\Document\DocumentsResolver;
use Bitrix\Bizproc\Internal\Service\Document\Dto\ResolvedDocumentDto;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartTemplateAvailabilityService;
use Bitrix\Bizproc\Starter\Template\Start\CollectRequest;
use Bitrix\Bizproc\Starter\Template\Start\CollectorService;
use Bitrix\Bizproc\Starter\Template\Start\StartableTemplate;
use Bitrix\Bizproc\Public\Dto\ManualStartContext;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\ManualStartNodeProvider;
use Bitrix\Bizproc\Public\Service\Workflow\StarterService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Dto\DocumentDto;
use Bitrix\Bizproc\Starter\Dto\MetaDataDto;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;
use Bitrix\Main\Localization\Loc;

class Starter extends Base
{
	private ?DocumentsResolver $documentResolver = null;
	private ?ManualStartNodeProvider $manualStartNodeProvider = null;

	/**
	 * @deprecated Use the `bizproc.workflow.start.list` component instead.
	 */
	public function getTemplatesAction(): ?array
	{
		if (!$this->checkBizprocFeature())
		{
			return null;
		}

		$complexDocumentType = $this->getComplexDocumentType();
		if (!$complexDocumentType)
		{
			return null;
		}

		$complexDocumentId = null;
		if ($this->hasDocumentIdInRequest())
		{
			$complexDocumentId = $this->getComplexDocumentId();
			if (!$complexDocumentId)
			{
				return null;
			}

			if (!$this->checkDocumentTypeMatchDocumentId($complexDocumentType, $complexDocumentId))
			{
				return null;
			}
		}

		return [
			'templates' => (
				\CBPDocument::getTemplatesForStart(
					$this->getCurrentUserId(),
					$complexDocumentType,
					$complexDocumentId,
					manualStartContext: $this->manualStartContextOf(null),
				)
			),
		];
	}

	public function startWorkflowAction(
		int $templateId,
		?int $startDuration = null,
		?string $triggerType = null,
	): ?array
	{
		if (!$this->checkBizprocFeature())
		{
			return null;
		}

		$provider = $this->getManualStartNodeProvider();
		$isNodeTrigger = $triggerType === $provider->getTriggerType();

		// the node never runs on a document: a request naming one would bypass the checks of the provider
		if ($isNodeTrigger && $this->hasStartDocumentInRequest())
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
			));

			return null;
		}

		if (!$this->hasStartDocumentInRequest())
		{
			$complexDocumentType = $this->getComplexDocumentTypeWithoutDocument();
			if (!$complexDocumentType)
			{
				return null;
			}

			$userId = $this->getCurrentUserId();
			if ($provider->isDocumentlessStartAllowed($userId, $templateId, $complexDocumentType, $triggerType))
			{
				return $this->startWorkflowWithoutDocument($templateId, (string)$triggerType, $startDuration);
			}

			if ($isNodeTrigger)
			{
				$this->addError(new Error(
					Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
				));

				return null;
			}
		}

		$complexDocumentType = $this->getComplexDocumentType();
		if (!$complexDocumentType)
		{
			return null;
		}

		$complexDocumentId = $this->getComplexDocumentId();
		if (!$complexDocumentId)
		{
			return null;
		}

		if (!$this->checkDocumentTypeMatchDocumentId($complexDocumentType, $complexDocumentId))
		{
			return null;
		}

		if ($triggerType && !$this->isManualStartTriggerOf(
				$templateId, $complexDocumentType, $triggerType,
				$this->getCurrentUserId(), $this->manualStartSurfaceOf($triggerType)->value,
				($categoryId = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentCategoryId($this->getComplexDocumentId())) === null
					? null : (string)$categoryId,
			))
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
			));

			return null;
		}

		$userId = $this->getCurrentUserId();
		$manualStartContext = $this->manualStartContextOf($triggerType);

		$accessRequest = new CheckStartWorkflowRequest(
			userId: $userId,
			complexDocumentId: $complexDocumentId,
			parameters: [
				\CBPDocument::PARAM_TAGRET_USER => 'user_' . $userId,
				'WorkflowTemplateId' => $templateId,
			],
			complexDocumentType: $complexDocumentType,
			manualStartContext: $this->manualStartAccessContextOf($triggerType),
		);

		$manualPolicy = new \Bitrix\Bizproc\Public\Service\WorkflowTemplate\ManualStartPolicyService(
			new \Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartAccessService(
				new ManualStartTemplateAvailabilityService($userId, $this->manualStartSurfaceOf($triggerType)->value),
			),
		);
		if ($manualPolicy->isPolicyApplied($templateId, $complexDocumentType, $accessRequest->manualStartContext))
		{
			$accessResponse = new \Bitrix\Bizproc\Api\Response\WorkflowAccessService\CheckAccessResponse();
			if (!$manualPolicy->canStart($userId, $templateId, $complexDocumentType, $complexDocumentId, $accessRequest->parameters))
			{
				$accessResponse->addError(new \Bitrix\Bizproc\Api\Response\Error(
					Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
				));
			}
		}
		else
		{
			$accessResponse = (new WorkflowAccessService())->checkStartWorkflow($accessRequest);
		}
		if (!$accessResponse->isSuccess())
		{
			$this->addErrors($accessResponse->getErrors());

			return null;
		}

		$templateService = new WorkflowTemplateService();

		// the version is chosen anew here, at the confirmation of the start: the one the form was built
		// from could have been replaced or stopped meanwhile, and a set of fields that no longer matches
		// comes back as an ordinary "fill in the field" error bound to the field
		$workflowParameters = $templateService->prepareStartParameters(
			new PrepareStartParametersRequest(
				templateId: $templateId,
				complexDocumentType: $triggerType ? Workflow::getComplexType() : $complexDocumentType,
				requestParameters: array_merge(
					$this->getRequest()->toArray(),
					$this->getRequest()->getFileList()->toArray()
				),
				targetUserId: $userId,
				manualStartSurface: $this->manualStartSurfaceOf($triggerType),
			)
		);

		if (!$workflowParameters->isSuccess())
		{
			$this->addErrors($workflowParameters->getErrors());

			return null;
		}

		$starter =
			$this
				->getStarter(
					$templateId,
					$workflowParameters->getParameters(),
					$triggerType,
					$startDuration,
					$manualStartContext,
				)
				->setValidateParameters(false)
		;

		return $this->runStarter($starter);
	}

	/**
	 * The start of a template by the node of the manual start from the Automation section: no document is
	 * chosen, the process runs on the service document of a process and only the branch of the node starts.
	 * The provider has already decided the employee may start the template this way.
	 */
	private function startWorkflowWithoutDocument(int $templateId, string $triggerType, ?int $startDuration): ?array
	{
		$userId = $this->getCurrentUserId();
		$provider = $this->getManualStartNodeProvider();

		$workflowParameters = (new WorkflowTemplateService())->prepareStartParameters(
			new PrepareStartParametersRequest(
				templateId: $templateId,
				complexDocumentType: $provider->getDocumentType(),
				requestParameters: array_merge(
					$this->getRequest()->toArray(),
					$this->getRequest()->getFileList()->toArray()
				),
				targetUserId: $userId,
				manualStartSurface: $this->manualStartSurfaceOf($triggerType),
			)
		);

		if (!$workflowParameters->isSuccess())
		{
			$this->addErrors($workflowParameters->getErrors());

			return null;
		}

		$starter =
			(new StarterService())
				->getStarterForManualTrigger(
					templateId: $templateId,
					triggerType: $triggerType,
					context: $this->manualStartContextOf($triggerType),
					userId: $userId,
					parameters: $workflowParameters->getParameters(),
					metaData: new MetaDataDto($startDuration >= 0 ? $startDuration : null),
					triggerName: $provider->resolveTriggerName($userId, $templateId),
				)
				->setValidateParameters(false)
		;

		return $this->runStarter($starter);
	}

	private function runStarter(\Bitrix\Bizproc\Starter\Starter $starter): ?array
	{
		$result = $starter->start();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		if (!$result->getWorkflowIds())
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
			));

			return null;
		}

		return ['workflowId' => current($result->getWorkflowIds())];
	}

	private function getManualStartNodeProvider(): ManualStartNodeProvider
	{
		return $this->manualStartNodeProvider ??= new ManualStartNodeProvider();
	}

	private function getStarter(
		int $templateId,
		array $workflowParameters,
		?string $triggerType,
		?int $startDuration,
		ContextDto $context,
	): \Bitrix\Bizproc\Starter\Starter
	{
		$currentUserId = $this->getCurrentUserId();

		$metaData = new MetaDataDto($startDuration >= 0 ? $startDuration : null);
		$documentId = $this->getComplexDocumentId();
		$documentType = $this->getComplexDocumentType();

		if ($triggerType)
		{
			return (new StarterService())->getStarterForManualTrigger(
				templateId: $templateId,
				triggerType: $triggerType,
				context: $context,
				document: new DocumentDto($documentId, $documentType),
				userId: $currentUserId,
				parameters: $workflowParameters,
				metaData: $metaData,
			);
		}

		// the values are already prepared against the parameters of the version that acts for this
		// employee, so they are handed over keyed by the template: a flat set would be matched against the
		// live row once more and would lose the fields the pilot version of the template has of its own
		$workflowParameters = [$templateId => $workflowParameters];

		return (new StarterService())->getStarterForManualDocumentScenario(
			templateIds: [$templateId],
			context: $context,
			document: new DocumentDto(
				complexDocumentId: $documentId,
				complexDocumentType: $documentType,
			),
			userId: $currentUserId,
			parameters: $workflowParameters,
			metaData: $metaData,
		);
	}

	/**
	 * The trigger branch is the button of a manual start, so the code of the request must name a manual
	 * start trigger of this very template on this document. Any other code - an automatic trigger of the
	 * same scheme included - is refused whatever the model of the rights and the right of the employee:
	 * there is no right to start an automatic branch by hand.
	 */
	private function isManualStartTriggerOf(int $templateId, array $complexDocumentType, string $triggerType): bool
	{
		return (new ManualStartTemplateAvailabilityService())
			->isManualStartTriggerOf(
				$templateId, $complexDocumentType, $triggerType,
				$this->getCurrentUserId(), $this->manualStartSurfaceOf($triggerType)->value,
				($categoryId = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentCategoryId($this->getComplexDocumentId())) === null
					? null : (string)$categoryId,
			)
		;
	}

	/**
	 * Every start of this action is a start an employee performs by hand, and the two branches of the
	 * action are two different surfaces of the product: the start form and the trigger button of the
	 * scheme. The form and the start it confirms must name the same one, otherwise the set of the fields
	 * would be built for one surface and the start performed on another.
	 */
	private function manualStartSurfaceOf(?string $triggerType): ManualStartSurface
	{
		return $triggerType ? ManualStartSurface::TriggerButton : ManualStartSurface::StartForm;
	}

	private function manualStartContextOf(?string $triggerType): ContextDto
	{
		return ContextDto::manualWebEntry('bizproc', $this->manualStartSurfaceOf($triggerType));
	}

	private function manualStartAccessContextOf(?string $triggerType): ManualStartContext
	{
		return ManualStartContext::webEntry('bizproc', $this->manualStartSurfaceOf($triggerType));
	}

	public function checkParametersAction(int $autoExecuteType): ?array
	{
		if (!$this->checkBizprocFeature())
		{
			return null;
		}

		if ($autoExecuteType < 0)
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_INCORRECT_AUTO_EXECUTE_TYPE') ?? ''
			));

			return null;
		}

		$documents = $this->getDocumentsForCheckParameters();
		if (empty($documents))
		{
			return null;
		}

		$accessibleDocuments = [];
		foreach ($documents as $document)
		{
			if (!$this->canUserStartWorkflowForResolvedDocument($document))
			{
				continue;
			}

			$accessibleDocuments[] = $document;
		}

		if (empty($accessibleDocuments))
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
			));

			return null;
		}

		$parameters = [];
		$hasErrors = false;
		$processedTemplateIds = [];
		foreach ($accessibleDocuments as $document)
		{
			$parametersDocumentType = $document->complexDocumentType->toArray();
			foreach (
				$this->collectStartTemplates(
					$parametersDocumentType,
					$autoExecuteType,
					$document->categoryId,
					onlyParameterized: true,
				) as $template
			)
			{
				$templateId = $template->id;
				if (
					$templateId <= 0
					|| isset($processedTemplateIds[$templateId])
					|| !$template->hasParameters()
				)
				{
					continue;
				}

				$processedTemplateIds[$templateId] = true;
				$parameters[$templateId] =
					$this->prepareWorkflowParameters(
						$template->parameters,
						$parametersDocumentType,
						"bizproc{$templateId}_",
					)
				;

				if ($parameters[$templateId] === null)
				{
					$hasErrors = true;
				}
			}
		}

		if ($hasErrors)
		{
			return null;
		}

		return ['parameters' => \CBPDocument::signParameters($parameters)];
	}

	public function hasAutoStartParametersAction(int $autoExecuteType): ?array
	{
		if (!$this->checkBizprocFeature())
		{
			return null;
		}

		if ($autoExecuteType < 0)
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_INCORRECT_AUTO_EXECUTE_TYPE') ?? ''
			));

			return null;
		}

		$documents = $this->getDocumentsForCheckParameters();
		if (empty($documents))
		{
			return null;
		}

		$hasAccessibleDocuments = false;
		foreach ($documents as $document)
		{
			if (!$this->canUserStartWorkflowForResolvedDocument($document))
			{
				continue;
			}

			$hasAccessibleDocuments = true;
			if ((new CollectorService())->hasTemplates(
				new CollectRequest(
					complexDocumentType: $document->complexDocumentType->toArray(),
					eventType: $autoExecuteType,
					categoryId: $document->categoryId,
					onlyParameterized: true,
					useAutoExecuteBitmask: true,
					requireActive: true,
					excludeSystem: false,
				),
			))
			{
				return ['hasParameters' => true];
			}
		}

		if (!$hasAccessibleDocuments)
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_ACCESS_DENIED') ?? ''
			));

			return null;
		}

		return ['hasParameters' => false];
	}

	/**
	 * @return list<StartableTemplate>
	 */
	private function collectStartTemplates(
		array $complexDocumentType,
		int $eventType,
		?int $categoryId = null,
		bool $onlyParameterized = false,
	): array
	{
		$collection = (new CollectorService())->collect(
			new CollectRequest(
				complexDocumentType: $complexDocumentType,
				eventType: $eventType,
				categoryId: $categoryId,
				onlyParameterized: $onlyParameterized,
				useAutoExecuteBitmask: true,
				requireActive: true,
				excludeSystem: false,
			),
		);

		return $collection->getAll();
	}

	private function getDocumentsForCheckParameters(): array
	{
		$hasDocumentIdInRequest = $this->hasDocumentIdInRequest();
		$payload = $this->buildRequestDocumentsPayload($hasDocumentIdInRequest);
		$documents = $this->resolveDocumentsFromPayload($payload);
		if (empty($documents))
		{
			return [];
		}

		foreach ($documents as $resolvedDocument)
		{
			if ($hasDocumentIdInRequest && $resolvedDocument->complexDocumentId === null)
			{
				$this->addError(new Error(
					Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_INCORRECT_DOCUMENT_ID') ?? ''
				));

				return [];
			}
		}

		return $documents;
	}

	private function canUserStartWorkflowForResolvedDocument(ResolvedDocumentDto $document): bool
	{
		$parametersDocumentType = $document->complexDocumentType->toArray();
		$complexDocumentId = $document->complexDocumentId?->toArray();
		$currentUserId = $this->getCurrentUserId();

		if (
			$complexDocumentId !== null
			&& \CBPDocument::canUserOperateDocument(
				\CBPCanUserOperateOperation::StartWorkflow,
				$currentUserId,
				$complexDocumentId,
			)
		)
		{
			return true;
		}

		$parameters = [];
		if ($document->categoryId !== null)
		{
			$parameters['DocumentCategoryId'] = $document->categoryId;
		}

		return \CBPDocument::canUserOperateDocumentType(
			\CBPCanUserOperateOperation::StartWorkflow,
			$currentUserId,
			$parametersDocumentType,
			$parameters,
		);
	}

	public function setConstantsAction(int $templateId): ?array
	{
		if (!$this->checkBizprocFeature())
		{
			return null;
		}

		$parametersDocumentType = $this->getComplexDocumentType();
		if (!$parametersDocumentType)
		{
			return null;
		}

		$request = $this->getRequest();

		$response =
			(new WorkflowTemplateService())
				->setConstants(
					new SetConstantsRequest(
						templateId: $templateId,
						requestConstants: array_merge($request->toArray(), $request->getFileList()->toArray()),
						complexDocumentType: $parametersDocumentType,
						userId: $this->getCurrentUserId(),
					)
				)
		;

		if ($response->isSuccess())
		{
			return ['success' => true];
		}

		$this->addErrors($response->getErrors());

		return null;
	}

	private function getComplexDocumentType(): ?array
	{
		$resolvedDocument = $this->resolveSingleDocumentFromPayload($this->buildRequestDocumentPayload());

		return $resolvedDocument?->complexDocumentType->toArray();
	}

	private function getComplexDocumentId(): ?array
	{
		$resolvedDocument = $this->resolveSingleDocumentFromPayload($this->buildRequestDocumentPayload(true));

		if (!$resolvedDocument)
		{
			return null;
		}

		if ($resolvedDocument->complexDocumentId === null)
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_INCORRECT_DOCUMENT_ID') ?? ''
			));

			return null;
		}

		return $resolvedDocument->complexDocumentId->toArray();
	}

	private function buildRequestDocumentPayload(bool $withDocumentId = false): array
	{
		$request = $this->getRequest();
		$categoryId = $request->get('categoryId') ?? $request->get('category_id');
		$documentType = $request->get('documentType');
		$documentId = $request->get('documentId');

		if ($documentType !== null || $documentId !== null)
		{
			$payload = ['documentType' => $documentType];
			if ($withDocumentId || $documentId !== null)
			{
				$payload['documentId'] = $documentId;
			}
			if ($categoryId !== null)
			{
				$payload['categoryId'] = $categoryId;
			}

			return $payload;
		}

		$payload = ['signedDocumentType' => $request->get('signedDocumentType')];
		if ($withDocumentId || $request->get('signedDocumentId') !== null)
		{
			$payload['signedDocumentId'] = $request->get('signedDocumentId');
		}
		if ($categoryId !== null)
		{
			$payload['categoryId'] = $categoryId;
		}

		return $payload;
	}

	private function buildRequestDocumentsPayload(bool $withDocumentId = false): array
	{
		$request = $this->getRequest();

		if (is_array($request->get('documents')))
		{
			return ['documents' => $request->get('documents')];
		}

		if (is_array($request->get('signedDocuments')))
		{
			return ['signedDocuments' => $request->get('signedDocuments')];
		}

		return $this->buildRequestDocumentPayload($withDocumentId);
	}

	/**
	 * The start names its document by one identifier, plain or signed; an empty one names no document.
	 */
	private function hasStartDocumentInRequest(): bool
	{
		$request = $this->getRequest();

		return
			!$this->isEmptyRequestValue($request->get('documentId'))
			|| !$this->isEmptyRequestValue($request->get('signedDocumentId'))
		;
	}

	private function isEmptyRequestValue(mixed $value): bool
	{
		return $value === null || $value === '' || $value === [];
	}

	/**
	 * The type of the document of a start that names no document: the empty identifier is not handed to the
	 * resolver, which would take it for an identifier and refuse it.
	 */
	private function getComplexDocumentTypeWithoutDocument(): ?array
	{
		$payload = $this->buildRequestDocumentPayload();
		unset($payload['documentId'], $payload['signedDocumentId']);

		return $this->resolveSingleDocumentFromPayload($payload)?->complexDocumentType->toArray();
	}

	private function hasDocumentIdInRequest(): bool
	{
		$request = $this->getRequest();

		if ($request->get('documentId') !== null || $request->get('signedDocumentId') !== null)
		{
			return true;
		}

		foreach (['documents', 'signedDocuments'] as $requestKey)
		{
			$documents = $request->get($requestKey);
			if (!is_array($documents))
			{
				continue;
			}

			foreach ($documents as $document)
			{
				if (
					is_array($document)
					&& (
						array_key_exists('documentId', $document)
						|| array_key_exists('signedDocumentId', $document)
					)
				)
				{
					return true;
				}
			}
		}

		return false;
	}

	private function checkDocumentTypeMatchDocumentId(array $parametersDocumentType, array $parametersDocumentId): bool
	{
		return $this->resolveSingleDocumentFromPayload([
			'documentType' => $parametersDocumentType,
			'documentId' => $parametersDocumentId,
		]) !== null;
	}

	private function getDocumentResolver(): DocumentsResolver
	{
		return $this->documentResolver ??= new DocumentsResolver();
	}

	private function resolveSingleDocumentFromPayload(array $payload): ?ResolvedDocumentDto
	{
		$documents = $this->resolveDocumentsFromPayload($payload);
		if (empty($documents))
		{
			return null;
		}

		return $documents[0] ?? null;
	}

	private function resolveDocumentsFromPayload(array $payload): array
	{
		$result = $this->getDocumentResolver()->resolveFromPayload($payload);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return [];
		}

		return $result->getDocuments()?->documents ?? [];
	}

	private function checkBizprocFeature(): bool
	{
		if (!\CBPRuntime::isFeatureEnabled())
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_LIB_API_CONTROLLER_WORKFLOW_STARTER_ERROR_BIZPROC_FEATURE_DISABLED') ?? '')
			);

			return false;
		}

		return true;
	}

	private function getCurrentUserId(): int
	{
		return (int)($this->getCurrentUser()?->getId());
	}

	private function prepareWorkflowParameters(
		array $templateParameters,
		array $parametersDocumentType,
		string $keyPrefix = '',
	): ?array
	{
		$request = $this->getRequest();
		$allRequestParameters = array_merge($request->toArray(), $request->getFileList()->toArray());

		$requestParameters = [];
		foreach($templateParameters as $key => $property)
		{
			$searchKey = $keyPrefix . $key;
			$requestParameters[$key] = $allRequestParameters[$searchKey] ?? null;
		}

		$parameters = (new WorkflowTemplateService())
			->prepareParameters(
				new PrepareParametersRequest(
					templateParameters: $templateParameters,
					requestParameters: $requestParameters,
					complexDocumentType: $parametersDocumentType,
				)
			)
		;

		if ($parameters->isSuccess())
		{
			return $parameters->getParameters();
		}

		$this->addErrors($parameters->getErrors());

		return null;
	}
}
