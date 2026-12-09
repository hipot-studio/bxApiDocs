<?php

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Integration\Im\Chat;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Bizproc\UI\WorkflowChatView;
use Bitrix\Bizproc\Internal\Config\AirDesignFeature;
use Bitrix\Bizproc\Internal\Config\WorkflowObserversFeature;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Internal\Model\TaskArchive\TaskArchiveTasksTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();

if(!\Bitrix\Main\Loader::includeModule('bizproc'))
{
	return;
}

Loc::loadMessages(__FILE__);

class BizprocWorkflowInfo extends \CBitrixComponent
{
	protected $workflowId;

	/**
	 * Prepare WORKFLOW_ID parameter. For compatibility with old component
	 * @param $params
	 * @return mixed
	 */

	public function onPrepareComponentParams($params)
	{
		$params['WORKFLOW_ID'] = trim($params['WORKFLOW_ID'] ?? '');
		if (!$params['WORKFLOW_ID'] && isset($_REQUEST['WORKFLOW_ID']))
		{
			$params['WORKFLOW_ID'] = trim($_REQUEST['WORKFLOW_ID']);
		}
		if (!$params['WORKFLOW_ID'] && isset($_REQUEST['workflow_id']))
		{
			$params['WORKFLOW_ID'] = trim($_REQUEST['workflow_id']);
		}
		if (!$params['WORKFLOW_ID'])
		{
			foreach ($_REQUEST as $key => $value)
			{
				if (mb_strtolower($key) == 'workflow_id')
				{
					$params['WORKFLOW_ID'] = trim($_REQUEST[$key]);
					break;
				}
			}
		}

		$params['POPUP'] = (isset($params['POPUP']) && $params['POPUP'] == 'Y');
		$params['SET_TITLE'] = !(isset($params['SET_TITLE']) && $params['SET_TITLE'] == 'N');

		return $params;
	}

	protected function getWorkflowId()
	{
		if ($this->workflowId === null)
		{
			$this->workflowId =
				!empty($this->arParams['WORKFLOW_ID'])
				? preg_replace('#[^A-Z0-9\.]#i', '', $this->arParams['WORKFLOW_ID'])
				: ''
			;
		}

		return $this->workflowId;
	}

	protected function isAuthorizationNeeded()
	{
		global $USER;
		return !(isset($USER) && is_object($USER) && $USER->IsAuthorized());
	}

	protected function getStartedByPhoto($userId)
	{
		$iterator = \CUser::GetList('id', 'asc',
			array('ID' => $userId),
			array('FIELDS' => array('PERSONAL_PHOTO'))
		);
		$startedUser = $iterator->fetch();
		if ($startedUser)
		{
			return \CFile::ResizeImageGet(
				$startedUser['PERSONAL_PHOTO'],
				array('width' => 58, 'height' => 58),
				\BX_RESIZE_IMAGE_EXACT,
				false
			);
		}

		return null;
	}

	protected function setPageTitle($title)
	{
		global $APPLICATION;
		$APPLICATION->SetTitle($title);
	}

	public function executeComponent()
	{
		if ($this->getTemplateName() === 'page-slider')
		{
			$this->includeComponentTemplate();

			return;
		}

		if ($this->getTemplateName() === 'slider')
		{
			$useAirDesign = AirDesignFeature::isEnabled();
			$this->prepareSliderResult($useAirDesign);
			$this->fillViewData($useAirDesign);
			$this->includeComponentTemplate(empty($this->arResult['errors']) ? '' : 'error');

			return;
		}

		$id = $this->getWorkflowId();
		$this->arResult = array(
			'NeedAuth' => $this->isAuthorizationNeeded()? 'Y' : 'N',
			'FatalErrorMessage' => '',
			'ErrorMessage' => '',
		);

		if ($id)
		{
			$workflowState = \CBPStateService::getWorkflowState($id);
			if (!$workflowState)
			{
				$this->arResult['FatalErrorMessage'] = Loc::getMessage('BPWFI_WORKFLOW_NOT_FOUND');
			}
			else
			{
				$this->arResult['WorkflowState'] = $workflowState;
				$this->arResult['WorkflowTrack'] = \CBPTrackingService::DumpWorkflow($id);

				if ($workflowState['STARTED_BY'] && $photo = $this->getStartedByPhoto($workflowState['STARTED_BY']))
				{
					$this->arResult['startedByPhotoSrc'] = $photo['src'];
				}

				$runtime = CBPRuntime::GetRuntime();
				$runtime->StartRuntime();

				/**
				 * @var CBPDocumentService $documentService
				 */
				$documentService = $runtime->GetService('DocumentService');

				try
				{
					$this->arResult['DOCUMENT_NAME'] =  $documentService->getDocumentName($workflowState['DOCUMENT_ID']);
					$this->arResult['DOCUMENT_ICON'] =  $documentService->getDocumentIcon($workflowState['DOCUMENT_ID']);
				}
				catch (Main\ArgumentException $e)
				{
					$this->arResult['FatalErrorMessage'] = $e->getMessage();
				}

			}
		}
		else
		{
			$this->arResult['FatalErrorMessage'] = Loc::getMessage('BPWFI_WORKFLOW_NOT_FOUND');
		}

		$this->includeComponentTemplate();

		if ($this->arParams['SET_TITLE'])
		{
			$this->setPageTitle(Loc::getMessage('BPWFI_PAGE_TITLE'));
		}
	}

	private function prepareSliderResult(?bool $useAirDesign = null): void
	{
		$useAirDesign ??= AirDesignFeature::isEnabled();
		$this->arResult['pageTitle'] = $this->arParams['SET_TITLE'] ? Loc::getMessage('BPWFI_PAGE_TITLE') : '';

		$workflowId = $this->getWorkflowId();
		if (!$workflowId)
		{
			$workflowId = $this->getWorkflowIdFromTask();
		}

		if (!$workflowId)
		{
			$this->arResult['errors'] = [Loc::getMessage('BPWFI_WORKFLOW_NOT_FOUND')];

			return;
		}

		$currentUserId = $this->getCurrentUserId();
		$isAdmin = (new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser))->isAdmin();

		$userId = $this->getUserId() ?: $currentUserId;

		if (!$isAdmin)
		{
			$accessService = new WorkflowAccessService();
			$accessRequest = new CanViewTimelineRequest(workflowId: $workflowId, userId: $userId);
			$accessResponse = $accessService->canViewTimeline($accessRequest);

			if (!$accessResponse->isSuccess())
			{
				$this->arResult['errors'] = $accessResponse->getErrorMessages();

				return;
			}

			if ($currentUserId !== $userId && !CBPHelper::checkUserSubordination($currentUserId, $userId))
			{
				$this->arResult['errors'] = [$accessService::getViewAccessDeniedError()->getMessage()];

				return;
			}
		}

		$workflowState = WorkflowStateTable::getById($workflowId)->fetchObject();
		if (!$workflowState)
		{
			$this->arResult['errors'] = [Loc::getMessage('BPWFI_WORKFLOW_NOT_FOUND')];

			return;
		}

		$workflowView = new \Bitrix\Bizproc\UI\WorkflowUserDetailView($workflowState, $userId);
		$workflowView->setTaskId($this->getTaskId());

		$fastClose = true;
		$task = $workflowView->getTaskById($this->getTaskId());
		if ($task && $task['activityName'] && (int)$task['status'] === CBPTaskStatus::Running)
		{
			if (count($workflowView->getTasks()) > 1)
			{
				$fastClose = false;
			}
			else
			{
				$fastClose = CBPTaskService::isLastTaskForUserByActivity(
					$task['activityName'],
					$userId,
					$workflowState->getWorkflowTemplateId(),
					$task['activity']
				);
			}
		}

		if ($useAirDesign && WorkflowObserversFeature::isEnabled())
		{
			$workflowView->withObservers($currentUserId);
		}

		$this->arResult['workflow'] = $workflowView->toArray();
		if (isset($this->arResult['workflow']['observers']))
		{
			$this->arResult['viewedUserId'] = $userId;
		}

		$documentType = $this->getDocumentType($workflowState->getComplexDocumentId());
		if (!$documentType && isset($this->arResult['workflow']['task']['controls']['fields']))
		{
			$this->arResult['errors'] = [Loc::getMessage('BPWFI_DOCUMENT_NOT_FOUND')];

			return;
		}

		$this->arResult['documentType'] = $documentType;

		// Asked once per card: while it is off the discussion stays where it was, so nothing of the chat is
		// built here - neither its identifier nor its dialog - and no chat gets created by opening the card.
		$this->arResult['isWorkflowChatEnabled'] = WorkflowChatFeature::isAvailable();
		if ($this->arResult['isWorkflowChatEnabled'])
		{
			// The discussion is mounted in the browser of the one looking at the card, so it is that user the
			// chat and its numbers are answered about - even when the card itself is built for a subordinate.
			//
			// The card opens by a wider rule than the discussion does: reading the timeline of the process is
			// enough for it, and for the documents of crm that comes down to the plain right to read the
			// entity. Whoever the discussion refuses receives its payload empty - the chat would not open for
			// them anyway, and where it is held, whether the process carries accumulated comments and how
			// much was written are as much a part of the discussion as the messages themselves.
			$chatView = Chat::hasAccess($workflowId, $currentUserId)
				? new WorkflowChatView($workflowId, $currentUserId)
				: WorkflowChatView::hidden()
			;
			$this->arResult['workflowChat'] = $chatView->toArray();
		}

		$this->arResult['isMyTask'] = $currentUserId === $userId;
		$this->arResult['isAdmin'] = $isAdmin;
		$this->arResult['fastClose'] = $fastClose;
	}

	/**
	 * Both pages of the template, the card and the error, are drawn in the view the gate answers.
	 */
	private function fillViewData(?bool $useAirDesign = null): void
	{
		$useAirDesign ??= AirDesignFeature::isEnabled();
		$this->arResult['viewData']['useAirDesign'] = $useAirDesign;
	}

	private function getCurrentUserId()
	{
		return (int)(\Bitrix\Main\Engine\CurrentUser::get()->getId());
	}

	private function getUserId(): int
	{
		return (int)($this->arParams['USER_ID'] ?? 0);
	}

	private function getTaskId(): int
	{
		return (int)($this->arParams['TASK_ID'] ?? 0);
	}

	private function getWorkflowIdFromTask(): ?string
	{
		$taskId = $this->getTaskId();

		$row =
			TaskTable::query()
				->where('ID', $taskId)
				->setSelect(['WORKFLOW_ID'])
				->fetch()
		;

		if ($row && $row['WORKFLOW_ID'])
		{
			return $row['WORKFLOW_ID'];
		}

		$row =
			TaskArchiveTasksTable::query()
				->where('TASK_ID', $taskId)
				->setSelect(['WORKFLOW_ID' => 'ARCHIVE.WORKFLOW_ID'])
				->fetch()
		;

		return $row['WORKFLOW_ID'] ?? null;
	}

	private function getDocumentType(array $documentId): ?array
	{
		$documentService = \CBPRuntime::getRuntime()->getDocumentService();
		try
		{
			return $documentService->getDocumentType($documentId);
		}
		catch (\Exception $exception)
		{}

		return null;
	}
}
