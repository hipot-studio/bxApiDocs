<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Api\Request\WorkflowTemplateService\PrepareStartParametersRequest;
use Bitrix\Bizproc\Api\Request\WorkflowStateService\GetAverageWorkflowDurationRequest;
use Bitrix\Bizproc\Api\Service\WorkflowTemplateService;
use Bitrix\Bizproc\Api\Service\WorkflowStateService;
use Bitrix\Bizproc\Internal\Service\Document\DocumentsResolver;
use Bitrix\Bizproc\Internal\Service\Pilot\StartFormParameters;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartAccessService;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ManualStartTemplateAvailabilityService;
use Bitrix\Bizproc\Public\Provider\PilotVisibilityProvider;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\ManualStartNodeProvider;
use Bitrix\Bizproc\Public\Service\Workflow\StarterService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Dto\DocumentDto;
use Bitrix\Bizproc\Starter\Dto\EventDto;
use Bitrix\Bizproc\Starter\Enum\Face;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Bizproc\Starter\Template\Start\CollectRequest;
use Bitrix\Bizproc\Starter\Template\Start\CollectorService;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;

class BizprocWorkflowStart extends \CBitrixComponent
{
	private const ERROR_CODE_EMPTY_MODULE_ID = 'empty_module_id';
	private const ERROR_CODE_EMPTY_ENTITY = 'empty_entity';
	private const ERROR_CODE_EMPTY_DOCUMENT_TYPE = 'empty_document_type';
	private const ERROR_CODE_EMPTY_DOCUMENT_ID = 'empty_document_id';
	private const ERROR_CODE_ACCESS_DENIED = 'access_denied';
	private const ERROR_CODE_REQUIRED_CONSTANTS = 'required_constants';
	private const ERROR_CODE_EMPTY_AUTOSTART_PARAMETERS = 'empty_autostart_parameters';
	private const ERROR_CODE_TEMPLATE_NOT_FOUND = 'template_not_found';
	private const ERROR_CODE_EDIT_CONSTANTS_ACCESS_DENIED = 'edit_constants_access_denied';
	private const ERROR_CODE_START_WORKFLOW = 'StartWorkflowError';
	private const ERROR_CODE_CHECK_WORKFLOW_PARAMETERS = 'CheckWorkflowParameters';

	private ?ManualStartAccessService $manualStartAccess = null;
	private ?ManualStartTemplateAvailabilityService $manualStartAvailability = null;
	private ?array $documentStates = null;
	private ?string $startAllowedDocumentKey = null;
	private ?ManualStartNodeProvider $manualStartNodeProvider = null;
	private ?bool $isDocumentlessStart = null;

	public function onPrepareComponentParams($arParams)
	{
		$request = Main\Application::getInstance()->getContext()->getRequest();

		$arParams['MODULE_ID'] = trim(
			empty($arParams['MODULE_ID']) ? ($request->get('module_id') ?? '') : $arParams['MODULE_ID']
		);
		$arParams['ENTITY'] = trim(empty($arParams['ENTITY']) ? ($request->get('entity') ?? '') : $arParams['ENTITY']);
		$arParams['DOCUMENT_TYPE'] = trim(
			empty($arParams['DOCUMENT_TYPE']) ? ($request->get('document_type') ?? '') : $arParams['DOCUMENT_TYPE']
		);
		$arParams['DOCUMENT_ID'] = trim(
			empty($arParams['DOCUMENT_ID']) ? ($request->get('document_id') ?? '') : $arParams['DOCUMENT_ID']
		);
		$arParams['CATEGORY_ID'] = $arParams['CATEGORY_ID'] ?? null;
		$arParams['TEMPLATE_ID'] =
			isset($arParams['TEMPLATE_ID'])
				? (int)$arParams['TEMPLATE_ID']
				: (int)($request->get('workflow_template_id') ?? 0)
		;
		$arParams['AUTO_EXECUTE_TYPE'] =
			isset($arParams['AUTO_EXECUTE_TYPE'])
				? (int)$arParams['AUTO_EXECUTE_TYPE']
				: null
		;
		$arParams['DOCUMENTS'] =
			is_array($arParams['DOCUMENTS'] ?? null)
				? $arParams['DOCUMENTS']
				: $request->get('documents')
		;
		if (!is_array($arParams['DOCUMENTS']))
		{
			$arParams['DOCUMENTS'] = [];
		}

		$arParams['SIGNED_DOCUMENTS'] =
			is_array($arParams['SIGNED_DOCUMENTS'] ?? null)
				? $arParams['SIGNED_DOCUMENTS']
				: ($arParams['signedDocuments'] ?? $request->get('signedDocuments'))
		;
		if (!is_array($arParams['SIGNED_DOCUMENTS']))
		{
			$arParams['SIGNED_DOCUMENTS'] = [];
		}

		$arParams['ACTION'] = $arParams['ACTION'] ?? null;

		$arParams['SET_TITLE'] = (($arParams['SET_TITLE'] ?? 'Y') === 'N' ? 'N' : 'Y');

		if (Main\Loader::includeModule('bizproc'))
		{
			$arParams['DOCUMENTS'] = ($arParams['DOCUMENTS'] !== [])
				? $this->normalizeDocuments($arParams['DOCUMENTS'])
				: $this->normalizeSignedDocuments($arParams['SIGNED_DOCUMENTS'])
			;

			if (is_string($arParams['SIGNED_DOCUMENT_TYPE'] ?? null) && $arParams['SIGNED_DOCUMENT_TYPE'])
			{
				$unsignedDocumentType = CBPDocument::unSignDocumentType(
					htmlspecialcharsback($arParams['SIGNED_DOCUMENT_TYPE'])
				);

				$arParams['MODULE_ID'] = $unsignedDocumentType ? $unsignedDocumentType[0] : '';
				$arParams['ENTITY'] = $unsignedDocumentType ? $unsignedDocumentType[1] : '';
				$arParams['DOCUMENT_TYPE'] = $unsignedDocumentType ? $unsignedDocumentType[2] : '';
			}

			if (is_string($arParams['SIGNED_DOCUMENT_ID'] ?? null) && $arParams['SIGNED_DOCUMENT_ID'])
			{
				$unsignedDocumentId = CBPDocument::unSignDocumentType(
					htmlspecialcharsback($arParams['SIGNED_DOCUMENT_ID'])
				);

				$arParams['DOCUMENT_ID'] = $unsignedDocumentId ? $unsignedDocumentId[2] : '';
			}

			$this->applyFirstDocumentToParams($arParams);
		}

		return $arParams;
	}

	public function executeComponent(): bool
	{
		$request = Main\Application::getInstance()->getContext()->getRequest();

		if (!Main\Loader::includeModule('bizproc'))
		{
			return false;
		}

		if ($this->getTemplateName() === 'slider')
		{
			$this->prepareSliderResult();

			if (isset($this->arResult['errors']))
			{
				$this->includeComponentTemplate('error');

				return false;
			}

			if ($this->arParams['SET_TITLE'] === 'Y')
			{
				// the slider takes its accessible name from the page title. All three modes of the
				// template share one title on purpose: each mode renders its own heading inside
				$GLOBALS['APPLICATION']->SetTitle(Loc::getMessage('BPABS_TITLE'));
			}

			if ($this->isSingleStart())
			{
				if ($this->arResult['isConstantsTuned'] && !$this->arResult['hasParameters'])
				{
					$result = $this->startWorkflow(
						$this->arResult['template']['ID'],
						$this->getComplexDocumentType(),
						$this->getComplexDocumentId(),
					);

					$this->arResult['errors'] = $this->prepareErrorsForJs($result['errors']);
					$this->arResult['workflowId'] = $result['workflowId'];
				}

				$this->includeComponentTemplate('single_start');
			}
			else if($this->isConstantAction())
			{
				$this->includeComponentTemplate('edit_constants');
			}
			else
			{
				$this->includeComponentTemplate($this->isAutostart() ? 'autostart' : '');
			}

			return true;
		}

		$errors = $this->checkParams();
		if ($errors)
		{
			return $this->showErrorMessages($errors);
		}

		$this->arResult['DOCUMENT_ID'] = $this->arParams['DOCUMENT_ID'];
		$this->arResult['DOCUMENT_TYPE'] = $this->arParams['DOCUMENT_TYPE'];
		$this->arResult['back_url'] = trim((string)($request->get('back_url') ?? ''));

		if ($this->isAutostart())
		{
			$this->autoStartParametersAction((int)$this->arParams['AUTO_EXECUTE_TYPE']);

			return true;
		}

		$complexDocumentType = $this->getComplexDocumentType();
		$complexDocumentId = $this->getComplexDocumentId();

		$this->arParams['DOCUMENT_TYPE'] = $complexDocumentType;
		$this->arParams['DOCUMENT_ID'] = $complexDocumentId;
		$this->arParams['USER_GROUPS'] = $this->getUserGroupArray($complexDocumentType, $complexDocumentId);

		if ($this->arParams['SET_TITLE'] === 'Y')
		{
			$GLOBALS['APPLICATION']->SetTitle(Loc::getMessage('BPABS_TITLE'));
		}

		if (!$this->canUserReachStartsOfDocument($complexDocumentType, $complexDocumentId))
		{
			return $this->showErrorMessages([$this->getErrorByCode(self::ERROR_CODE_ACCESS_DENIED)]);
		}

		if (!empty($request->get('cancel')) && !empty($this->arResult['back_url']))
		{
			LocalRedirect(str_replace('#WF#', '', $this->arResult['back_url']));
		}

		$this->arResult['SHOW_MODE'] = 'SelectWorkflow';
		$this->arResult['TEMPLATES'] = $this->getTemplatesForStart($complexDocumentType, $complexDocumentId);
		$this->arResult['PARAMETERS_VALUES'] = [];
		$this->arResult['ERROR_MESSAGE'] = '';

		$runtime = CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$this->arResult['DocumentService'] = $runtime->GetService('DocumentService');

		$templateId = $this->arParams['TEMPLATE_ID'];
		if (
			$this->isSingleStart()
			&& empty($request->get('CancelStartParamWorkflow'))
			&& array_key_exists($templateId, $this->arResult['TEMPLATES'])
		)
		{
			$this->startParametersAction($templateId, $complexDocumentType, $complexDocumentId);

			return true;
		}

		$this->IncludeComponentTemplate();

		return true;
	}

	private function prepareSliderResult(): void
	{
		$errors = $this->checkParams();
		if ($errors)
		{
			$this->arResult = ['errors' => $errors];

			return;
		}

		if ($this->isSingleStart())
		{
			$complexDocumentType = $this->getComplexDocumentType();
			$complexDocumentId = $this->getComplexDocumentId();
			$isDocumentlessStart = $this->isDocumentlessStart();

			if (
				!$isDocumentlessStart
				&& !$this->canUserReachStartsOfDocument($complexDocumentType, $complexDocumentId)
			)
			{
				$this->arResult = ['errors' => [$this->getErrorByCode(self::ERROR_CODE_ACCESS_DENIED)]];

				return;
			}

			$templateId = (int)$this->arParams['TEMPLATE_ID'];
			$triggerType = $this->arParams['TRIGGER_TYPE'] ?? null;

			$template =
				$isDocumentlessStart
					? $this->getTemplateById($templateId, $complexDocumentType, $triggerType)
					: $this->getTemplateToStart($templateId, $complexDocumentType, $complexDocumentId, $triggerType)
			;
			if (!$template)
			{
				$this->arResult = ['errors' => [$this->getErrorByCode(self::ERROR_CODE_TEMPLATE_NOT_FOUND)]];

				return;
			}

			$workflowStateService = new WorkflowStateService();
			$averageDuration = $workflowStateService->getAverageWorkflowDuration(
				new GetAverageWorkflowDurationRequest($templateId)
			);

			$isConstantsTuned = CBPWorkflowTemplateLoader::isConstantsTuned($templateId);
			if (!$isConstantsTuned && !$this->canUserCreateWorkflowOnDocumentType($complexDocumentType))
			{
				unset($template['CONSTANTS']);
			}

			$this->arResult = [
				'template' => $template,
				'isConstantsTuned' => $isConstantsTuned,
				'hasParameters' =>  is_array($template['PARAMETERS'] ?? null) && $template['PARAMETERS'],
				'duration' => $averageDuration->isSuccess() ? $averageDuration->getRoundedAverageDuration() : null,
				'documentType' => $complexDocumentType,
				'signedDocumentType' => CBPDocument::signDocumentType($complexDocumentType),
				'signedDocumentId' => $isDocumentlessStart ? '' : CBPDocument::signDocumentType($complexDocumentId),
				'triggerType' => $triggerType,
			];

			return;
		}

		if ($this->isAutostart())
		{
			$autostartData = $this->prepareAutostartData((int)$this->arParams['AUTO_EXECUTE_TYPE']);
			if (isset($autostartData['errorCode']))
			{
				$this->arResult = ['errors' => [$this->getErrorByCode($autostartData['errorCode'])]];

				return;
			}

			$this->arResult = [
				'templates' => $autostartData['templates'],
				'documents' => $autostartData['documents'],
				'autoExecuteType' => (int)$this->arParams['AUTO_EXECUTE_TYPE'],
			];

			return;
		}

		if ($this->isConstantAction())
		{
			$complexDocumentType = $this->getComplexDocumentType();

			if (!$this->canUserCreateWorkflowOnDocumentType($complexDocumentType))
			{
				$this->arResult = ['errors' => [$this->getErrorByCode(self::ERROR_CODE_EDIT_CONSTANTS_ACCESS_DENIED)]];

				return;
			}

			$templateId = (int)$this->arParams['TEMPLATE_ID'];
			$triggerType = $this->arParams['TRIGGER_TYPE'] ?? null;

			$template = $this->getTemplateById($templateId, $complexDocumentType, $triggerType);
			if (!$template)
			{
				$this->arResult = ['errors' => [$this->getErrorByCode(self::ERROR_CODE_TEMPLATE_NOT_FOUND)]];

				return;
			}

			// a template without constants is refused the same way a template that is not there is: the two
			// answers of the slider used to differ, and a difference of the codes tells about a template
			// whatever the reason a template is not shown by
			if (empty($template['CONSTANTS']))
			{
				$this->arResult = ['errors' => [$this->getErrorByCode(self::ERROR_CODE_TEMPLATE_NOT_FOUND)]];

				return;
			}

			$this->arResult = [
				'template' => $template,
				'documentType' => $complexDocumentType,
				'signedDocumentType' => CBPDocument::signDocumentType($complexDocumentType),
			];

			return;
		}

		$this->arResult = ['errors' => [$this->getErrorByCode(self::ERROR_CODE_ACCESS_DENIED)]];
	}

	private function getTemplateToStart(
		int $templateId,
		array $complexDocumentType,
		array $complexDocumentId,
		?string $triggerType = null,
	): ?array
	{
		if (!$this->canStartTemplateOnDocument($templateId, $complexDocumentType, $complexDocumentId))
		{
			return null;
		}

		return $this->getTemplateById($templateId, $complexDocumentType, $triggerType);
	}

	/**
	 * The identifier comes from the link the slider is opened by, so the templates a pilot acts on are asked
	 * about here one by one: the narrowing of the lists is not on this path at all. The question is asked
	 * before the row is read, so a template the employee may not see leaves by the branch of a template that
	 * does not exist.
	 */
	private function getTemplateById(int $templateId, array $complexDocumentType, ?string $triggerType = null): ?array
	{
		if (!(new PilotVisibilityProvider())->isVisible($this->getCurrentUserId(), $templateId))
		{
			return null;
		}

		$filter = [
			'ID' => $templateId,
			'ACTIVE' => 'Y',
			'IS_SYSTEM' => 'N',
			'<AUTO_EXECUTE' => CBPDocumentEventType::Automation,
		];

		if ($triggerType && !$this->isManualStartTriggerOf($templateId, $complexDocumentType, $triggerType))
		{
			return null;
		}
		if (!$triggerType)
		{
			$filter['DOCUMENT_TYPE'] = $complexDocumentType;
		}

		$template = CBPWorkflowTemplateLoader::getList(
			[],
			$filter,
			false,
			false,
			['ID', 'NAME', 'DESCRIPTION', 'PARAMETERS', 'CONSTANTS'],
		)->fetch();

		if (!is_array($template))
		{
			return null;
		}

		$template['PARAMETERS'] = $this->getStartFormParameters($templateId, $template['PARAMETERS'] ?? []);

		return $template;
	}

	private function isManualStartTriggerOf(int $templateId, array $complexDocumentType, string $triggerType): bool
	{
		$this->manualStartAvailability ??= new ManualStartTemplateAvailabilityService(
			$this->getCurrentUserId(), $this->getManualStartSurface()->value,
		);

		$documentId = $this->getComplexDocumentIdOrNull();
		$categoryId = $documentId === null ? null
			: CBPRuntime::getRuntime()->getDocumentService()->getDocumentCategoryId($documentId);

		return $this->manualStartAvailability->isManualStartTriggerOf(
			$templateId, $complexDocumentType, $triggerType,
			$this->getCurrentUserId(), $this->getManualStartSurface()->value,
			$categoryId === null ? null : (string)$categoryId,
		);
	}

	private function startParametersAction(int $templateId, array $complexDocumentType, array $complexDocumentId): void
	{
		$errors = [];

		$this->arResult['TEMPLATES'][$templateId]['PARAMETERS'] = $this->getStartFormParameters(
			$templateId,
			$this->arResult['TEMPLATES'][$templateId]['PARAMETERS'] ?? [],
		);

		$template = $this->arResult['TEMPLATES'][$templateId];
		$hasParameters = is_array($template['PARAMETERS']) && $template['PARAMETERS'];
		$canStartWorkflow = !$hasParameters;

		$parameters = [];
		if (!$hasParameters)
		{
			['errors' => $errors, 'parameters' => $parameters] =
				$this->prepareStartParametersFromRequest($templateId, $complexDocumentType)
			;
			$canStartWorkflow = !$errors;
		}

		if ($hasParameters && $this->isDoStartParamWorkflowAction())
		{
			['errors' => $errors, 'parameters' => $parameters] =
				$this->prepareStartParametersFromRequest($templateId, $complexDocumentType)
			;
			$canStartWorkflow = !$errors;
		}

		$isConstantsTuned = CBPWorkflowTemplateLoader::isConstantsTuned($templateId);
		if (!$isConstantsTuned)
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_REQUIRED_CONSTANTS);
			$canStartWorkflow = false;
		}

		if ($canStartWorkflow)
		{
			$startResult = $this->startWorkflow($templateId, $complexDocumentType, $complexDocumentId, $parameters);
			if ($startResult['errors'])
			{
				$this->arResult['SHOW_MODE'] = 'StartWorkflowError';
				$errors = array_merge($errors, $startResult['errors']);
			}
			else
			{
				$this->arResult['SHOW_MODE'] = 'StartWorkflowSuccess';
				if (!empty($this->arResult['back_url']))
				{
					LocalRedirect(str_replace('#WF#', $startResult['workflowId'], $this->arResult['back_url']));
				}
			}
		}
		else
		{
			$this->arResult['PARAMETERS_VALUES'] = $this->restoreWorkflowStartParameters($template['PARAMETERS']);
			$this->arResult['SHOW_MODE'] = $isConstantsTuned ? 'WorkflowParameters' : 'StartWorkflowError';
		}

		if ($errors)
		{
			$this->arResult['ERROR_MESSAGE'] = $this->createErrorMessage($errors);
		}

		$this->IncludeComponentTemplate();
	}

	/**
	 * The fields of the form belong to the version that will be started for the current employee, and not
	 * to the live row the template is read by.
	 */
	private function getStartFormParameters(int $templateId, mixed $commonParameters): array
	{
		return (new StartFormParameters())->forInitiator(
			$templateId,
			$this->getCurrentUserId(),
			$this->getManualStartSurface(),
			is_array($commonParameters) ? $commonParameters : [],
		);
	}

	/**
	 * Both branches of the component start the process by hand from the same form, and the trigger branch
	 * is the manual start by a trigger button of the scheme.
	 */
	private function getManualStartSurface(): ManualStartSurface
	{
		return ($this->arParams['TRIGGER_TYPE'] ?? null)
			? ManualStartSurface::TriggerButton
			: ManualStartSurface::StartForm
		;
	}

	private function prepareStartParametersFromRequest(int $templateId, array $complexDocumentType): array
	{
		$request = \Bitrix\Main\Application::getInstance()->getContext()->getRequest();

		$response =
			(new WorkflowTemplateService())
				->prepareStartParameters(
					new PrepareStartParametersRequest(
						templateId: $templateId,
						complexDocumentType: $complexDocumentType,
						requestParameters: array_merge($request->toArray(), $request->getFileList()->toArray()),
						targetUserId: $this->getCurrentUserId(),
						eventType: CBPDocumentEventType::Manual,
						manualStartSurface: $this->getManualStartSurface(),
					),
				)
		;

		$errors = [];
		if (!$response->isSuccess())
		{
			foreach ($response->getErrors() as $error)
			{
				$errors[] = $this->createCheckWorkflowParametersError($error->jsonSerialize());
			}
		}

		return ['errors' => $errors, 'parameters' => $response->getParameters()];
	}

	private function getTemplatesForStart(array $complexDocumentType, array $complexDocumentId): array
	{
		$dbWorkflowTemplate = CBPWorkflowTemplateLoader::getList(
			['SORT' => 'ASC', 'NAME' => 'ASC'],
			array_merge(
				[
					'DOCUMENT_TYPE' => $complexDocumentType,
					'ACTIVE' => 'Y',
					'IS_SYSTEM' => 'N',
					'<AUTO_EXECUTE' => CBPDocumentEventType::Automation,
				],
				// the box page of the component is a manual start point of its own, and the template it
				// starts is taken from this very list, so the templates a pilot acts on are narrowed here
				// to the ones this employee may see
				(new PilotVisibilityProvider())->getVisibilityFilter($this->getCurrentUserId()),
			),
			false,
			false,
			['ID', 'NAME', 'DESCRIPTION', 'MODIFIED', 'USER_ID', 'PARAMETERS', 'AUTO_EXECUTE', 'TYPE']
		);

		$rows = [];
		while ($template = $dbWorkflowTemplate->GetNext())
		{
			$rows[] = $template;
		}

		$this->getManualStartAccess()->prewarm(
			$this->getCurrentUserId(),
			array_column($rows, 'TYPE', 'ID'),
			$complexDocumentType,
			$this->getManualStartContext(),
		);

		$templates = [];
		foreach ($rows as $template)
		{
			$templateId = (int)$template['ID'];
			if (
				!$this->canStartTemplateOnDocument(
					$templateId,
					$complexDocumentType,
					$complexDocumentId,
					(string)($template['TYPE'] ?? ''),
				)
			)
			{
				continue;
			}

			$templates[$template['ID']] = $template;
			$templates[$template['ID']]['URL'] = htmlspecialcharsbx(
				$GLOBALS['APPLICATION']->GetCurPageParam(
					'workflow_template_id=' . $template['ID'] . '&' . bitrix_sessid_get(),
					['workflow_template_id', 'sessid']
				)
			);
		}

		return $templates;
	}

	private function startWorkflow(
		int $templateId,
		array $complexDocumentType,
		array $complexDocumentId,
		array $workflowParameters = []
	): array
	{
		if (
			!$this->isDocumentlessStart()
			&& $this->isManualStartRefused($templateId, $complexDocumentType, $complexDocumentId)
		)
		{
			return [
				'errors' => [$this->getErrorByCode(self::ERROR_CODE_ACCESS_DENIED)],
				'workflowId' => null,
			];
		}

		$starter = $this->getStarter($templateId, $complexDocumentType, $complexDocumentId, $workflowParameters);
		$starter->setValidateParameters(false);
		$result = $starter->start();
		$errors = [];

		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				$errors[] = $this->createStartWorkflowError($error->jsonSerialize());
			}
		}

		$workflowIds = $result->getWorkflowIds();

		return ['errors' => $errors, 'workflowId' => $workflowIds[0] ?? null];
	}

	private function getStarter(
		int $templateId,
		array $complexDocumentType,
		array $complexDocumentId,
		array $workflowParameters
	): Starter
	{
		$currentUserId = $this->getCurrentUserId();
		$triggerType = $this->arParams['TRIGGER_TYPE'] ?? null;

		// the single start without parameters and the start by SHOW_MODE run the process from here,
		// bypassing the controller, so the mark of the surface travels in the context of this start
		$context = new ContextDto('bizproc', Face::WEB, manualStartSurface: $this->getManualStartSurface());

		// the values were filled in against the parameters of the version that acts for this employee, so
		// they are handed over keyed by the template: a flat set would be matched against the live row and
		// would lose the fields the pilot version of the template has of its own
		$workflowParameters = [$templateId => $workflowParameters];

		if ($triggerType)
		{
			$documents = [new DocumentDto($complexDocumentId, $complexDocumentType)];
			$triggerName = null;
			if ($this->isDocumentlessStart())
			{
				$documents = [];
				$triggerName = $this->getManualStartNodeProvider()->resolveTriggerName($currentUserId, $templateId);
			}

			return (new StarterService())->getStarterForManualEventScenario(
				templateIds: [$templateId],
				context: $context,
				events: [
					new EventDto(
						code: $triggerType,
						documents: $documents,
						eventType: CBPDocumentEventType::Manual,
						userId: $currentUserId,
						triggerName: $triggerName,
					),
				],
				userId: $currentUserId,
				parameters: $workflowParameters,
			);
		}

		return (new StarterService())->getStarterForManualDocumentScenario(
			templateIds: [$templateId],
			context: $context,
			document: new DocumentDto(
				complexDocumentId: $complexDocumentId,
				complexDocumentType: $complexDocumentType,
			),
			userId: $currentUserId,
			parameters: $workflowParameters,
		);
	}

	private function restoreWorkflowStartParameters(array $templateParameters): array
	{
		$hasParametersInRequest = $this->isDoStartParamWorkflowAction();
		$request = \Bitrix\Main\Application::getInstance()->getContext()->getRequest();

		$restored = [];
		foreach ($templateParameters as $key => $property)
		{
			$restored[$key] = $this->convertParameterValues(
				$hasParametersInRequest ? $request->get($key) : $property['Default']
			);
		}

		return $restored;
	}

	private function isDoStartParamWorkflowAction(): bool
	{
		$request = \Bitrix\Main\Application::getInstance()->getContext()->getRequest();

		return $request->isPost() && !empty($request->get('DoStartParamWorkflow'));
	}

	private function isAutostart(): bool
	{
		return $this->arParams['AUTO_EXECUTE_TYPE'] !== null;
	}

	private function isSingleStart(): bool
	{
		return $this->arParams['TEMPLATE_ID'] > 0 && $this->arParams['ACTION'] === null;
	}

	/**
	 * The single start of the slider without a document: a template started by the node of the manual start from
	 * the Automation section runs on the service document of a process. The provider of such templates is the one
	 * to decide, every other start requires a document.
	 */
	private function isDocumentlessStart(): bool
	{
		if ($this->isDocumentlessStart !== null)
		{
			return $this->isDocumentlessStart;
		}

		$complexDocumentType = $this->getComplexDocumentTypeOrNull();
		$triggerType = $this->arParams['TRIGGER_TYPE'] ?? null;

		return $this->isDocumentlessStart =
			$this->getTemplateName() === 'slider'
			&& $this->isSingleStart()
			&& empty($this->arParams['DOCUMENT_ID'])
			&& $complexDocumentType !== null
			&& $this->getManualStartNodeProvider()->isDocumentlessStartAllowed(
				$this->getCurrentUserId(),
				(int)$this->arParams['TEMPLATE_ID'],
				$complexDocumentType,
				is_string($triggerType) && $triggerType !== '' ? $triggerType : null,
			)
		;
	}

	private function getManualStartNodeProvider(): ManualStartNodeProvider
	{
		return $this->manualStartNodeProvider ??= new ManualStartNodeProvider();
	}

	private function isManualStartNodeTrigger(): bool
	{
		return ($this->arParams['TRIGGER_TYPE'] ?? null) === $this->getManualStartNodeProvider()->getTriggerType();
	}

	private function isConstantAction(): bool
	{
		return $this->arParams['TEMPLATE_ID'] > 0 &&  $this->arParams['ACTION'] === 'CHANGE_CONSTANTS';
	}

	protected function autoStartParametersAction(int $execType): bool
	{
		$autostartData = $this->prepareAutostartData($execType);
		if (isset($autostartData['errorCode']))
		{
			return $this->showErrorMessages([$this->getErrorByCode($autostartData['errorCode'])]);
		}

		$this->arResult['TEMPLATES'] = $autostartData['templates'];
		$this->arResult['DOCUMENTS'] = $autostartData['documents'];
		$this->arResult['DOCUMENT_TYPE'] = $autostartData['documents'][0]['documentType'] ?? [];
		$this->arResult['DOCUMENT_ID'] = $autostartData['documents'][0]['documentId'] ?? [];
		$this->arParams['DOCUMENT_TYPE'] = $this->arResult['DOCUMENT_TYPE'];
		$this->arParams['DOCUMENT_ID'] = $this->arResult['DOCUMENT_ID'];

		$runtime = CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$this->arResult['DocumentService'] = $runtime->GetService('DocumentService');
		$this->arResult['EXEC_TYPE'] = $execType;

		$this->IncludeComponentTemplate('autostart');

		return true;
	}

	private function prepareAutostartData(int $execType): array
	{
		$documents = $this->getAutostartDocuments();
		if (empty($documents))
		{
			return ['errorCode' => self::ERROR_CODE_ACCESS_DENIED];
		}

		$accessibleDocuments = [];
		$templatesById = [];
		foreach ($documents as $document)
		{
			$documentType = $document['documentType'];
			if (!is_array($documentType))
			{
				continue;
			}

			$documentId = is_array($document['documentId']) ? $document['documentId'] : null;
			$categoryId = $document['categoryId'];
			$documentStates = CBPWorkflowTemplateLoader::getDocumentTypeStates($documentType, $execType);
			$userGroups = $this->getUserGroupsForAutostartDocument($documentType, $documentId);

			if (!$this->canStartAutostartForDocument($documentType, $documentId, $documentStates, $userGroups))
			{
				continue;
			}

			$accessibleDocuments[] = [
				'documentType' => $documentType,
				'documentId' => $documentId,
				'categoryId' => $categoryId,
			];

			foreach ($this->collectTemplatesWithParameters($documentType, $execType, $categoryId) as $template)
			{
				$templatesById[$template['ID']] ??= $template;
			}
		}

		if (empty($accessibleDocuments))
		{
			return ['errorCode' => self::ERROR_CODE_ACCESS_DENIED];
		}

		$templates = array_values($templatesById);
		if (empty($templates))
		{
			return ['errorCode' => self::ERROR_CODE_EMPTY_AUTOSTART_PARAMETERS];
		}

		return [
			'documents' => $accessibleDocuments,
			'templates' => $templates,
		];
	}

	private function collectTemplatesWithParameters(array $documentType, int $execType, ?int $categoryId): array
	{
		$templates = [];
		$collection = (new CollectorService())->collect(
			new CollectRequest(
				complexDocumentType: $documentType,
				eventType: $execType,
				categoryId: $categoryId,
				onlyParameterized: true,
				useAutoExecuteBitmask: true,
				requireActive: true,
				excludeSystem: false,
			),
		);

		foreach ($collection->getAll() as $template)
		{
			$templates[] = [
				'ID' => $template->id,
				'NAME' => $template->name,
				'DESCRIPTION' => $template->description,
				'DOCUMENT_TYPE' => $documentType,
				'PARAMETERS' => $this->getTemplateParameters($template->parameters, $template->id),
			];
		}

		return $templates;
	}

	private function getTemplateParameters(array $templateParameters, int $templateId): array
	{
		$parameters = [];
		foreach ($templateParameters as $parameterKey => $parameter)
		{
			if ($parameterKey === 'TargetUser')
			{
				continue;
			}

			$parameter['Default'] = $this->convertParameterValues($parameter['Default']);
			$parameters["bizproc{$templateId}_{$parameterKey}"] = $parameter;
		}

		return $parameters;
	}

	private function convertParameterValues(mixed $values): mixed
	{
		if (!is_array($values))
		{
			return CBPHelper::convertParameterValues($values);
		}

		$convertedValues = [];
		foreach ($values as $key => $value)
		{
			$convertedValues[$key] = CBPHelper::convertParameterValues($value);
		}

		return $convertedValues;
	}

	private function checkParams(): array
	{
		$errors = [];

		if (empty($this->arParams['MODULE_ID']))
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_EMPTY_MODULE_ID);
		}

		if (empty($this->arParams['ENTITY']))
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_EMPTY_ENTITY);
		}

		if (empty($this->arParams['DOCUMENT_TYPE']))
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_EMPTY_DOCUMENT_TYPE);
		}

		if (
			empty($this->arParams['DOCUMENT_ID'])
			&& ($this->arParams['AUTO_EXECUTE_TYPE'] === null && $this->arParams['ACTION'] === null)
			&& !$this->isDocumentlessStart()
		)
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_EMPTY_DOCUMENT_ID);
		}

		// the node never runs on a document: a request naming one would bypass the checks of the provider
		if (!empty($this->arParams['DOCUMENT_ID']) && $this->isManualStartNodeTrigger())
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_ACCESS_DENIED);
		}

		if ($this->arParams['AUTO_EXECUTE_TYPE'] === null && !check_bitrix_sessid())
		{
			$errors[] = $this->getErrorByCode(self::ERROR_CODE_ACCESS_DENIED);
		}

		return $errors;
	}

	private function getUserGroupArray(array $complexDocumentType, array $complexDocumentId): array
	{
		$userGroups = CBPDocument::getUserGroups(
			$complexDocumentType,
			$complexDocumentId,
			$this->getCurrentUserId()
		);

		if (is_array($userGroups))
		{
			return $userGroups;
		}

		return Main\Engine\CurrentUser::get()->getUserGroups();
	}

	private function canUserStartWorkflowOnDocument(array $complexDocumentId, array $parameters = []): bool
	{
		if (empty($complexDocumentId[2]))
		{
			return false;
		}

		if (!isset($parameters['UserGroups']))
		{
			$parameters['UserGroups'] = $this->arParams['USER_GROUPS'] ?? [];
		}

		return CBPDocument::canUserOperateDocument(
			CBPCanUserOperateOperation::StartWorkflow,
			$this->getCurrentUserId(),
			$complexDocumentId,
			$parameters
		);
	}

	private function canUserReachStartsOfDocument(array $complexDocumentType, array $complexDocumentId): bool
	{
		if ($this->canUserStartWorkflowOnDocument($complexDocumentId))
		{
			$this->startAllowedDocumentKey = implode('|', $complexDocumentId);

			return true;
		}

		return $this->getManualStartAccess()->canReachManualStarts(
			$this->getCurrentUserId(),
			$complexDocumentType,
			$complexDocumentId,
			$this->getManualStartContext(),
			['UserGroups' => $this->arParams['USER_GROUPS'] ?? []],
		);
	}

	private function isManualStartRefused(int $templateId, array $complexDocumentType, array $complexDocumentId): bool
	{
		return !$this->canStartTemplateOnDocument($templateId, $complexDocumentType, $complexDocumentId);
	}

	private function canStartTemplateOnDocument(
		int $templateId,
		array $complexDocumentType,
		array $complexDocumentId,
		?string $templateType = null,
	): bool
	{
		// the trigger branch is the button of a manual start: a code that names no manual start trigger of
		// this template on this document is refused whatever the model and the right of the employee
		$triggerType = (string)($this->arParams['TRIGGER_TYPE'] ?? '');
		if ($triggerType !== '' && !$this->isManualStartTriggerOf($templateId, $complexDocumentType, $triggerType))
		{
			return false;
		}

		$manualStartAccess = $this->getManualStartAccess();
		$isPolicyApplied = $manualStartAccess->isPolicyApplied(
			$templateId,
			$complexDocumentType,
			$this->getManualStartContext(),
			$templateType,
		);

		if ($isPolicyApplied)
		{
			return $manualStartAccess->canStart(
				$this->getCurrentUserId(),
				$templateId,
				$complexDocumentType,
				$complexDocumentId,
				['WorkflowTemplateId' => $templateId],
			);
		}

		// the former check answers by the document alone, except webdav, whose answer depends on the template
		if (
			$this->startAllowedDocumentKey === implode('|', $complexDocumentId)
			&& !$this->isWebdavDocument($complexDocumentType)
		)
		{
			return true;
		}

		return $this->canUserStartWorkflowOnDocument(
			$complexDocumentId,
			[
				'WorkflowTemplateId' => $templateId,
				'DocumentStates' => $this->getDocumentStates($complexDocumentType, $complexDocumentId),
			],
		);
	}

	private function isWebdavDocument(array $complexDocumentType): bool
	{
		return mb_strtolower((string)($complexDocumentType[0] ?? '')) === 'webdav';
	}

	private function getDocumentStates(array $complexDocumentType, array $complexDocumentId): array
	{
		return $this->documentStates ??= CBPDocument::getDocumentStates($complexDocumentType, $complexDocumentId);
	}

	private function getManualStartAccess(): ManualStartAccessService
	{
		return $this->manualStartAccess ??= new ManualStartAccessService(
			new ManualStartTemplateAvailabilityService($this->getCurrentUserId(), $this->getManualStartSurface()->value),
		);
	}

	private function getManualStartContext(): ContextDto
	{
		return ContextDto::manualWebEntry('bizproc', $this->getManualStartSurface());
	}

	private function canUserStartWorkflowOnDocumentType(array $complexDocumentType, array $parameters = []): bool
	{
		if (!isset($parameters['UserGroups']))
		{
			$parameters['UserGroups'] = $this->arParams['USER_GROUPS'] ?? [];
		}

		return CBPDocument::canUserOperateDocumentType(
			CBPCanUserOperateOperation::StartWorkflow,
			$this->getCurrentUserId(),
			$complexDocumentType,
			$parameters
		);
	}

	private function canUserCreateWorkflowOnDocumentType(array $complexDocumentType): bool
	{
		return CBPDocument::canUserOperateDocumentType(
			CBPCanUserOperateOperation::CreateWorkflow,
			$this->getCurrentUserId(),
			$complexDocumentType,
		);
	}

	private function getComplexDocumentType(): array
	{
		return $this->getComplexDocumentTypeOrNull() ?? [];
	}

	private function getComplexDocumentId(): array
	{
		return $this->getComplexDocumentIdOrNull() ?? [];
	}

	private function getComplexDocumentTypeOrNull(): ?array
	{
		if (is_array($this->arParams['DOCUMENT_TYPE'] ?? null))
		{
			return $this->arParams['DOCUMENT_TYPE'];
		}

		if (
			empty($this->arParams['MODULE_ID'])
			|| empty($this->arParams['ENTITY'])
			|| empty($this->arParams['DOCUMENT_TYPE'])
		)
		{
			return null;
		}

		return [$this->arParams['MODULE_ID'], $this->arParams['ENTITY'], $this->arParams['DOCUMENT_TYPE']];
	}

	private function getComplexDocumentIdOrNull(): ?array
	{
		if (is_array($this->arParams['DOCUMENT_ID'] ?? null))
		{
			return $this->arParams['DOCUMENT_ID'];
		}

		if (
			empty($this->arParams['MODULE_ID'])
			|| empty($this->arParams['ENTITY'])
			|| empty($this->arParams['DOCUMENT_ID'])
		)
		{
			return null;
		}

		return [$this->arParams['MODULE_ID'], $this->arParams['ENTITY'], $this->arParams['DOCUMENT_ID']];
	}

	private function getAutostartDocuments(): array
	{
		$documents = $this->arParams['DOCUMENTS'] ?? [];
		if (!empty($documents))
		{
			return $documents;
		}

		$documentType = $this->getComplexDocumentTypeOrNull();
		if ($documentType === null)
		{
			return [];
		}

		return [[
			'documentType' => $documentType,
			'documentId' => $this->getComplexDocumentIdOrNull(),
			'categoryId' => is_numeric($this->arParams['CATEGORY_ID'] ?? null)
				? (int)$this->arParams['CATEGORY_ID']
				: null
			,
		]];
	}

	private function canStartAutostartForDocument(
		array $documentType,
		?array $documentId,
		array $documentStates,
		array $userGroups,
	): bool
	{
		if (
			$documentId !== null
			&& $this->canUserStartWorkflowOnDocument(
				$documentId,
				[
					'UserGroups' => $userGroups,
				],
			)
		)
		{
			return true;
		}

		return $this->canUserStartWorkflowOnDocumentType(
			$documentType,
			[
				'UserGroups' => $userGroups,
				'DocumentStates' => $documentStates,
			],
		);
	}

	private function getUserGroupsForAutostartDocument(array $documentType, ?array $documentId): array
	{
		if ($documentId !== null && !empty($documentId[2]))
		{
			return $this->getUserGroupArray($documentType, $documentId);
		}

		return Main\Engine\CurrentUser::get()->getUserGroups();
	}

	private function normalizeDocuments(mixed $documents): array
	{
		if (!is_array($documents))
		{
			return [];
		}

		return $this->normalizeResolvedDocuments(['documents' => $documents]);
	}

	private function normalizeSignedDocuments(mixed $documents): array
	{
		if (!is_array($documents))
		{
			return [];
		}

		return $this->normalizeResolvedDocuments(['signedDocuments' => $documents]);
	}

	private function normalizeResolvedDocuments(array $payload): array
	{
		$result = [];
		foreach ($this->resolveDocumentsFromPayload($payload) as $resolvedDocument)
		{
			$complexDocumentType = $resolvedDocument->complexDocumentType;
			$result[$complexDocumentType->getKey()] = [
				'documentType' => $complexDocumentType->toArray(),
				'documentId' => $resolvedDocument->complexDocumentId?->toArray(),
				'categoryId' => $resolvedDocument->categoryId,
			];
		}

		return array_values($result);
	}

	private function resolveDocumentsFromPayload(array $payload): array
	{
		$result = (new DocumentsResolver())->resolveUniqueDocumentTypesFromPayload($payload);
		if (!$result->isSuccess())
		{
			return [];
		}

		return $result->getDocuments()?->documents ?? [];
	}

	private function applyFirstDocumentToParams(array &$arParams): void
	{
		$firstDocument = $arParams['DOCUMENTS'][0] ?? null;
		if (!is_array($firstDocument))
		{
			return;
		}

		$documentType = $firstDocument['documentType'] ?? null;
		if (is_array($documentType))
		{
			$arParams['MODULE_ID'] = (string)($documentType[0] ?? '');
			$arParams['ENTITY'] = (string)($documentType[1] ?? '');
			$arParams['DOCUMENT_TYPE'] = (string)($documentType[2] ?? '');
		}

		$documentId = $firstDocument['documentId'] ?? null;
		if (is_array($documentId))
		{
			$arParams['DOCUMENT_ID'] = (string)($documentId[2] ?? '');
		}

		if (array_key_exists('categoryId', $firstDocument))
		{
			$arParams['CATEGORY_ID'] = $firstDocument['categoryId'];
		}
	}

	private function showErrorMessages(array $errors): bool
	{
		ShowError($this->createErrorMessage($errors));

		return false;
	}

	private function createErrorMessage(array $errors): string
	{
		return (new CAdminException($errors))->GetString();
	}

	private function getErrorByCode(string $code): array
	{
		$text = match ($code)
		{
			self::ERROR_CODE_EMPTY_MODULE_ID => Loc::getMessage('BPATT_NO_MODULE_ID'),
			self::ERROR_CODE_EMPTY_ENTITY => Loc::getMessage('BPABS_EMPTY_ENTITY'),
			self::ERROR_CODE_EMPTY_DOCUMENT_TYPE => Loc::getMessage('BPABS_EMPTY_DOC_TYPE'),
			self::ERROR_CODE_EMPTY_DOCUMENT_ID => Loc::getMessage('BPABS_EMPTY_DOC_ID'),
			self::ERROR_CODE_ACCESS_DENIED => Loc::getMessage('BIZPROC_CMP_WORKFLOW_START_TEMPLATE_NO_PERMISSIONS'),
			self::ERROR_CODE_REQUIRED_CONSTANTS => Loc::getMessage('BPABS_REQUIRED_CONSTANTS'),
			self::ERROR_CODE_EMPTY_AUTOSTART_PARAMETERS => Loc::getMessage('BPABS_NO_AUTOSTART_PARAMETERS'),
			self::ERROR_CODE_TEMPLATE_NOT_FOUND => Loc::getMessage('BIZPROC_CMP_WORKFLOW_START_TEMPLATE_NOT_FOUND') ?? '',
			self::ERROR_CODE_EDIT_CONSTANTS_ACCESS_DENIED => Loc::getMessage('BIZPROC_CMP_WORKFLOW_START_CONSTANTS_ACCESS_DENIED'),
			default => '',
		};

		if ($code === self::ERROR_CODE_EMPTY_AUTOSTART_PARAMETERS)
		{
			$code = self::ERROR_CODE_ACCESS_DENIED; // compatibility
		}

		return $this->createError($code, $text);
	}

	private function createStartWorkflowError(array $error): array
	{
		$message = ($error['code'] > 0 ? '[' . $error['code'] . '] ' : '') . $error['message'];

		return $this->createError(self::ERROR_CODE_START_WORKFLOW, $message);
	}

	private function createCheckWorkflowParametersError(array $error): array
	{
		return $this->createError(self::ERROR_CODE_CHECK_WORKFLOW_PARAMETERS, $error['message']);
	}

	private function createError(string $code, string $message): array
	{
		return ['id' => $code, 'text' => $message];
	}

	private function prepareErrorsForJs(array $errors): array
	{
		$preparedErrors = [];
		foreach ($errors as $error)
		{
			$preparedErrors[] = [
				'message' => $error['text'],
			];
		}

		return $preparedErrors;
	}

	private function getCurrentUserId(): int
	{
		return (int)(Main\Engine\CurrentUser::get()->getId());
	}
}
