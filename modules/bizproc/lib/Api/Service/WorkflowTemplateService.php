<?php

namespace Bitrix\Bizproc\Api\Service;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Data\WorkflowTemplateService\WorkflowTemplate;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Enum\Template\CreationMethod;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeRequestSource;
use Bitrix\Bizproc\Api\Enum\Template\TemplatePublicationType;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateHistoryService\RecordChangeRequest;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateHistoryService\RecordPublicationRequest;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateService as WorkflowTemplateRequest;
use Bitrix\Bizproc\Api\Response\Error;
use Bitrix\Bizproc\Api\Response\WorkflowTemplateHistoryService\RecordPublicationResponse;
use Bitrix\Bizproc\Api\Response\WorkflowTemplateService as WorkflowTemplateResponse;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\WorkflowTemplate\VersionChoice;
use Bitrix\Bizproc\Internal\Service\WorkflowStart\SystemParameters;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\WorkflowTemplateRepository;
use Bitrix\Bizproc\Workflow\Template\AgentOwnedMetadata;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Service\Analytics\TemplatePublicationFacts;
use Bitrix\Bizproc\Internal\Service\Pilot\CommonRevisionWriter;
use Bitrix\Bizproc\Internal\Service\Pilot\SettingsFreezeGate;
use Bitrix\Bizproc\Internal\Service\Pilot\StartFormParameters;
use Bitrix\Bizproc\Internal\Service\ProcessControl\SubscriptionRegistry;
use Bitrix\Bizproc\Internal\Service\Template\PublicationKind;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\TemplateBlockErrorLocator;
use Bitrix\Bizproc\Internal\Service\TemplateChange\CanvasBaseStateProvider;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\WriteBoundary;
use Bitrix\Bizproc\Internal\Service\Trigger\Schedule\ScheduledTriggerSyncService;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\PublishTemplateConstantsAccessPolicy;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateActivationOutcome;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateActivationWriter;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateConstantsAccessPolicyInterface;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplatePersistAccessService;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateTrackingService;
use Bitrix\Bizproc\Internal\Service\ProcessData\ProcessDataFeature;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication;
use Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublicationIntent;
use Bitrix\Bizproc\Public\ProcessData\Service\ProcessDataMechanicsResolver;
use Bitrix\Bizproc\Public\Provider\PilotVisibilityProvider;
use Bitrix\Bizproc\Public\Provider\TemplateAccessProvider;
use Bitrix\Bizproc\Public\Service\Analytics\AnalyticsReporter;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\TemplatePublicationNotifier;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;

class WorkflowTemplateService
{
	// A draft born of the editor counts from one: zero is reserved for the drafts written past it, where
	// there is nothing to compare a revision against.
	private const FIRST_DRAFT_REVISION = 1;
	private WorkflowAccessService $accessService;
	private TemplateAccessService $templateAccessService;
	private TemplateAccessProvider $templateAccessProvider;
	private WorkflowTemplateHistoryService $historyService;
	private SettingsFreezeGate $settingsFreezeGate;
	private StartFormParameters $startFormParameters;
	private PilotVisibilityProvider $pilotVisibilityProvider;
	private CommonRevisionWriter $commonRevisionWriter;
	private TemplatePersistAccessService $templatePersistAccessService;
	private TemplateConstantsAccessPolicyInterface $templateConstantsAccessPolicy;
	private TemplatePublicationNotifier $publicationNotifier;
	private CanvasBaseStateProvider $canvasBaseState;

	public function __construct(
		?WorkflowAccessService $accessService = null,
		?TemplateAccessService $templateAccessService = null,
		?TemplateAccessProvider $templateAccessProvider = null,
		?WorkflowTemplateHistoryService $historyService = null,
		?SettingsFreezeGate $settingsFreezeGate = null,
		?StartFormParameters $startFormParameters = null,
		?PilotVisibilityProvider $pilotVisibilityProvider = null,
		?CommonRevisionWriter $commonRevisionWriter = null,
		?TemplatePersistAccessService $templatePersistAccessService = null,
		?TemplateConstantsAccessPolicyInterface $templateConstantsAccessPolicy = null,
		?TemplatePublicationNotifier $publicationNotifier = null,
		?CanvasBaseStateProvider $canvasBaseState = null,
	)
	{
		$this->accessService = $accessService ?? new WorkflowAccessService();
		$this->templateAccessService = $templateAccessService ?? new TemplateAccessService();
		$this->templateAccessProvider = $templateAccessProvider ?? new TemplateAccessProvider();
		$this->historyService = $historyService ?? new WorkflowTemplateHistoryService();
		$this->settingsFreezeGate = $settingsFreezeGate ?? new SettingsFreezeGate();
		$this->startFormParameters = $startFormParameters ?? new StartFormParameters();
		$this->pilotVisibilityProvider = $pilotVisibilityProvider ?? new PilotVisibilityProvider();
		$this->commonRevisionWriter = $commonRevisionWriter ?? new CommonRevisionWriter();
		$this->templatePersistAccessService = $templatePersistAccessService
			?? new TemplatePersistAccessService(
				$this->accessService,
				$this->templateAccessService,
				$this->historyService,
			);
		$this->templateConstantsAccessPolicy = $templateConstantsAccessPolicy
			?? new PublishTemplateConstantsAccessPolicy($this->templatePersistAccessService);
		$this->publicationNotifier = $publicationNotifier ?? new TemplatePublicationNotifier();
		$this->canvasBaseState = $canvasBaseState ?? new CanvasBaseStateProvider();
	}

	/**
	 * Persist gate for the live-save / draft-save / constants paths. An existing template is writable only
	 * through its own document type; on top of that Nodes templates are governed by the template ACL and
	 * split into publish (activation of the live row) and edit (draft).
	 */
	private function canPersist(
		int $templateId,
		array $documentType,
		int $userId,
		bool $publish,
		array $fields = [],
		?ErrorCollection $accessErrors = null,
	): bool
	{
		return $this->templatePersistAccessService->canPersist(
			$templateId, $documentType, $userId, $publish, $fields, $accessErrors,
		);
	}

	/**
	 * Import / export gate: the legacy CreateWorkflow right, and only on a document type the template
	 * really belongs to. A request carrying another one reaches into a foreign entity.
	 */
	private function canTransfer(int $templateId, array $documentType, int $userId): bool
	{
		$template = $this->getTemplateAccessInfo($templateId);
		if ($template !== null && !\CBPHelper::isEqualDocument($template['documentType'], $documentType))
		{
			return false;
		}

		return $this->accessService->canCreateWorkflow($documentType, $userId);
	}

	/**
	 * The gates of one save ask about the same template row, so it is read once. The memory is dropped as
	 * soon as the row is overwritten: a save can change both the type of the template and its document type.
	 *
	 * @return array{documentType: string[], isNodes: bool, inHistory: bool}|null null when there is no such
	 * template row
	 */
	private function getTemplateAccessInfo(int $templateId): ?array
	{
		return $this->templatePersistAccessService->getTemplateAccessInfo($templateId);
	}

	private function isNewNodesTemplate(array $fields, array $documentType): bool
	{
		$fields['DOCUMENT_TYPE'] = $documentType;

		return \CBPWorkflowTemplateLoader::getLoader()->getTemplateType($fields)
			=== WorkflowTemplateType::Nodes->value;
	}

	/**
	 * The PROCESS_DATA marker belongs to the server: whatever a client sent under that name is dropped, and
	 * the marker is put back only for a nodes template being created while the feature is on. It is set once,
	 * at birth, and never removed - an existing template can neither gain it nor lose it here. The check does
	 * not depend on checkAccess: the designer authorizes the creation in the controller and creates the row
	 * with the check off.
	 */
	private function applyProcessDataMarker(int $templateId, WorkflowTemplate $template): array
	{
		$fields = $template->getFields();
		$settings = is_array($fields['TEMPLATE_SETTINGS'] ?? null) ? $fields['TEMPLATE_SETTINGS'] : [];
		unset($settings[ProcessDataMechanicsResolver::MARKER]);

		if (
			$templateId <= 0
			&& ProcessDataFeature::isEnabled()
			&& $this->isNewNodesTemplate($fields, $template->getDocumentType())
		)
		{
			$settings[ProcessDataMechanicsResolver::MARKER] = ProcessDataMechanicsResolver::MARKER_VALUE;
		}

		$fields['TEMPLATE_SETTINGS'] = $settings;

		ProcessDataMechanicsResolver::clearMarkerCache($templateId);

		return $fields;
	}

	/**
	 * The type of a row decides which ACL owns it: a Nodes template answers to the template ACL.
	 * The type is derived from TEMPLATE and AUTO_EXECUTE,
	 * and this path may write both, so without the refusal the holder of a per-template right could publish
	 * once with another root and take its own row out of that ACL for good.
	 *
	 * The save is refused rather than half-applied: the product offers no transition out of the node editor, so
	 * keeping the type while storing a foreign graph would leave the row with a type its own content denies.
	 * Only requests that asked for the access check are measured - internal callers keep writing through, and
	 * conversion by import stays where it was, on the legacy right of the document type.
	 */
	private function takesTemplateOutOfNodes(int $templateId, array $fields): bool
	{
		if (!($this->getTemplateAccessInfo($templateId)['isNodes'] ?? false))
		{
			return false;
		}

		$computedType = \CBPWorkflowTemplateLoader::getLoader()->getTemplateType($fields, $templateId);

		return $computedType !== null && $computedType !== WorkflowTemplateType::Nodes->value;
	}

	public function getList(
		WorkflowTemplateRequest\GridTemplateRequest $request,
	): WorkflowTemplateResponse\GridTemplateResponse
	{
		$query = WorkflowTemplateTable::query()
			->setSelect([
				'ID',
				'NAME',
				'DESCRIPTION',
				'UPDATED_BY',
				'CREATED_BY',
				'MODIFIED',
				'AUTO_EXECUTE',
				'UPDATED_USER',
				'CREATED_USER',
				'USER',
			])
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->setOrder($request->getOrder())
			->setLimit($request->getLimit())
			->countTotal(true)
		;

		if ($request->hasOffset())
		{
			$query->setOffset($request->getOffset());
		}

		$filters = $request->getOrmFilter();
		if ($filters)
		{
			$query->setFilter($filters);
		}

		// The line of search of the header narrows what the filter already asks for: where() is a separate
		// handler joined with AND, so the search stays conjunctive with the conditions of the filter.
		$searchQuery = (string)$request->getFilterSearchQuery();
		if ($searchQuery !== '')
		{
			$query->where(
				Query::filter()
					->logic('or')
					->whereLike('NAME', "%$searchQuery%")
					->whereLike('DESCRIPTION', "%$searchQuery%"),
			);
		}

		// The condition of the start points is an object the array filter cannot carry: where() joins it with AND.
		$templateCondition = $request->getTemplateCondition();
		if ($templateCondition !== null)
		{
			$query->where($templateCondition);
		}

		// Visibility scope by the caller's edit area (replaces the CREATED_BY=self filter). Applied after
		// setFilter() so it is not overwritten; fail-closed for users without an edit scope.
		$entityFilter = $this->templateAccessProvider->getEntityFilter(
			$request->getFilterUserId(),
			PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
		);
		foreach ($entityFilter as $filterKey => $filterValue)
		{
			// The area may arrive as a nested ConditionTree, which the array filter cannot carry: setFilterChains()
			// only recurses into arrays and would hand the object over to CSQLWhere. where() is a separate
			// handler joined with AND, so the restrictions above stay conjunctive with the area.
			if ($filterKey === TemplateAccessProvider::SCOPE_CONDITION_KEY)
			{
				$query->where($filterValue);

				continue;
			}

			$query->addFilter($filterKey, $filterValue);
		}

		$queryResult = $query->exec();
		$response = new WorkflowTemplateResponse\GridTemplateResponse();
		$response->setTotalCount($queryResult->getCount());
		$response->setCollection($queryResult->fetchCollection());

		return $response;
	}

	public function prepareParameters(
		WorkflowTemplateRequest\PrepareParametersRequest $request,
	): WorkflowTemplateResponse\PrepareParametersResponse
	{
		try
		{
			\CBPHelper::parseDocumentId($request->complexDocumentType);
		}
		catch (\CBPArgumentNullException $e)
		{
			return WorkflowTemplateResponse\PrepareParametersResponse::createError(
				\Bitrix\Bizproc\Error::createFromThrowable($e),
			);
		}

		$templateParameters = $request->shieldSystemParameters
			? SystemParameters::withoutSystem($request->templateParameters)
			: $request->templateParameters
		;

		$parameters = [];
		foreach ($templateParameters as $key => $property)
		{
			$value = $request->requestParameters[$key] ?? null;

			if ($property['Type'] === FieldType::FILE)
			{
				if (!empty($value) && isset($value['name']))
				{
					$parameters[$key] = $value;
					if (is_array($value['name']))
					{
						$parameters[$key] = [];
						\CFile::ConvertFilesToPost($value, $parameters[$key]);
					}
				}
				elseif ($this->isCorrectSignedFileIds($value))
				{
					$parameters[$key] = $value;
				}

				continue;
			}

			$parameters[$key] = $value;
		}

		$errors = [];
		$checkedParameters = \CBPWorkflowTemplateLoader::checkWorkflowParameters(
			$templateParameters, $parameters, $request->complexDocumentType, $errors,
		);

		if ($request->shieldSystemParameters)
		{
			$parameters = SystemParameters::shield($parameters, $request->templateParameters);
			$checkedParameters = SystemParameters::shield($checkedParameters, $request->templateParameters);
		}

		$response
			= (new WorkflowTemplateResponse\PrepareParametersResponse())
				->setRawParameters($parameters)
				->setParameters($checkedParameters)
		;

		if ($errors)
		{
			foreach ($errors as $error)
			{
				// the field key travels to the client: the start form moves the focus to the first
				// control with an error and binds the error message to it
				$customData = isset($error['parameter']) ? ['parameter' => $error['parameter']] : null;

				$response->addError(new \Bitrix\Bizproc\Error($error['message'], $error['code'], $customData));
			}
		}

		return $response;
	}

	public function setConstants(
		WorkflowTemplateRequest\SetConstantsRequest $request,
	): WorkflowTemplateResponse\SetConstantsResponse
	{
		if ($request->templateId <= 0)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError(new Error('negative template id'));
		}

		if ($request->userId <= 0)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError(new Error('negative user id'));
		}

		try
		{
			\CBPHelper::parseDocumentId($request->complexDocumentType);
		}
		catch (\CBPArgumentNullException $e)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError(Error::createFromThrowable($e));
		}

		// Measured before the policy, so that no policy lets the constants of a catalogue template change.
		if ($this->templatePersistAccessService->isSystemNodesTemplate($request->templateId))
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError(
				ErrorMessage::ACCESS_DENIED->getCodedError(),
			);
		}

		if (
			!$this->templateConstantsAccessPolicy->canWrite(
				$request->templateId,
				$request->complexDocumentType,
				$request->userId,
			)
		)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError(new Error('access denied'));
		}

		// Check before parsing uploads, while the loader repeats the authoritative check under the row lock.
		$freezeRefusal = $this->settingsFreezeGate->findRefusal($request->templateId);
		if ($freezeRefusal !== null)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError($freezeRefusal);
		}

		$constants = \CBPWorkflowTemplateLoader::getTemplateConstants($request->templateId);
		if (!is_array($constants) || !$constants)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createOk();
		}

		$preparedResult = $this->prepareParameters(
			new WorkflowTemplateRequest\PrepareParametersRequest(
				templateParameters: $constants,
				requestParameters: $request->requestConstants,
				complexDocumentType: $request->complexDocumentType,
				shieldSystemParameters: false,
			),
		);

		if (!$preparedResult->isSuccess())
		{
			return (new WorkflowTemplateResponse\SetConstantsResponse())->addErrors($preparedResult->getErrors());
		}

		$preparedConstants = $preparedResult->getParameters();
		foreach ($constants as $key => $constant)
		{
			$constants[$key]['Default'] = $preparedConstants[$key] ?? null;
		}

		try
		{
			$user = new \CBPWorkflowTemplateUser($request->userId);
			\CBPWorkflowTemplateLoader::update(
				$request->templateId,
				[
					'CONSTANTS' => $constants,
					'USER_ID' => $user->getId(),
					'MODIFIER_USER' => $user,
				],
				actorId: $user->getId(),
				changeAttribution: TemplateChangeAttribution::forUser(
					(int)$user->getId(),
					TemplateChangeRequestSource::StartParameters,
				),
			);
		}
		catch (\CBPWorkflowTemplateValidationException $exception)
		{
			$response = new WorkflowTemplateResponse\SetConstantsResponse();
			foreach ($exception->getErrors() as $error)
			{
				$response->addError(new Error($error['message'], $error['code'] ?? 0));
			}

			return $response;
		}
		catch (\Exception $e)
		{
			return WorkflowTemplateResponse\SetConstantsResponse::createError(
				new Error('something go wrong, try again'),
			);
		}

		ServiceLocator::getInstance()->get(ScheduledTriggerSyncService::class)?->syncByTemplate($request->templateId);

		return WorkflowTemplateResponse\SetConstantsResponse::createOk();
	}

	public function prepareStartParameters(
		WorkflowTemplateRequest\PrepareStartParametersRequest $request,
	): WorkflowTemplateResponse\PrepareStartParametersResponse
	{
		if ($request->templateId <= 0)
		{
			return WorkflowTemplateResponse\PrepareStartParametersResponse::createError(
				ErrorMessage::INVALID_PARAM_ARG->getError(
					[
						'#PARAM#' => 'templateId',
						'#VALUE#' => $request->templateId,
					],
					ErrorMessage::INVALID_PARAM_ARG->value,
				),
			);
		}

		if ($request->targetUserId <= 0)
		{
			return WorkflowTemplateResponse\PrepareStartParametersResponse::createError(
				ErrorMessage::INVALID_PARAM_ARG->getError(
					[
						'#PARAM#' => 'targetUserId',
						'#VALUE#' => $request->targetUserId,
					],
					ErrorMessage::INVALID_PARAM_ARG->value,
				),
			);
		}

		try
		{
			\CBPHelper::parseDocumentId($request->complexDocumentType);
		}
		catch (\CBPArgumentNullException $e)
		{
			return WorkflowTemplateResponse\PrepareStartParametersResponse::createError(Error::createFromThrowable($e));
		}

		// the identifier comes from the request and no list is built on the way here, so the templates a
		// pilot acts on are asked about one by one: the narrowing of the lists alone would be bypassed by
		// naming the identifier directly. The question is asked before the row is read, so a template this
		// employee may not see leaves by the branch of a template that does not exist - same code, same
		// message, same delay
		$template = null;
		if ($this->pilotVisibilityProvider->isVisible($request->targetUserId, $request->templateId))
		{
			$template
				= \CBPWorkflowTemplateLoader::getList(
					[],
					[
						'ID' => $request->templateId,
						'DOCUMENT_TYPE' => $request->complexDocumentType,
						'ACTIVE' => 'Y',
						'<AUTO_EXECUTE' => \CBPDocumentEventType::Automation,
					],
					false,
					false,
					['ID', 'PARAMETERS'],
				)->fetch()
			;
		}

		if (!$template)
		{
			return WorkflowTemplateResponse\PrepareStartParametersResponse::createError(
				ErrorMessage::TEMPLATE_NOT_FOUND->getError(
					['#ID#' => $request->templateId],
					ErrorMessage::TEMPLATE_NOT_FOUND->value,
				),
			);
		}

		// the fields belong to the version that will be started for this employee, and not to the live row
		// the template is read by
		$templateParameters = $this->startFormParameters->forInitiator(
			$request->templateId,
			$request->targetUserId,
			$request->manualStartSurface,
			is_array($template['PARAMETERS']) ? $template['PARAMETERS'] : [],
		);

		$workflowParameters = [];
		if ($templateParameters)
		{
			$preparedParameters = $this->prepareParameters(
				new WorkflowTemplateRequest\PrepareParametersRequest(
					$templateParameters,
					$request->requestParameters,
					$request->complexDocumentType,
				),
			);

			if (!$preparedParameters->isSuccess())
			{
				return (new WorkflowTemplateResponse\PrepareStartParametersResponse())->addErrors(
					$preparedParameters->getErrors(),
				);
			}

			$workflowParameters = $preparedParameters->getParameters();
		}

		$workflowParameters[\CBPDocument::PARAM_TAGRET_USER] = 'user_' . $request->targetUserId;
		$workflowParameters[\CBPDocument::PARAM_DOCUMENT_EVENT_TYPE] = $request->eventType;
		$workflowParameters[VersionChoice::PARAMETER_SCHEMA_TOKEN] = VersionChoice::parameterSchemaToken(
			$templateParameters,
		);

		return (new WorkflowTemplateResponse\PrepareStartParametersResponse())->setParameters($workflowParameters);
	}

	/**
	 * Saves a template in its own transaction and tells about the publication of the response once it is committed.
	 *
	 * Must not be called inside a transaction of the caller with the intent of a publication: the commit of the
	 * write would not be the real one, and the handlers of the publication would start before it.
	 * Such a caller uses {@see saveTemplateInOuterTransaction()} and tells about the publication after its commit.
	 */
	public function saveTemplate(
		WorkflowTemplateRequest\SaveTemplateRequest $request,
		bool $withoutCommonVersion = false,
	): WorkflowTemplateResponse\SaveTemplateResponse
	{
		$response = $this->saveTemplateInternal($request, $withoutCommonVersion, invalidateCache: true);
		AnalyticsReporter::get()->templatePublicationRecorded(
			$response->getTemplateId(),
			$response,
			(int)$request->user->getId(),
		);

		// The write is committed and the caches of the template are dropped: a handler started synchronously
		// reads the published version.
		$publication = $response->getPublication();
		if ($publication !== null)
		{
			$this->publicationNotifier->notify($publication);
		}

		return $response;
	}

	/**
	 * Saves a template as part of a transaction opened by the caller.
	 *
	 * The caller invalidates the cache after its transaction commits, and reports the publication facts of the
	 * response then as well. The publication of the response is told about by the caller too, after its commit:
	 * see {@see TemplatePublicationNotifier}.
	 */
	public function saveTemplateInOuterTransaction(
		WorkflowTemplateRequest\SaveTemplateRequest $request,
		bool $withoutCommonVersion = false,
	): WorkflowTemplateResponse\SaveTemplateResponse
	{
		return $this->saveTemplateInternal($request, $withoutCommonVersion, invalidateCache: false);
	}

	private function saveTemplateInternal(
		WorkflowTemplateRequest\SaveTemplateRequest $request,
		bool $withoutCommonVersion,
		bool $invalidateCache,
	): WorkflowTemplateResponse\SaveTemplateResponse
	{
		$response = new WorkflowTemplateResponse\SaveTemplateResponse();
		$isNewNodesTemplate = false;
		$canPublishNewNodesTemplate = false;
		$fields = $request->fields;

		try {
			$template = WorkflowTemplate::createFromRequest($request);
			if ($request->checkAccess)
			{
				$documentType = $this->getDocumentType($request->parameters);
				if (is_null($documentType))
				{
					$errorMsg = ErrorMessage::INVALID_PARAM_ARG->getError([
						'#PARAM#' => 'DOCUMENT_TYPE',
						'#VALUE#' => $documentType,
					]);
					$response->addError($errorMsg);

					return $response;
				}

				// A catalogue template belongs to its installer: no right lets a request overwrite it.
				if ($this->templatePersistAccessService->isSystemNodesTemplate($template->getTemplateId()))
				{
					$response->addError(ErrorMessage::ACCESS_DENIED->getCodedError());

					return $response;
				}

				$isNewNodesTemplate = $request->templateId <= 0
					&& $this->isNewNodesTemplate($template->getFields(), $documentType);
				$canPublishNewNodesTemplate = $isNewNodesTemplate
					&& $this->templateAccessService->canPublish(0, $request->user->getId(), $documentType);
				$accessErrors = $request->reportAccessErrors ? new ErrorCollection() : null;
				$hasAccess = $isNewNodesTemplate
					? $this->templateAccessService->canCreate($request->user->getId(), $documentType)
					: $this->canPersist(
						$template->getTemplateId(),
						$documentType,
						$request->user->getId(),
						publish: true,
						fields: $template->getFields(),
						accessErrors: $accessErrors,
					);

				if (!$hasAccess)
				{
					$response->addError(
						$accessErrors[0] ?? ErrorMessage::ACCESS_DENIED->getError(),
					);

					return $response;
				}
			}

			$templateId = $template->getTemplateId();
			$fields = $this->applyRestoredTemplateLevelFields(
				$templateId,
				$request->draftId,
				$this->applyProcessDataMarker($templateId, $template),
			);
			if ($isNewNodesTemplate && !$canPublishNewNodesTemplate)
			{
				$fields['TEMPLATE'] = [];
				$fields['AUTO_EXECUTE'] = \CBPDocumentEventType::None;
			}
			// A write to a missing template must be refused by fact, not silently reported as success:
			// the loader path swallows the ORM UpdateResult, so existence is verified here.
			if ($templateId > 0 && !$this->templateExists($templateId))
			{
				$response->addError($this->createTemplateNotFoundError($templateId));

				return $response;
			}

			if ($request->checkAccess && $this->takesTemplateOutOfNodes($templateId, $fields))
			{
				$response->addError(ErrorMessage::WRONG_TEMPLATE->getError());

				return $response;
			}


			$writeResponse = $this->writeTemplate(
				$templateId,
				$fields,
				$request,
				$withoutCommonVersion,
				$invalidateCache,
			);
			if (!$writeResponse->isSuccess())
			{
				$response->addErrors($writeResponse->getErrors());
				$response->setActivityErrors($writeResponse->getActivityErrors());

				return $response;
			}

			$response
				->setTemplateId($writeResponse->getTemplateId())
				->setPublicationFacts($writeResponse->getPublicationFacts())
				->setPublication($writeResponse->getPublication())
				->setActivation($writeResponse->isActive(), $writeResponse->getActivationBlock())
			;

			$this->handleTrackOnOption($response->getTemplateId(), $fields);
		}
		catch (\Throwable $exception)
		{
			if (method_exists($exception, 'getErrors'))
			{
				$errors = (new TemplateBlockErrorLocator())->locate(
					$fields['TEMPLATE'] ?? [], $exception->getErrors(),
				);
				$response->setActivityErrors($errors);
				foreach ($errors as $error)
				{
					$response->addError(new Error($error['message'], $error['code'] ?? 0));
				}
			}
			else
			{
				$response->addError(new Error($exception->getMessage(), $exception->getCode()));
			}
		}

		return $response;
	}

	/**
	 * The multi-table write (template + settings) and the version record run in one transaction so a
	 * mid-write failure cannot leave a partial commit or a published version without its snapshot.
	 *
	 * A write carrying the intent of a publication returns its fact, taken in the same transaction: the verdict of
	 * the first publication under the row lock and the snapshot of the written row. Only a committed write has it.
	 */
	private function writeTemplate(
		int $templateId,
		array $fields,
		WorkflowTemplateRequest\SaveTemplateRequest $request,
		bool $withoutCommonVersion,
		bool $invalidateCache,
	): WorkflowTemplateResponse\SaveTemplateResponse
	{
		$response = new WorkflowTemplateResponse\SaveTemplateResponse();
		$isUpdate = $templateId > 0;
		$publicationIntent = $request->publicationIntent;
		$publication = null;
		// The registry of triggers drops the cache of the subscribers inside the write when the template holds a
		// process control node before or after it: the publication tells the notifier whether it did.
		$registryVersion = SubscriptionRegistry::getVersion();

		$connection = \Bitrix\Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			if ($templateId > 0)
			{
				// The one row lock of the publication: the guard of the draft below writes the draft row, so the
				// template row is taken first, in the order a draft save takes them. The writers below reuse it.
				if (!WorkflowTemplateTable::lockRow($templateId))
				{
					self::rollback($connection);
					$response->addError($this->createTemplateNotFoundError($templateId));

					return $response;
				}
				$draftError = $this->getPublicationDraftError($request);
				if ($draftError !== null)
				{
					self::rollback($connection);
					$response->addError($draftError);

					return $response;
				}

				$publicationResponse = $this->writeCommonVersion(
					$templateId,
					$fields,
					$request->user->getId(),
					rowLocked: true,
					takeVerdict: $publicationIntent !== null,
					attribution: $request->attribution,
				);
				$publicationFacts = $publicationResponse->getPublicationFacts();
			}
			else
			{
				// Creating a template publishes nothing: the journal only remembers the birth, so the
				// history stays empty until the user publishes for the first time.
				// Authorship comes from the user this save was authorized for, not from the global one: it
				// decides the "own templates" scope, so the two must be the same person by construction.
				// A creation without a common version is not a publication either: the first one for
				// everyone dates the template later.
				$publicationFacts = TemplatePublicationFacts::forInsert($fields, $withoutCommonVersion);
				$templateId = (int)\CBPWorkflowTemplateLoader::add(
					$fields,
					actorId: $request->user->getId(),
					markFirstPublication: !$withoutCommonVersion,
					creationMethod: CreationMethod::Scratch,
					journalChange: false,
				);
				$publicationResponse = new RecordPublicationResponse();
				if (
					$withoutCommonVersion
					&& !$this->commonRevisionWriter->writeCommonRevisionForUpdate($templateId, [])
				)
				{
					throw new PersistenceException(
						"Unable to mark workflow template {$templateId} as having no common version",
					);
				}

				if (!$this->recordCreation($templateId, $request))
				{
					self::rollback($connection);
					$response->addError(ErrorMessage::TEMPLATE_HISTORY_UNAVAILABLE->getCodedError());

					return $response;
				}
			}
		}
		catch (\Throwable $exception)
		{
			self::rollback($connection);

			throw $exception;
		}

		if (!$publicationResponse->isSuccess())
		{
			self::rollback($connection);
			$response->addErrors($publicationResponse->getErrors());
			$response->setActivityErrors($publicationResponse->getData()['activityErrors'] ?? []);

			return $response;
		}

		$activation = null;
		if ($isUpdate && $request->activate)
		{
			try
			{
				$activation = $this->activateOnPublication($templateId, $request);
			}
			catch (\Throwable $exception)
			{
				self::rollback($connection);

				throw $exception;
			}

			if ($activation->error !== null)
			{
				self::rollback($connection);
				$response->addError($activation->error);

				return $response;
			}
		}

		// A creation without a common version publishes nothing, whatever the request intends.
		if ($publicationIntent !== null && ($isUpdate || !$withoutCommonVersion))
		{
			try
			{
				$publication = $this->takePublication(
					$templateId,
					$fields,
					$request,
					$publicationIntent,
					$publicationFacts?->kind() === PublicationKind::First,
					$publicationResponse->getVersionNumber(),
					SubscriptionRegistry::getVersion() !== $registryVersion,
				);
			}
			catch (\Throwable $exception)
			{
				self::rollback($connection);

				throw $exception;
			}
		}

		$connection->commitTransaction();
		if ($isUpdate && $invalidateCache)
		{
			\CBPWorkflowTemplateLoader::invalidateCachesAfterUpdate($templateId, $fields);
		}

		return
			$response
				->setTemplateId($templateId)
				->setPublicationFacts($publicationFacts)
				->setPublication($publication)
				->setActivation($activation?->isActive, $activation?->block)
		;
	}

	/**
	 * Puts the template to work as a step of its publication, under the row lock the publication holds. An active
	 * template is left as it is: neither the guard nor the writer is asked, and the triggers are synchronized by the
	 * write of the publication alone.
	 */
	private function activateOnPublication(
		int $templateId,
		WorkflowTemplateRequest\SaveTemplateRequest $request,
	): TemplateActivationOutcome
	{
		$row = WorkflowTemplateTable::query()
			->setSelect(['ACTIVE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		if (!is_array($row))
		{
			throw new PersistenceException("Workflow template {$templateId} was not found");
		}

		if ($row['ACTIVE'] === 'Y')
		{
			return new TemplateActivationOutcome(changed: false, isActive: true);
		}

		return ServiceLocator::getInstance()->get(TemplateActivationWriter::class)->write(
			$templateId,
			true,
			$request->attribution ?? TemplateChangeAttribution::forUser(
				(int)$request->user->getId(),
				TemplateChangeRequestSource::Editor,
			),
			rowLocked: true,
			currentActive: 'N',
		);
	}

	/**
	 * The snapshot of the publication, read from the written row in the transaction of the write: a publication of
	 * a scheme of the new editor only.
	 *
	 * @param int $versionNumber the version the write put into the journal of the template, 0 - none
	 * @param bool $registryTouched the write dropped the cache of the subscribers of the process control nodes
	 */
	private function takePublication(
		int $templateId,
		array $fields,
		WorkflowTemplateRequest\SaveTemplateRequest $request,
		TemplatePublicationIntent $intent,
		bool $isFirst,
		int $versionNumber,
		bool $registryTouched,
	): ?TemplatePublication
	{
		if (\CBPHelper::isEmptyValue($fields['TEMPLATE'] ?? null))
		{
			return null;
		}

		$row = WorkflowTemplateTable::getRow([
			'select' => ['NAME', 'MODIFIED', 'TYPE'],
			'filter' => ['=ID' => $templateId],
		]);
		if (
			!is_array($row)
			|| $row['TYPE'] !== WorkflowTemplateType::Nodes->value
			|| !$row['MODIFIED'] instanceof \Bitrix\Main\Type\DateTime
		)
		{
			return null;
		}

		return new TemplatePublication(
			templateId: $templateId,
			templateName: (string)$row['NAME'],
			publishedBy: (int)$request->user->getId(),
			publishedAt: $row['MODIFIED'],
			mode: $intent->mode,
			source: $intent->source,
			isFirst: $isFirst,
			versionNumber: $versionNumber,
			registryTouched: $registryTouched,
		);
	}

	private function getPublicationDraftError(
		WorkflowTemplateRequest\SaveTemplateRequest $request,
	): ?\Bitrix\Bizproc\Error
	{
		if (!$request->useEditConflictGuard || $request->draftRevision === null)
		{
			return null;
		}

		$latestDraft = WorkflowTemplateDraftTable::getLatestDraftByTemplateId($request->templateId);
		if ($latestDraft === null || (int)$latestDraft['ID'] !== $request->draftId)
		{
			return $this->createDraftNotFoundError($latestDraft === null ? 0 : (int)$latestDraft['ID']);
		}

		$storedRevision = (int)$latestDraft['REVISION'];
		if ($storedRevision !== $request->draftRevision)
		{
			return $this->createRevisionConflictError($storedRevision, (int)$latestDraft['USER_ID']);
		}

		$affected = WorkflowTemplateDraftTable::updateByFilter(
			[
				'=ID' => $request->draftId,
				'=TEMPLATE_ID' => $request->templateId,
				'=REVISION' => $storedRevision,
			],
			['REVISION' => $storedRevision + 1],
		);
		if ($affected === 0)
		{
			$latestDraft = WorkflowTemplateDraftTable::getLatestDraftByTemplateId($request->templateId);
			if ($latestDraft === null || (int)$latestDraft['ID'] !== $request->draftId)
			{
				return $this->createDraftNotFoundError($latestDraft === null ? 0 : (int)$latestDraft['ID']);
			}

			return $this->createRevisionConflictError(
				(int)$latestDraft['REVISION'],
				(int)$latestDraft['USER_ID'],
			);
		}

		return null;
	}

	/**
	 * Rolls the write back, whether the transaction of the write is the outer one or a savepoint inside the
	 * transaction of a caller. In the nested case the platform rolls back to the savepoint and only then
	 * reports the nested rollback as unsupported: that report must not replace the refusal being returned,
	 * which is what the caller is waiting for. Same idiom as
	 * {@see \CBPWorkflowTemplateLoader::rollbackTransaction()}.
	 */
	private static function rollback(\Bitrix\Main\DB\Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Bitrix\Main\DB\TransactionException)
		{
		}
	}

	/**
	 * Writes a pilot version as the common one without repeating the request-level access checks.
	 *
	 * The caller owns the transaction, including the row lock that protects the pilot identity. The common
	 * template write and its history record therefore commit or roll back together with the pilot cascade,
	 * and the caller reports the publication facts of the response after its commit.
	 */
	public function publishCommonVersion(int $templateId, array $fields, int $userId): RecordPublicationResponse
	{
		return $this->writeCommonVersion($templateId, $fields, $userId, true);
	}

	/**
	 * An import over an existing template replaces its common version, so a template kept in the history gets
	 * the publication of the importer in its journal, as a save of the designer does: the publisher of a
	 * process control handler is read from that journal, and an import written past it would leave the
	 * previous author running a graph he never published. Otherwise the import stays a transfer: it marks no
	 * first publication and is still refused by the guard of frozen settings, as before.
	 *
	 * A system import replaces the common version as well, and its publication is one of «System».
	 */
	public function importCommonVersion(
		int $templateId,
		array $fields,
		int $userId,
		bool $systemImport = false,
	): RecordPublicationResponse
	{
		$connection = \Bitrix\Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			$response = $this->writeCommonVersion(
				$templateId,
				$fields,
				$systemImport ? 0 : $userId,
				isTransfer: true,
				systemImport: $systemImport,
			);
		}
		catch (\Throwable $exception)
		{
			self::rollback($connection);

			throw $exception;
		}

		if (!$response->isSuccess())
		{
			self::rollback($connection);

			return $response;
		}

		$connection->commitTransaction();
		\CBPWorkflowTemplateLoader::invalidateCachesAfterUpdate($templateId, $fields);

		return $response;
	}

	/**
	 * The common-template write and its history record are inseparable. The caller is responsible for the
	 * transaction boundary and for invalidating caches after its whole operation commits.
	 *
	 * $isTransfer - the write of an import: see {@see self::importCommonVersion()}.
	 * $rowLocked - the caller already holds the row lock of the template in the current transaction.
	 * $takeVerdict - the caller tells about the publication itself and needs its verdict whatever the analytics.
	 */
	private function writeCommonVersion(
		int $templateId,
		array $fields,
		int $userId,
		bool $pilotPromotion = false,
		bool $isTransfer = false,
		bool $rowLocked = false,
		bool $takeVerdict = false,
		bool $systemImport = false,
		?TemplateChangeAttribution $attribution = null,
	): RecordPublicationResponse
	{
		// The decision, the initial version and the facts of the publication are taken before the overwrite:
		// afterwards the row already carries the publication being made, and the configuration it replaces is gone.
		$isVersionedSave = $this->isVersionedSave($templateId, $fields);

		if ($isVersionedSave && !$this->historyService->ensureHistoryInitialized($templateId))
		{
			$response = new RecordPublicationResponse();
			$response->addError(ErrorMessage::TEMPLATE_HISTORY_UNAVAILABLE->getCodedError());

			return $response;
		}

		// The facts are taken only when the analytics or the caller hears of them. They read the date and may fill
		// the common revision, which belong under the row lock of the write, and their verdict goes to the loader so
		// that the row is not asked twice. Otherwise the loader decides alone under its own lock, as it did before.
		// A lock the caller already holds is reused by both.
		$publicationFacts = null;
		if (
			!$isTransfer
			&& TemplatePublicationFacts::isPublicationCandidate($fields)
			&& ($takeVerdict || AnalyticsReporter::get()->isActive())
		)
		{
			if (!$rowLocked && !WorkflowTemplateTable::lockRow($templateId))
			{
				throw new \RuntimeException("Workflow template {$templateId} was not found");
			}
			$rowLocked = true;
			$publicationFacts = TemplatePublicationFacts::forUpdate($templateId, $fields);
		}

		$publicationBase = null;
		$pilotRepository = new PilotVersionRepository();
		$hadPilot = false;

		// Authorship comes from the user this write was authorized for, not from the global one: it decides
		// the "own templates" scope, so the two must be the same person by construction.
		$update = static function (bool $rowLocked) use (
			$templateId, $fields, $systemImport, $isTransfer, $userId, $pilotPromotion, $publicationFacts,
		): void {
			\CBPWorkflowTemplateLoader::update(
				$templateId,
				$fields,
				systemImport: $systemImport,
				deferCacheInvalidation: true,
				publishesCommonVersion: !$isTransfer,
				actorId: $userId,
				publishesPilotVersion: $pilotPromotion,
				publicationKind: $publicationFacts?->kind(),
				rowLocked: $rowLocked,
				journalChange: false,
			);
		};
		try
		{
			if ($isVersionedSave)
			{
				// The base of the journal is taken from the latest draft read under the row lock, and the write
				// reuses that draft instead of reading it once more.
				$boundary = new WriteBoundary();
				$locked = $boundary->withinLockedTemplate(
					$templateId,
					function () use ($boundary, $templateId, $pilotRepository, $update, &$publicationBase, &$hadPilot) {
						$publicationBase = $this->historyService->capturePublicationBaseFromDraft(
							$templateId,
							$boundary->readDraft($templateId),
						);
						$hadPilot = $pilotRepository->hasPilot($templateId);
						$update(true);

						return new \Bitrix\Main\Result();
					},
					rowLocked: $rowLocked,
					keepsBody: true,
					sharesDraft: true,
				);
				if (!$locked->isSuccess())
				{
					throw new PersistenceException("Workflow template {$templateId} was not found");
				}
			}
			else
			{
				$update($rowLocked);
			}
		}
		catch (\CBPWorkflowTemplateValidationException $exception)
		{
			$response = new RecordPublicationResponse();
			$issues = $exception->getErrors();
			$activityErrors = (new TemplateBlockErrorLocator())->locate($fields['TEMPLATE'] ?? [], $issues);
			$response->setData(['activityErrors' => $activityErrors]);
			foreach ($issues as $index => $issue)
			{
				$response->addError(new Error($activityErrors[$index]['message'], $issue['code'], $issue));
			}

			return $response;
		}
		if (is_array($fields['TEMPLATE'] ?? null))
		{
			$stored = \Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::getByPrimary(
				$templateId, ['select' => ['TEMPLATE']])->fetch();
			$fields['TEMPLATE'] = $stored['TEMPLATE'];
		}
		$this->templatePersistAccessService->resetTemplateAccessInfo($templateId);

		$response = $isVersionedSave || $this->returnsIntoHistory($templateId, $fields)
			? $this->recordPublication(
				$templateId,
				$fields,
				$userId,
				$attribution ?? TemplateChangeAttribution::forUser(
					$userId,
					$isTransfer ? TemplateChangeRequestSource::Import : TemplateChangeRequestSource::Editor,
				),
				$publicationBase,
				$hadPilot && !$pilotRepository->hasPilot($templateId),
			)
			: new RecordPublicationResponse()
		;

		return $response->isSuccess() ? $response->setPublicationFacts($publicationFacts) : $response;
	}

	/**
	 * A write that brings back into the history a template its journal already holds publications of is a
	 * publication too: the publisher of a process control handler is read from that journal, and its last
	 * author did not publish the graph written now. The template may have been taken out of the history by an
	 * earlier write, so the decision taken before the overwrite does not see it.
	 *
	 * A template entering the history for the first time records nothing here: its configuration becomes the
	 * initial version on its first publication, see {@see WorkflowTemplateHistoryService::ensureHistoryInitialized()}.
	 * Until then its journal names nobody, and the publisher falls back to the author of the last write.
	 */
	private function returnsIntoHistory(int $templateId, array $fields): bool
	{
		return $this->isVersionedSave($templateId, $fields)
			&& $this->historyService->hasPublication($templateId, TemplatePublicationType::Common)
		;
	}

	private function recordCreation(
		int $templateId,
		WorkflowTemplateRequest\SaveTemplateRequest $request,
	): bool
	{
		return $this->historyService->recordCreation(
			$templateId,
			$request->attribution
				?? TemplateChangeAttribution::forUser((int)$request->user->getId(), TemplateChangeRequestSource::Editor),
		);
	}

	/**
	 * Only a save that actually wrote a graph into a template taking part in the history is published into
	 * the journal: an empty shell carries nothing to restore later.
	 */
	private function isVersionedSave(int $templateId, array $fields): bool
	{
		return $this->isJournaledTemplate($templateId)
			&& array_key_exists('TEMPLATE', $fields)
			&& !\CBPHelper::isEmptyValue($fields['TEMPLATE'])
		;
	}

	private function isJournaledTemplate(int $templateId): bool
	{
		return $this->getTemplateAccessInfo($templateId)['inHistory'] ?? false;
	}

	private function recordPublication(
		int $templateId,
		array $fields,
		int $userId,
		TemplateChangeAttribution $attribution,
		?array $baseState,
		bool $endsPilot,
	): RecordPublicationResponse
	{
		return $this->historyService->recordPublication(
			new RecordPublicationRequest(
				templateId: $templateId,
				userId: $userId,
				publicationType: TemplatePublicationType::Common,
				templateFields: $fields,
				attribution: $attribution,
				baseState: $baseState,
				endsPilot: $endsPilot,
			),
		);
	}

	/**
	 * A restored version brings back the start mode and the journaling it was published with. The editor
	 * shows neither of them and sends the live ones, so the publication of the restored draft takes them
	 * from the draft.
	 */
	private function applyRestoredTemplateLevelFields(int $templateId, int $draftId, array $fields): array
	{
		if ($templateId <= 0 || $draftId <= 0)
		{
			return $fields;
		}

		$draft = WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId);
		if (
			$draft === null
			|| (int)$draft['ID'] !== $draftId
			|| !WorkflowTemplateDraftTable::hasRestoredMetadata($draft)
			|| !is_array($draft['TEMPLATE_DATA'] ?? null)
		)
		{
			return $fields;
		}

		return array_intersect_key($draft['TEMPLATE_DATA'], array_flip(['AUTO_EXECUTE', 'TRACK_ON'])) + $fields;
	}

	private function handleTrackOnOption(int $templateId, array $fields): void
	{
		if (isset($fields['TRACK_ON']))
		{
			(new TemplateTrackingService())->applyTrackOnField($templateId, $fields['TRACK_ON']);
		}
	}

	public function importTemplate(
		WorkflowTemplateRequest\ImportTemplateRequest $request,
	): WorkflowTemplateResponse\ImportTemplateResponse
	{
		$response = new WorkflowTemplateResponse\ImportTemplateResponse();

		$documentType = $this->getDocumentType($request->parameters);
		if (is_null($documentType))
		{
			$errorMsg = ErrorMessage::INVALID_PARAM_ARG->getError([
				'#PARAM#' => 'DOCUMENT_TYPE',
				'#VALUE#' => $documentType,
			]);
			$response->addError($errorMsg);

			return $response;
		}

		if ($request->checkAccess && $this->templatePersistAccessService->isSystemNodesTemplate($request->id))
		{
			$response->addError(ErrorMessage::IMPORT_ACCESS_DENIED->getCodedError());

			return $response;
		}

		if ($request->checkAccess && !$this->canTransfer($request->id, $documentType, $request->user->getId()))
		{
			$response->addError(
				ErrorMessage::IMPORT_ACCESS_DENIED->getError(),
			);

			return $response;
		}

		$newTemplateId = 0;
		$file = $request->file;
		if (is_uploaded_file($file['tmp_name']))
		{
			$data = (new \Bitrix\Main\IO\File($file['tmp_name']))->getContents();

			try
			{
				$newTemplateId = \CBPWorkflowTemplateLoader::ImportTemplate(
					$request->id,
					$documentType,
					$request->autostart,
					$request->name,
					$request->description,
					$data,
				);
			}
			catch (\Throwable $exception)
			{
				$response->addError(new Error(preg_replace("#[\r\n]+#", " ", $exception->getMessage())));
			}
		}

		if ($newTemplateId <= 0)
		{
			$response->addError(new Error(Loc::getMessage('BIZPROC_LIB_API_WORKFLOW_TEMPLATE_SERVICE_IMPORT_ERROR')));
		}

		$response->setTemplateId($newTemplateId);

		return $response;
	}

	private function getDocumentType(array $parameters): ?array
	{
		if (!isset($parameters['MODULE_ID'], $parameters['ENTITY'], $parameters['DOCUMENT_TYPE']))
		{
			return null;
		}

		return [
			$parameters['MODULE_ID'],
			$parameters['ENTITY'],
			$parameters['DOCUMENT_TYPE'],
		];
	}

	public function exportTemplate(
		WorkflowTemplateRequest\ExportTemplateRequest $request)
	: WorkflowTemplateResponse\ExportTemplateResponse
	{
		$response = new WorkflowTemplateResponse\ExportTemplateResponse();

		$documentType = $this->getDocumentType($request->parameters);
		if (is_null($documentType))
		{
			$errorMsg = ErrorMessage::INVALID_PARAM_ARG->getError([
				'#PARAM#' => 'DOCUMENT_TYPE',
				'#VALUE#' => $documentType,
			]);
			$response->addError($errorMsg);

			return $response;
		}

		if ($request->checkAccess && !$this->canTransfer($request->id, $documentType, $request->user->getId()))
		{
			$response->addError(
				ErrorMessage::EXPORT_ACCESS_DENIED->getError(),
			);

			return $response;
		}

		// a template without a common version exports as a file with an empty scheme and confirms that the
		// template is there, so it is refused by the branch of a template that does not exist - with a
		// pilot of its own and without one alike
		$bp = $this->hasCommonVersion($request->id)
			? \CBPWorkflowTemplateLoader::ExportTemplate($request->id)
			: false
		;

		if (!$bp)
		{
			$response->addError(new Error('Not found', 404));

			return $response;
		}

		$response->setTemplateData((string)$bp);

		return $response;
	}

	public function saveTemplateDraft(
		WorkflowTemplateRequest\SaveTemplateDraftRequest $request,
	): WorkflowTemplateResponse\SaveTemplateDraftResponse
	{
		$result = (new \Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockWriteService())
			->withinLockedTemplate($request->templateId, fn(): WorkflowTemplateResponse\SaveTemplateDraftResponse =>
				$this->saveTemplateDraftInternal($request));
		if ($result instanceof WorkflowTemplateResponse\SaveTemplateDraftResponse)
		{
			return $result;
		}

		return (new WorkflowTemplateResponse\SaveTemplateDraftResponse())->addErrors($result->getErrors());
	}

	private function saveTemplateDraftInternal(
		WorkflowTemplateRequest\SaveTemplateDraftRequest $request,
	): WorkflowTemplateResponse\SaveTemplateDraftResponse
	{
		$response = new WorkflowTemplateResponse\SaveTemplateDraftResponse();
		$saveStartedAt = microtime(true);

		if ($request->checkAccess)
		{
			$documentType = $this->getDocumentType($request->parameters);
			if (is_null($documentType))
			{
				$errorMsg = ErrorMessage::INVALID_PARAM_ARG->getError([
					'#PARAM#' => 'DOCUMENT_TYPE',
					'#VALUE#' => $documentType,
				]);
				$response->addError($errorMsg);

				return $response;
			}

			if (!$this->canPersist($request->templateId, $documentType, $request->user->getId(), publish: false))
			{
				$response->addError(
					ErrorMessage::ACCESS_DENIED->getError(),
				);

				return $response;
			}
		}

		try
		{
			// The draft table only stores TEMPLATE_ID and never checks the parent template, so a draft
			// for a deleted template would be created/updated silently. Refuse it by existence.
			if ($request->templateId > 0 && !$this->templateExists($request->templateId))
			{
				$response->addError($this->createTemplateNotFoundError($request->templateId));

				return $response;
			}

			if ($request->useEditConflictGuard)
			{
				$latestDraft = $request->templateId > 0
					? WorkflowTemplateDraftTable::getLatestDraftByTemplateId($request->templateId)
					: null
				;

				$draftError = $this->getDraftWriteError($request, $latestDraft);
				if ($draftError !== null)
				{
					$response->addError($draftError);

					return $response;
				}
			}

			$saveRequest = new \Bitrix\Bizproc\Api\Request\WorkflowTemplateService\SaveTemplateRequest(
				$request->templateId,
				$request->parameters,
				$request->fields,
				$request->user,
				$request->checkAccess,
			);
			$template = WorkflowTemplate::createFromRequest($saveRequest);
			$templateId = $template->getTemplateId() > 0 ? $template->getTemplateId() : null;
			// A draft of a template that does not exist yet has nowhere to store the marker, so it travels
			// in the fields of the draft alone: the row is written by the publication that follows.
			$fields = $this->applyProcessDataMarker($request->templateId, $template);
			if (is_array($fields['TEMPLATE'] ?? null))
			{
				$prepared = (new \Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockWriteService())
					->prepare($request->templateId, $fields['TEMPLATE'], context: $fields);
				if (!$prepared->isSuccess())
				{
					$response->addErrors($prepared->getErrors());

					return $response;
				}
				$fields['TEMPLATE'] = $prepared->getData()['template'];
			}


			$tpl = \Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::createObject();
			$availableFields = [
				'NAME',
				'DESCRIPTION',
				'TYPE',
				'SORT',
				'AUTO_EXECUTE',
				'IS_SYSTEM',
				'TEMPLATE',
				'CONSTANTS',
				'VARIABLES',
				'PARAMETERS',
			];

			foreach ($availableFields as $field)
			{
				if (isset($fields[$field]))
				{
					$tpl->set($field, $fields[$field]);
				}
			}

			[$moduleId, $entity, $documentType] = $template->getDocumentType();
			$tpl->setModuleId($moduleId);
			$tpl->setEntity($entity);
			$tpl->setDocumentType($documentType);

			$isJournaled = $this->isJournaledTemplate($request->templateId);
			$previousDraft = (new WriteBoundary())->readDraft($request->templateId);
			$prevState = [];
			$restoredFields = [];

			$latestDraft = $templateId
				? WorkflowTemplateDraftTable::getLatestDraftByTemplateId($templateId)
				: null;

			if ($request->draftId)
			{
				$isLatestDraft = $previousDraft !== null && (int)$previousDraft['ID'] === $request->draftId;
				$boundDraft = $isLatestDraft
					? null
					: WorkflowTemplateDraftTable::getByPrimary($request->draftId)->fetchObject()
				;
				if (!$isLatestDraft && (!$boundDraft || $boundDraft->getTemplateId() !== $templateId))
				{
					$response->addError(
						$request->useEditConflictGuard
							? $this->createDraftNotFoundError($latestDraft === null ? 0 : (int)$latestDraft['ID'])
							: ErrorMessage::ACCESS_DENIED->getCodedError(),
					);

					return $response;
				}

				$draftCreated = $isLatestDraft ? $previousDraft['CREATED'] : $boundDraft->getCreated();

				if (
					$this->isDraftNewerThanSave($draftCreated, $saveStartedAt)
					|| $this->isDraftNewerThanSave($latestDraft['CREATED'] ?? null, $saveStartedAt)
				)
				{
					$response->addError(ErrorMessage::TEMPLATE_DRAFT_CONFLICT->getCodedError());

					return $response;
				}

				$draftData = $isLatestDraft ? $previousDraft['TEMPLATE_DATA'] : $boundDraft->getTemplateData();
				$boundDraftData = is_array($draftData) ? $draftData : [];
				$restoredFields = $this->keepRestoredTemplateLevelFields(
					$request->templateId,
					$isLatestDraft ? $previousDraft : $boundDraft->collectValues(),
					$boundDraftData,
					$fields,
				);

				// The journal diff starts from the template's freshest draft, which this save may not target.
				if ($isJournaled)
				{
					$prevState = (int)($latestDraft['ID'] ?? 0) === $request->draftId
						? AgentOwnedMetadata::stripFrom($boundDraftData)
						: $this->canvasBaseState->getFromDraftSnapshot($request->templateId, $previousDraft)
					;
				}

				$draftFields = [
					'MODULE_ID' => $tpl->getModuleId(),
					'ENTITY' => $tpl->getEntity(),
					'DOCUMENT_TYPE' => $tpl->getDocumentType(),
					'TEMPLATE_ID' => $templateId,
					'TEMPLATE_DATA' => self::toDraftTemplateData(
						$restoredFields + $tpl->collectValues(),
						$boundDraftData,
						$request->fieldsToClaim,
					),
					'USER_ID' => $request->user->getId(),
					'CREATED' => new \Bitrix\Main\Type\DateTime(),
				];

				if ($request->useEditConflictGuard)
				{
					$storedRevision = (int)$latestDraft['REVISION'];
					$draftFields['TEMPLATE_DATA'] = WorkflowTemplateTable::toSerializedForm(
						$draftFields['TEMPLATE_DATA'],
					);
					$draftFields['REVISION'] = $storedRevision + 1;

					$affected = WorkflowTemplateDraftTable::updateByFilter(
						[
							'=ID' => $request->draftId,
							'=TEMPLATE_ID' => $request->templateId,
							'=REVISION' => $storedRevision,
						],
						$draftFields,
					);

					if ($affected === 0)
					{
						$response->addError($this->createRevisionConflictErrorFromStorage($request->templateId));

						return $response;
					}

					$response
						->setTemplateDraftId($request->draftId)
						->setDraftRevision($storedRevision + 1)
					;
				}
				else
				{
					$result = WorkflowTemplateDraftTable::update($request->draftId, $draftFields);
					if (!$result->isSuccess())
					{
						$response->addErrors($result->getErrors());

						return $response;
					}

					$response->setTemplateDraftId((int)$result->getId());
				}
			}
			else
			{
				if ($this->isDraftNewerThanSave($latestDraft['CREATED'] ?? null, $saveStartedAt))
				{
					$response->addError(ErrorMessage::TEMPLATE_DRAFT_CONFLICT->getCodedError());

					return $response;
				}

				// Read before the write: the draft being added becomes the freshest one of the template.
				if ($isJournaled)
				{
					$prevState = $this->canvasBaseState->getFromDraftSnapshot($request->templateId, $previousDraft);
				}

				$draftFields = [
					'MODULE_ID' => $tpl->getModuleId(),
					'ENTITY' => $tpl->getEntity(),
					'DOCUMENT_TYPE' => $tpl->getDocumentType(),
					'TEMPLATE_ID' => $templateId,
					'TEMPLATE_DATA' => self::toDraftTemplateData(
						$tpl->collectValues(),
						[],
						$request->fieldsToClaim,
					),
					'USER_ID' => $request->user->getId(),
					'CREATED' => new \Bitrix\Main\Type\DateTime(),
				];
				if ($request->useEditConflictGuard)
				{
					$draftFields['REVISION'] = self::FIRST_DRAFT_REVISION;
				}

				$result = WorkflowTemplateDraftTable::add($draftFields);

				if (!$result->isSuccess())
				{
					$response->addErrors($result->getErrors());

					return $response;
				}

				$response->setTemplateDraftId((int)$result->getId());
				if ($request->useEditConflictGuard)
				{
					$response->setDraftRevision(self::FIRST_DRAFT_REVISION);
				}

				$this->reportFirstChange($templateId, $request);
			}

			if ($isJournaled)
			{
				$this->historyService->recordChange(
					new RecordChangeRequest(
						templateId: $request->templateId,
						attribution: $request->attribution,
						prevState: $prevState,
						nextState: $restoredFields + $tpl->collectValues(),
						isTemplateJournaled: true,
					),
				);
			}
		}
		catch (\Throwable $exception)
		{
			$response->addError(new Error($exception->getMessage(), $exception->getCode()));
		}

		return $response;
	}

	/**
	 * A restored draft keeps the start mode and the journaling of its version until it is published. The editor
	 * never sends the journaling and echoes the live start mode, so only a start mode other than the live one
	 * is a change of the writer.
	 */
	private function keepRestoredTemplateLevelFields(
		int $templateId,
		array $draftRow,
		array $boundDraftData,
		array $fields,
	): array
	{
		if (!WorkflowTemplateDraftTable::hasRestoredMetadata($draftRow))
		{
			return [];
		}

		$kept = array_intersect_key($boundDraftData, array_flip(['AUTO_EXECUTE', 'TRACK_ON']));
		if (isset($fields['AUTO_EXECUTE']) && (int)$fields['AUTO_EXECUTE'] !== $this->readLiveAutoExecute($templateId))
		{
			unset($kept['AUTO_EXECUTE']);
		}

		return $kept;
	}

	private function readLiveAutoExecute(int $templateId): int
	{
		$row = WorkflowTemplateTable::getByPrimary($templateId, ['select' => ['AUTO_EXECUTE']])->fetch();

		return (int)($row['AUTO_EXECUTE'] ?? 0);
	}

	/**
	 * A cycle of editing creates its draft once and the autosaves after it update that draft, so the creation is
	 * the first change of the template. A draft of a template not created yet belongs to no template to name.
	 */
	private function reportFirstChange(
		?int $templateId,
		WorkflowTemplateRequest\SaveTemplateDraftRequest $request,
	): void
	{
		if ($templateId === null)
		{
			return;
		}

		AnalyticsReporter::get()->templateChanged(
			$templateId,
			$request->attribution->requestSource->value,
			(int)$request->user->getId(),
		);
	}

	/**
	 * @param array<string, mixed> $snapshot
	 * @param array<string, mixed> $boundDraftData
	 * @param list<string> $fieldsToClaim
	 * @return array<string, mixed>
	 */
	private static function toDraftTemplateData(
		array $snapshot,
		array $boundDraftData,
		array $fieldsToClaim,
	): array
	{
		return AgentOwnedMetadata::applyTo(
			$snapshot,
			AgentOwnedMetadata::nextOwnedFields($boundDraftData, $snapshot, $fieldsToClaim),
		);
	}

	/**
	 * A draft written after this save started carries a graph this request never saw: writing over it
	 * would roll back whoever wrote it - a second tab, a version restore, a pilot publication.
	 */
	private function isDraftNewerThanSave(?\Bitrix\Main\Type\DateTime $draftCreated, float $saveStartedAt): bool
	{
		return $draftCreated !== null && $draftCreated->getTimestamp() > $saveStartedAt;
	}

	public function loadTemplateDraft(
		WorkflowTemplateRequest\LoadTemplateDraftRequest $request,
	): WorkflowTemplateResponse\LoadTemplateResponse
	{
		$response = new WorkflowTemplateResponse\LoadTemplateResponse();

		if ($request->id <= 0)
		{
			$response->addError(new Error('incorrect draft id'));

			return $response;
		}

		try
		{
			$draft = WorkflowTemplateDraftTable::getByPrimary($request->id)->fetchObject();
			if (!$draft)
			{
				$response->addError(ErrorMessage::GET_DATA_ERROR->getError());

				return $response;
			}

			$response->setData($draft->collectValues());
		}
		catch (\Throwable $exception)
		{
			$response->addError(new Error($exception->getMessage(), $exception->getCode()));
		}

		return $response;
	}

	/**
	 * The two checks that guard a draft write (ALG-02): the draft of the request must still be the draft of
	 * the template, and its stored content must be the one the writer saw.
	 *
	 * @param array<string, mixed>|null $latestDraft freshest draft of the template, null when it has none
	 */
	private function getDraftWriteError(
		WorkflowTemplateRequest\SaveTemplateDraftRequest $request,
		?array $latestDraft,
	): ?\Bitrix\Bizproc\Error
	{
		if (!$request->draftId)
		{
			// A writer with no draft of its own would create a second one beside the living draft of the
			// template, and the editor only ever reads the freshest.
			return $latestDraft === null ? null : $this->createDraftNotFoundError((int)$latestDraft['ID']);
		}

		if ($latestDraft === null || (int)$latestDraft['ID'] !== $request->draftId)
		{
			return $this->createDraftNotFoundError($latestDraft === null ? 0 : (int)$latestDraft['ID']);
		}

		$storedRevision = (int)$latestDraft['REVISION'];

		// Whether the revision applies is decided by the stored value: a zero there means there is nothing to
		// compare against. A request with no revision at all is an old client, and the revision is protection
		// from a lost write, not a boundary of access - the boundary is held by the lease.
		if ($storedRevision > 0 && $request->revision !== null && $request->revision !== $storedRevision)
		{
			return $this->createRevisionConflictError($storedRevision, (int)$latestDraft['USER_ID']);
		}

		return null;
	}

	private function createDraftNotFoundError(int $draftId): \Bitrix\Bizproc\Error
	{
		return ErrorMessage::DRAFT_NOT_FOUND->getCodedError(customData: ['draftId' => $draftId]);
	}

	private function createRevisionConflictError(int $revision, int $userId): \Bitrix\Bizproc\Error
	{
		return ErrorMessage::DRAFT_REVISION_CONFLICT->getCodedError(customData: [
			'revision' => $revision,
			'userId' => $userId,
		]);
	}

	/**
	 * The state the racing writer left behind: the row is read again exactly because the conditional write
	 * proved the values of the read before it are gone.
	 */
	private function createRevisionConflictErrorFromStorage(int $templateId): \Bitrix\Bizproc\Error
	{
		$latestDraft = WorkflowTemplateDraftTable::getLatestDraftByTemplateId($templateId);

		return $this->createRevisionConflictError(
			$latestDraft === null ? 0 : (int)$latestDraft['REVISION'],
			$latestDraft === null ? 0 : (int)$latestDraft['USER_ID'],
		);
	}

	// Existence-only delete guard: a row is "present" by primary key, independent of SYSTEM_CODE,
	// so the answer matches WorkflowTemplateRepository::exists(). Access and SYSTEM_CODE/type gating
	// for the node editor live upstream (Diagram::getTpl, canWriteTemplate, CreateWorkflow checks).
	private function templateExists(int $templateId): bool
	{
		return (new WorkflowTemplateRepository())->exists($templateId);
	}

	private function hasCommonVersion(int $templateId): bool
	{
		return $this->commonRevisionWriter->hasCommonVersion($templateId);
	}

	private function createTemplateNotFoundError(int $templateId): \Bitrix\Bizproc\Error
	{
		return ErrorMessage::TEMPLATE_NOT_FOUND->getCodedError(['#ID#' => $templateId]);
	}

	private function isCorrectSignedFileIds(mixed $value): bool
	{
		if (empty($value))
		{
			return false;
		}

		$ids = is_array($value) ? $value : [$value];
		foreach ($ids as $id)
		{
			if (!is_string($id))
			{
				return false;
			}

			$unsigned = \CBPDocument::unSignParameters($id);
			$fileId = $unsigned[0] ?? null;
			if (!is_numeric($fileId) || $fileId <= 0)
			{
				return false;
			}
		}

		return true;
	}
}
