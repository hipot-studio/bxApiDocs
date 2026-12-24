<?php
if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

class CBPDiskCopyMoveActivity
	extends CBPActivity
	implements IBPEventActivity, IBPActivityExternalEventListener, IBPConfigurableActivity
{
	private const MAX_STEP_FAILURES = 3;
	protected const AI_DESCRIPTION_CONTEXT_CONSTANT =
		'Bitrix\Bizproc\Integration\AiAssistant\ActivityAiAutoDescriber::CONTEXT_AI_DESCRIPTION';

	/** @var array<string, array<string, array>> The lists of the targets: every node of a template builds the map. */
	private static array $targetOptions = [];

	// The state of a copy waiting for a background job is kept between the wake-ups of the workflow.
	private array $pendingSourceIds = [];
	private ?int $jobId = null;
	private int $jobStepFailures = 0;
	private int $targetFolderId = 0;
	private int $operatorId = 0;
	private array $results = [];
	private int $subscriptionId = 0;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = array(
			"Title" => "",
			"EntityType" => "",
			"EntityId" => null,
			"SourceId" => '',
			"Operation" => 'copy',
			'Operator' => null,

			//return properties
			'ObjectId' => null,
			'DetailUrl' => null,
			'DownloadUrl' => null,
		);

		//return properties mapping
		$this->SetPropertiesTypes(array(
			'ObjectId' => array(
				'Type' => 'int',
				'Multiple' => true,
			),
			'DetailUrl' => array(
				'Type' => 'string',
				'Multiple' => true,
			),
			'DownloadUrl' => array(
				'Type' => 'string',
				'Multiple' => true,
			),
		));
	}

	protected function ReInitialize()
	{
		parent::ReInitialize();
		$this->ObjectId = null;
		$this->DetailUrl = null;
		$this->DownloadUrl = null;

		$this->pendingSourceIds = [];
		$this->resetJob();
		$this->targetFolderId = 0;
		$this->operatorId = 0;
		$this->results = [];
		$this->subscriptionId = 0;
	}

	private function getTargetFolder($entityType, $entityId)
	{
		if (is_array($entityId))
		{
			$entityId = current($entityId);
		}

		if ($entityType == 'folder')
		{
			return \Bitrix\Disk\Folder::loadById($entityId);
		}

		$rootActivity = $this->GetRootActivity();
		$documentId = $rootActivity->GetDocumentId();
		$moduleId = null;

		switch ($entityType)
		{
			case 'user':
				$entityType = \Bitrix\Disk\ProxyType\User::className();
				$moduleId = 'disk';
				$entityId = CBPHelper::ExtractUsers($entityId, $documentId, true);
				break;
			case 'sg':
				$entityType = \Bitrix\Disk\ProxyType\Group::className();
				$moduleId = 'disk';
				break;
			case 'common':
				$entityType = \Bitrix\Disk\ProxyType\Common::className();
				$moduleId = 'disk';
				break;
			default:
				$entityType = null;
		}

		if ($entityType)
		{
			$storage = \Bitrix\Disk\Storage::load(array_filter([
				'=MODULE_ID' => $moduleId,
				'=ENTITY_ID' => $entityId,
				'=ENTITY_TYPE' => $entityType,
			]));
			if ($storage)
				return $storage->getRootObject();
		}
		return false;
	}

	/**
	 * A link refuses to be copied (e.g. a group disk connected to the user), so the object it points to
	 * is copied under the name of the link.
	 */
	private function copyObject(
		\Bitrix\Disk\BaseObject $sourceObject,
		\Bitrix\Disk\Folder $folder,
		$operator,
	): ?\Bitrix\Disk\BaseObject
	{
		$realObject = $sourceObject->getRealObject();
		// the activity answers to the template and not to the rights of its operator
		$copiedObject = $realObject instanceof \Bitrix\Disk\Folder
			? $realObject->copyTo($folder, $operator, true, new \Bitrix\Disk\Security\FakeSecurityContext($operator))
			: $realObject?->copyTo($folder, $operator, true)
		;
		if ($copiedObject && $sourceObject->isLink())
		{
			$copiedObject->rename($sourceObject->getName(), true);
		}

		return $copiedObject;
	}

	private function getOperationErrorMessage(\Bitrix\Disk\BaseObject $sourceObject): string
	{
		$failedObject = $this->Operation == 'move' ? $sourceObject : $sourceObject->getRealObject();
		$message = (string)GetMessage('BPDCM_OPERATION_ERROR');
		$errors = array_map(
			static fn(\Bitrix\Main\Error $error): string => $error->getMessage(),
			$failedObject?->getErrors() ?? [],
		);

		return $errors ? $message . ' ' . implode(' ', $errors) : $message;
	}

	public function Execute()
	{
		if (!CModule::IncludeModule("disk"))
			return CBPActivityExecutionStatus::Closed;

		$folder = $this->getTargetFolder($this->EntityType, $this->EntityId);

		// a target in the trash takes nothing: what goes there would be hidden
		if (!$folder || $folder->isDeleted())
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TARGET_ERROR'));
			return CBPActivityExecutionStatus::Closed;
		}

		$operator = CBPHelper::ExtractUsers($this->Operator, $this->GetDocumentId(), true);
		if (!$operator)
			$operator = \Bitrix\Disk\SystemUser::SYSTEM_USER_ID;

		$this->targetFolderId = (int)$folder->getId();
		$this->operatorId = (int)$operator;
		$this->pendingSourceIds = array_values((array) $this->SourceId);
		$this->results = ['objectIds' => [], 'detailUrls' => [], 'downloadUrls' => []];

		if ($this->processSources($folder))
		{
			return CBPActivityExecutionStatus::Executing;
		}

		$this->publishResults();

		return CBPActivityExecutionStatus::Closed;
	}

	/**
	 * Wake-up of a copy waiting for its background job: one more step of the job, the next sources
	 * after the job is over.
	 *
	 * A wake-up that names a job (a message of the messenger, a wake-up of the agent of the jobs) is taken
	 * for that job alone: a late one of a job the activity waits for no more would start a second chain
	 * of wake-ups for the job it waits for now. A wake-up of a one-time agent names no job: the activity
	 * deletes the agent it waits for on every wake-up, so none of them comes late.
	 */
	public function onExternalEvent($eventParameters = [])
	{
		if ($this->executionStatus == CBPActivityExecutionStatus::Closed || $this->jobId === null)
		{
			return;
		}
		if (isset($eventParameters['jobId']) && (int)$eventParameters['jobId'] !== $this->jobId)
		{
			return;
		}

		$this->unsubscribe($this);

		if (!CModule::IncludeModule("disk"))
			return;

		$facade = $this->createTreeCopyFacade();
		$waitsForJob = false;
		try
		{
			$progress = $facade->step($this->jobId);
			$this->jobStepFailures = 0;
		}
		catch (\Throwable $exception)
		{
			$progress = null;
			// the job stays at the same cursor: the next wake-up repeats the portion
			if (++$this->jobStepFailures < self::MAX_STEP_FAILURES)
			{
				$waitsForJob = true;
			}
			else
			{
				$this->stopFailingJob($facade, $exception->getMessage());
			}
		}

		$copyTrashedWithTarget = false;
		if ($progress !== null)
		{
			if ($progress->isFinished)
			{
				$copyTrashedWithTarget = $this->completeJob($progress);
			}
			else
			{
				$waitsForJob = true;
			}
		}

		// a wait that could not be arranged has stopped the job: the activity goes on as after a finished one
		if ($waitsForJob && $this->waitForJob())
		{
			return;
		}

		$folder = \Bitrix\Disk\Folder::loadById($this->targetFolderId);
		// a target sent to the trash while the job copied takes nothing more: what goes there would be hidden
		if ($folder?->isDeleted())
		{
			$folder = null;
		}
		if ($folder && $this->processSources($folder))
		{
			return;
		}

		if (!$folder && ($this->pendingSourceIds || $copyTrashedWithTarget))
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TARGET_ERROR'));
		}

		$this->pendingSourceIds = [];
		$this->publishResults();
		$this->closeAfterTreeCopy();
	}

	public function cancel()
	{
		if ($this->jobId !== null)
		{
			$this->unsubscribe($this);
			if (CModule::IncludeModule("disk"))
			{
				$this->cancelJob();
			}
			$this->resetJob();
			$this->pendingSourceIds = [];
			$this->publishResults();
		}

		return CBPActivityExecutionStatus::Closed;
	}

	/**
	 * @return bool False when no wake-up is arranged: the scheduler refused it or failed to.
	 */
	public function subscribe(IBPActivityExternalEventListener $eventHandler)
	{
		/** @var CBPSchedulerService $schedulerService */
		$schedulerService = $this->workflow->getService('SchedulerService');
		try
		{
			if ($schedulerService->useMessengerTransport())
			{
				$schedulerService->sendResumeWorkflowMessage(
					$this->workflow->getInstanceId(),
					$this->name,
					1,
					\Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue::Delay,
					['jobId' => $this->jobId],
				);
			}
			else
			{
				$this->subscriptionId = (int)$schedulerService->subscribeOnTime(
					$this->workflow->getInstanceId(),
					$this->name,
					time() + 1,
				);
				if ($this->subscriptionId <= 0)
				{
					return false;
				}
			}
		}
		catch (\Throwable)
		{
			// a wake-up the scheduler fails to write is a refused one: the caller stops the job
			$this->subscriptionId = 0;

			return false;
		}

		$this->workflow->addEventHandler($this->name, $eventHandler);

		return true;
	}

	public function unsubscribe(IBPActivityExternalEventListener $eventHandler)
	{
		if ($this->subscriptionId > 0)
		{
			$this->workflow->getService('SchedulerService')?->unSubscribeOnTime($this->subscriptionId);
			$this->subscriptionId = 0;
		}

		$this->workflow?->removeEventHandler($this->name, $eventHandler);
	}

	protected function createTreeCopyFacade(): \Bitrix\Disk\Public\Service\TreeCopy\TreeCopyFacade
	{
		return new \Bitrix\Disk\Public\Service\TreeCopy\TreeCopyFacade();
	}

	protected function closeAfterTreeCopy(): void
	{
		$this->workflow->closeActivity($this);
	}

	/**
	 * Copies or moves the sources left in their order. A folder too big to be copied at once is given
	 * to a background job, and the sources after it wait until the job is over.
	 *
	 * @return bool Whether the activity waits for a job.
	 */
	private function processSources(\Bitrix\Disk\Folder $folder): bool
	{
		while ($this->pendingSourceIds)
		{
			$sourceId = array_shift($this->pendingSourceIds);
			$sourceObject = \Bitrix\Disk\BaseObject::loadById($sourceId);

			if (!$sourceObject)
			{
				$this->WriteToTrackingService(GetMessage('BPDCM_SOURCE_ERROR'));
				continue;
			}

			if ($this->Operation != 'move' && $this->startJobIfLarge($sourceObject, $folder))
			{
				if ($this->jobId !== null)
				{
					return true;
				}

				continue;
			}

			if ($this->Operation == 'move')
			{
				$resultObject = $sourceObject->moveTo($folder, $this->operatorId, true);
			}
			else
			{
				$resultObject = $this->copyObject($sourceObject, $folder, $this->operatorId);
			}

			if (!$resultObject)
			{
				$this->WriteToTrackingService($this->getOperationErrorMessage($sourceObject));
				continue;
			}

			$this->addResult($resultObject);
		}

		return false;
	}

	/**
	 * @return bool Whether the source is a big folder and is taken by a job, or failed to be.
	 */
	private function startJobIfLarge(\Bitrix\Disk\BaseObject $sourceObject, \Bitrix\Disk\Folder $folder): bool
	{
		$realObject = $sourceObject->getRealObject();
		if (!($realObject instanceof \Bitrix\Disk\Folder))
		{
			return false;
		}

		$facade = $this->createTreeCopyFacade();
		// a copy into the source itself stays with copyTo(), as before the jobs
		if (!$facade->needsJob($realObject, $folder))
		{
			return false;
		}

		$result = $facade->start(
			$realObject,
			$folder,
			$this->operatorId,
			true,
			$sourceObject->isLink() ? $sourceObject->getName() : null,
			(string)$this->getWorkflowInstanceId(),
			$this->name,
		);
		if (!$result->isSuccess())
		{
			$message = (string)GetMessage('BPDCM_OPERATION_ERROR');
			$errors = $result->getErrorMessages();
			$this->WriteToTrackingService($errors ? $message . ' ' . implode(' ', $errors) : $message);

			return true;
		}

		$this->jobId = (int)$result->getData()['jobId'];
		$this->jobStepFailures = 0;
		$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_STARTED'));
		$this->waitForJob();

		return true;
	}

	/**
	 * @return bool Whether a wake-up is arranged. Otherwise nobody would wake the activity up:
	 * the job is stopped and the activity goes on without it.
	 */
	private function waitForJob(): bool
	{
		if ($this->subscribe($this))
		{
			return true;
		}

		$this->cancelJob();
		$this->resetJob();

		return false;
	}

	/**
	 * The cleanup of a copy the step after the cancel has not finished goes on in the agent of the jobs.
	 *
	 * A job a failed cancel leaves running is left to the agent of the jobs, and not at once: the agent
	 * abandons a job, sending its copy to the trash, only when the workflow is not running anymore.
	 * While the workflow runs, the agent wakes the activity up instead, which waits for the job no more,
	 * so the partial copy stays in the target until the workflow ends.
	 */
	private function cancelJob(): void
	{
		$facade = $this->createTreeCopyFacade();
		$progress = null;
		try
		{
			$facade->cancel($this->jobId);
		}
		catch (\Throwable $exception)
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_CANCEL_ERROR', [
				'#ERROR#' => $exception->getMessage(),
			]));

			return;
		}
		$this->acknowledgeJob();

		try
		{
			// a step of a stopped job copies nothing: it cleans the copy up as far as it has time and tells how far
			$progress = $facade->step($this->jobId);
		}
		catch (\Throwable)
		{
		}

		$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_CANCELLED'));
		if ($progress)
		{
			$this->writeCopyFate($progress);
		}
	}

	/**
	 * Stops the job whose steps keep throwing. A cancel that throws as well leaves the job running:
	 * the agent of the jobs looks after it, as after a failed cancelJob().
	 */
	private function stopFailingJob(\Bitrix\Disk\Public\Service\TreeCopy\TreeCopyFacade $facade, string $error): void
	{
		$progress = null;
		try
		{
			$facade->cancel($this->jobId);
			$this->acknowledgeJob();
			// a step of a stopped job copies nothing and tells how far the job has got
			$progress = $facade->step($this->jobId);
		}
		catch (\Throwable)
		{
		}

		if ($progress)
		{
			$this->writeFailure($progress, $error);
		}
		else
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_FAILED_NO_PROGRESS', ['#ERROR#' => $error]));
		}

		$this->resetJob();
	}

	/**
	 * @return bool Whether the copy has gone to the trash with its target: the error of the target tells it.
	 */
	private function completeJob(\Bitrix\Disk\Public\Dto\TreeCopy\TreeCopyProgress $progress): bool
	{
		$copyRoot = $progress->isDone && $progress->copyRootId
			? \Bitrix\Disk\Folder::loadById($progress->copyRootId)
			: null
		;
		// a copy in the trash is no result: the target went there after the last portion
		if ($copyRoot?->isDeleted())
		{
			$target = \Bitrix\Disk\Folder::loadById($this->targetFolderId);
			if (!$target || $target->isDeleted())
			{
				$this->resetJob();

				return true;
			}
			$copyRoot = null;
		}

		if ($copyRoot)
		{
			$this->addResult($copyRoot);
			if ($progress->skippedCount > 0)
			{
				$this->WriteToTrackingService(
					GetMessage('BPDCM_TREE_COPY_SKIPPED', ['#COUNT#' => $this->formatCount($progress->skippedCount)])
				);
			}
		}
		elseif ($progress->isCancelled)
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_CANCELLED'));
			$this->writeCopyFate($progress);
		}
		else
		{
			$this->writeFailure($progress, (string)$progress->error);
		}

		$this->resetJob();

		return false;
	}

	/**
	 * Tells a job the activity has stopped that the activity waits for it no more: the cleanup of its copy moves
	 * TOUCHED_AT on past the save of the workflow, which the agent of the jobs would take for a result not taken.
	 *
	 * The result of a finished job is not acknowledged here: the workflow is saved after the activity, and the
	 * agent acknowledges the job once the workflow is saved after the end of the job; until then it wakes the
	 * workflow, which takes the result from the state saved before. A failed acknowledgement is left to the agent.
	 */
	private function acknowledgeJob(): void
	{
		try
		{
			$this->createTreeCopyFacade()->acknowledge($this->jobId);
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * The journal keeps the text as written, so the number is grouped by the culture of the portal right away.
	 */
	private function formatCount(int $value): string
	{
		$culture = \Bitrix\Main\Context::getCurrent()?->getCulture();
		if ($culture === null)
		{
			return (string)$value;
		}

		return number_format($value, 0, '', (string)$culture->getNumberThousandsSeparator());
	}

	private function writeFailure(\Bitrix\Disk\Public\Dto\TreeCopy\TreeCopyProgress $progress, string $error): void
	{
		if ($error === '')
		{
			$error = (string)GetMessage('BPDCM_OPERATION_ERROR');
		}

		// a job stopped while the tree was being counted has no total to tell
		if (!$progress->isProgressKnown || !$progress->isTotalKnown)
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_FAILED_NO_PROGRESS', ['#ERROR#' => $error]));
		}
		else
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_FAILED', [
				'#ERROR#' => $error,
				'#COPIED#' => $this->formatCount($progress->copiedCount),
				'#TOTAL#' => $this->formatCount($progress->totalCount),
			]));
		}
		$this->writeCopyFate($progress);
	}

	/**
	 * Tells where the partial copy of a stopped job is: in the trash, in the target when the trash refused it,
	 * or where it was moved to. A copy still being cleaned up is told to go to the trash in the background.
	 */
	private function writeCopyFate(\Bitrix\Disk\Public\Dto\TreeCopy\TreeCopyProgress $progress): void
	{
		if (!$progress->copyRootId)
		{
			return;
		}

		if (!$progress->isFinished)
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_TRASHING_IN_BACKGROUND'));

			return;
		}

		if ($progress->copyMovedOut)
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_LEFT_WHERE_MOVED'));
		}
		elseif ($progress->copyLeftInTarget)
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_LEFT_IN_TARGET'));
		}
		else
		{
			$this->WriteToTrackingService(GetMessage('BPDCM_TREE_COPY_TRASHED'));
		}
	}

	private function resetJob(): void
	{
		$this->jobId = null;
		$this->jobStepFailures = 0;
	}

	private function addResult(\Bitrix\Disk\BaseObject $object): void
	{
		$urlManager = \Bitrix\Disk\Driver::getInstance()->getUrlManager();
		$isFolder = ($object instanceof \Bitrix\Disk\Folder);

		$this->results['objectIds'][] = $object->getId();
		$this->results['detailUrls'][] = $urlManager->encodeUrn(
			$urlManager->getHostUrl()
			.($isFolder ? $urlManager->getPathFolderList($object) : $urlManager->getPathFileDetail($object))
		);
		$this->results['downloadUrls'][] = $isFolder ? '' : $urlManager->getUrlForDownloadFile($object, true);
	}

	private function publishResults(): void
	{
		$this->ObjectId = $this->results['objectIds'] ?? [];
		$this->DownloadUrl = $this->results['downloadUrls'] ?? [];
		$this->DetailUrl = $this->results['detailUrls'] ?? [];
	}

	public static function ValidateProperties($arTestProperties = array(), CBPWorkflowTemplateUser $user = null)
	{
		$arErrors = array();
		if ($user && !$user->isAdmin())
		{
			$arErrors[] = array(
				"code"      => "AccessDenied",
				"parameter" => "Admin",
				"message"   => GetMessage("BPDCM_ACCESS_DENIED")
			);
		}

		if (empty($arTestProperties['EntityType']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "EntityType", "message" => GetMessage("BPDCM_EMPTY_ENTITY_TYPE"));
		if (empty($arTestProperties['EntityId']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "EntityId", "message" => GetMessage("BPDCM_EMPTY_ENTITY_ID"));
		if (empty($arTestProperties['SourceId']))
			$arErrors[] = array("code" => "NotExist", "parameter" => "SourceId", "message" => GetMessage("BPDCM_EMPTY_SOURCE_ID"));

		return array_merge($arErrors, parent::ValidateProperties($arTestProperties, $user));
	}

	public static function GetPropertiesDialog($documentType, $activityName, $arWorkflowTemplate, $arWorkflowParameters, $arWorkflowVariables, $currentValues = null, $formName = "")
	{
		if (!CModule::IncludeModule("disk"))
			return '';

		$runtime = CBPRuntime::GetRuntime();

		$arMap = array(
			"EntityType" => "entity_type",
			"EntityId" => "entity_id",
			"SourceId" => 'source_id',
			'Operation' => 'operation',
			'Operator' => 'operator',
		);

		if (!is_array($currentValues))
		{
			$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
			foreach ($arMap as $k => $v)
			{
				$currentValues[$arMap[$k]] = isset($arCurrentActivity["Properties"][$k]) ? $arCurrentActivity["Properties"][$k] : '';
			}
		}

		if (empty($currentValues['entity_type']))
			$currentValues['entity_type'] = 'user';
		if (!empty($currentValues['entity_id_'.$currentValues['entity_type']]))
			$currentValues['entity_id'] = $currentValues['entity_id_'.$currentValues['entity_type']];

		if (
			empty($currentValues['entity_id'])
			&& isset($currentValues['entity_id_'.$currentValues['entity_type'].'_x'])
			&& CBPDocument::IsExpression($currentValues['entity_id_'.$currentValues['entity_type'].'_x'])
		)
			$currentValues['entity_id'] = $currentValues['entity_id_'.$currentValues['entity_type'].'_x'];

		if (
			empty($currentValues['source_id'])
			&& isset($currentValues['source_id_x'])
			&& CBPDocument::IsExpression($currentValues['source_id_x'])
		)
			$currentValues['source_id'] = $currentValues['source_id_x'];

		if (empty($currentValues['operation']))
			$currentValues['operation'] = 'copy';

		if ($currentValues['entity_type'] == 'user' && !CBPDocument::IsExpression($currentValues['entity_id']))
			$currentValues['entity_id'] = CBPHelper::UsersArrayToString($currentValues['entity_id'], $arWorkflowTemplate, $documentType);

		if (!CBPDocument::IsExpression($currentValues['operator']))
			$currentValues['operator'] = CBPHelper::UsersArrayToString($currentValues['operator'], $arWorkflowTemplate, $documentType);

		return $runtime->ExecuteResourceFile(
			__FILE__,
			"properties_dialog.php",
			array(
				"arCurrentValues" => $currentValues,
				"formName" => $formName,
			)
		);
	}

	public static function GetPropertiesDialogValues($documentType, $activityName, &$arWorkflowTemplate, &$arWorkflowParameters, &$arWorkflowVariables, $currentValues, &$arErrors)
	{
		$arErrors = array();

		$arMap = array(
			"entity_type" => "EntityType",
			"source_id" => "SourceId",
			'operator' => 'Operator',
		);

		$properties = array('EntityId' => '', 'Operation' => 'copy');
		foreach ($arMap as $key => $value)
		{
			// the new form may leave out a field it has no value for
			$properties[$value] = $currentValues[$key] ?? null;
		}

		$entityType = $properties['EntityType'];
		if (in_array($entityType, array('user', 'sg', 'common', 'folder')))
			$properties['EntityId'] = $currentValues['entity_id_'.$entityType] ?? null;

		if (empty($properties['EntityId']))
		{
			$properties['EntityId'] = self::readExpressionInput(
				$currentValues,
				'entity_id_'.$entityType.'_x',
				in_array($entityType, ['sg', 'common', 'folder'], true),
			) ?? $properties['EntityId'];
		}

		if (empty($properties['SourceId']))
		{
			$properties['SourceId'] = self::readExpressionInput($currentValues, 'source_id_x', true)
				?? $properties['SourceId'];
		}

		if (($currentValues['operation'] ?? null) == 'move')
			$properties['Operation'] = 'move';

		if ($properties['EntityType'] == 'user' && !CBPDocument::IsExpression($properties['EntityId']))
			$properties['EntityId'] = CBPHelper::UsersStringToArray($properties['EntityId'], $documentType, $arErrors);

		if (!CBPDocument::IsExpression($properties['Operator']))
			$properties['Operator'] = CBPHelper::UsersStringToArray($properties['Operator'], $documentType, $arErrors);

		if (count($arErrors) > 0)
			return false;

		$arErrors = self::ValidateProperties($properties, new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser));
		if (count($arErrors) > 0)
			return false;

		$arCurrentActivity = &CBPWorkflowTemplateLoader::FindActivityByName($arWorkflowTemplate, $activityName);
		$arCurrentActivity["Properties"] = $properties;

		return true;
	}

	/**
	 * An expression typed for a field of a target or the source. The old dialog posts it as `<name>`; the new form
	 * may post it as `<name>_text`, read only when `<name>` holds none. Anything but an expression is not taken.
	 */
	private static function readExpressionInput(array $currentValues, string $name, bool $withText): mixed
	{
		$names = $withText ? [$name, $name.'_text'] : [$name];
		foreach ($names as $inputName)
		{
			if (isset($currentValues[$inputName]) && CBPDocument::IsExpression($currentValues[$inputName]))
			{
				return $currentValues[$inputName];
			}
		}

		return null;
	}

	/**
	 * The fields of the old dialog in its order, so the new form is saved by GetPropertiesDialogValues() into
	 * the same properties. The keys are not the properties of the activity: every value is read from the saved
	 * properties by its Getter, and there is no Setter.
	 */
	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		// The keys are fields of the form and not properties: the AI describer would name settings the activity
		// does not have, so it keeps seeing no map, as before the new form.
		if (!\Bitrix\Main\Loader::includeModule('disk') || static::isAiDescriptionContext($context))
		{
			return [];
		}

		$template = $context['Template'] ?? [];
		$template = is_array($template) ? $template : [];
		$hasGroups = static::isSocialNetworkAvailable();

		$entityTypes = ['user' => GetMessage('BPDCM_MAP_ENTITY_TYPE_USER')];
		if ($hasGroups)
		{
			$entityTypes['sg'] = GetMessage('BPDCM_MAP_ENTITY_TYPE_SG');
		}
		$entityTypes['common'] = GetMessage('BPDCM_MAP_ENTITY_TYPE_COMMON');
		$entityTypes['folder'] = GetMessage('BPDCM_MAP_ENTITY_TYPE_FOLDER');
		$allowedEntityTypes = array_keys($entityTypes);

		$visibleFor = static fn(string $entityType): array => [
			'Inputs' => [
				'EntityType' => [
					'Kind' => 'enum',
					'FieldName' => 'entity_type',
					'Default' => 'user',
					'Allowed' => $allowedEntityTypes,
				],
			],
			'When' => ['Property' => 'EntityType', 'Op' => 'eq', 'Value' => $entityType],
			'History' => false,
		];
		$withoutEmptyValue = ['ShowEmptyValue' => false];
		$expressionOnly = GetMessage('BPDCM_MAP_EXPRESSION_ONLY');
		$objectLabels = [
			'chooseFile' => GetMessage('BPDCM_MAP_CHOOSE_FILE'),
			'replaceFile' => GetMessage('BPDCM_MAP_REPLACE_FILE'),
			'chooseFolder' => GetMessage('BPDCM_MAP_CHOOSE_FOLDER'),
			'changeFolder' => GetMessage('BPDCM_MAP_CHANGE_FOLDER'),
			'empty' => GetMessage('BPDCM_MAP_EMPTY'),
			'missingError' => GetMessage('BPDCM_MAP_MISSING_ERROR'),
			'clearAria' => GetMessage('BPDCM_MAP_CLEAR_ARIA'),
			'dialogError' => GetMessage('BPDCM_MAP_DIALOG_ERROR'),
		];

		$map = [
			'SourceId' => [
				'Name' => GetMessage('BPDCM_MAP_SOURCE_ID'),
				'FieldName' => 'source_id',
				'Type' => \Bitrix\Bizproc\FieldType::CUSTOM,
				'CustomType' => 'diskCopyMoveObject',
				'RequiredMark' => true,
				'Settings' => ['mode' => 'any'] + $objectLabels,
				'Getter' => static fn($dialog, $property, $activity) => self::describeDiskObject(
					self::readSource($activity, false),
					false,
				),
			],
			'SourceIdExpression' => [
				'Name' => GetMessage('BPDCM_MAP_SOURCE_ID_EXPRESSION'),
				'FieldName' => 'source_id_x',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'AllowSelection' => true,
				'Description' => $expressionOnly,
				'Getter' => static fn($dialog, $property, $activity) => self::readSource($activity, true),
			],
			'Operation' => [
				'Name' => GetMessage('BPDCM_MAP_OPERATION'),
				'FieldName' => 'operation',
				'Type' => \Bitrix\Bizproc\FieldType::SELECT,
				'Options' => [
					'copy' => GetMessage('BPDCM_MAP_OPERATION_COPY'),
					'move' => GetMessage('BPDCM_MAP_OPERATION_MOVE'),
				],
				'Default' => 'copy',
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Getter' => static fn($dialog, $property, $activity) =>
					(self::savedProperties($activity)['Operation'] ?? null) === 'move' ? 'move' : 'copy',
			],
			'EntityType' => [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_TYPE'),
				'FieldName' => 'entity_type',
				'Type' => \Bitrix\Bizproc\FieldType::SELECT,
				'Options' => $entityTypes,
				'Default' => 'user',
				'AllowSelection' => false,
				'Settings' => $withoutEmptyValue,
				'Getter' => static function ($dialog, $property, $activity) use ($allowedEntityTypes) {
					$entityType = self::savedProperties($activity)['EntityType'] ?? null;

					return in_array($entityType, $allowedEntityTypes, true) ? $entityType : 'user';
				},
			],
			'EntityIdUser' => [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_USER'),
				'FieldName' => 'entity_id_user',
				'Type' => \Bitrix\Bizproc\FieldType::USER,
				'AllowSelection' => true,
				'Visibility' => $visibleFor('user'),
				'Getter' => static function ($dialog, $property, $activity) use ($template, $documentType) {
					$properties = self::savedProperties($activity);
					if (($properties['EntityType'] ?? null) !== 'user')
					{
						return '';
					}

					return self::printUsers($properties['EntityId'] ?? null, $template, $documentType);
				},
			],
		];

		if ($hasGroups)
		{
			$map['EntityIdSg'] = [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_SG'),
				'FieldName' => 'entity_id_sg',
				'Type' => \Bitrix\Bizproc\FieldType::SELECT,
				'Options' => self::targetOptions('sg'),
				'AllowSelection' => false,
				'Visibility' => $visibleFor('sg'),
				'Getter' => static fn($dialog, $property, $activity) => self::readTarget($activity, 'sg', false),
			];
			$map['EntityIdSgExpression'] = [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_SG_EXPRESSION'),
				'FieldName' => 'entity_id_sg_x',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'AllowSelection' => true,
				'Description' => $expressionOnly,
				'Visibility' => $visibleFor('sg'),
				'Getter' => static fn($dialog, $property, $activity) => self::readTarget($activity, 'sg', true),
			];
		}

		$map += [
			'EntityIdCommon' => [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_COMMON'),
				'FieldName' => 'entity_id_common',
				'Type' => \Bitrix\Bizproc\FieldType::SELECT,
				'Options' => self::targetOptions('common'),
				'AllowSelection' => false,
				'Visibility' => $visibleFor('common'),
				'Getter' => static fn($dialog, $property, $activity) => self::readTarget($activity, 'common', false),
			],
			'EntityIdCommonExpression' => [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_COMMON_EXPRESSION'),
				'FieldName' => 'entity_id_common_x',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'AllowSelection' => true,
				'Description' => $expressionOnly,
				'Visibility' => $visibleFor('common'),
				'Getter' => static fn($dialog, $property, $activity) => self::readTarget($activity, 'common', true),
			],
			'EntityIdFolder' => [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_FOLDER'),
				'FieldName' => 'entity_id_folder',
				'Type' => \Bitrix\Bizproc\FieldType::CUSTOM,
				'CustomType' => 'diskCopyMoveObject',
				'RequiredMark' => true,
				'Settings' => ['mode' => 'folder'] + $objectLabels,
				'Visibility' => $visibleFor('folder'),
				'Getter' => static fn($dialog, $property, $activity) => self::describeDiskObject(
					self::readTarget($activity, 'folder', false),
					true,
				),
			],
			'EntityIdFolderExpression' => [
				'Name' => GetMessage('BPDCM_MAP_ENTITY_ID_FOLDER_EXPRESSION'),
				'FieldName' => 'entity_id_folder_x',
				'Type' => \Bitrix\Bizproc\FieldType::STRING,
				'AllowSelection' => true,
				'Description' => $expressionOnly,
				'Visibility' => $visibleFor('folder'),
				'Getter' => static fn($dialog, $property, $activity) => self::readTarget($activity, 'folder', true),
			],
			'Operator' => [
				'Name' => GetMessage('BPDCM_MAP_OPERATOR'),
				'FieldName' => 'operator',
				'Type' => \Bitrix\Bizproc\FieldType::USER,
				'Multiple' => true,
				'AllowSelection' => true,
				'Getter' => static fn($dialog, $property, $activity) => self::printUsers(
					self::savedProperties($activity)['Operator'] ?? null,
					$template,
					$documentType,
				),
			],
		];

		return $map;
	}

	protected static function isSocialNetworkAvailable(): bool
	{
		return \Bitrix\Main\Loader::includeModule('socialnetwork');
	}

	/** An older bizproc has the new form but no AI describer: its context key is then never set. */
	protected static function isAiDescriptionContext(array $context): bool
	{
		$key = static::AI_DESCRIPTION_CONTEXT_CONSTANT;

		return defined($key) && ($context[constant($key)] ?? false) === true;
	}

	/** The options are loaded once per hit: a template is validated by building the map of every node. */
	private static function targetOptions(string $entityType): array
	{
		return self::$targetOptions[static::class][$entityType] ??= $entityType === 'sg'
			? static::loadGroupOptions()
			: static::loadCommonStorageOptions()
		;
	}

	/** @return array<int, string> The active groups, as the old dialog lists them. */
	protected static function loadGroupOptions(): array
	{
		$options = [];
		$iterator = CSocNetGroup::GetList(
			['SITE_ID' => 'ASC', 'NAME' => 'ASC'],
			['ACTIVE' => 'Y'],
			false,
			false,
			['ID', 'NAME', 'SITE_ID'],
		);
		while ($row = $iterator->fetch())
		{
			$options[(int)$row['ID']] = '[' . $row['SITE_ID'] . '] ' . \Bitrix\Main\Text\Emoji::decode($row['NAME']);
		}

		return $options;
	}

	/** @return array<string, string> The common disks keyed by ENTITY_ID, as the old dialog lists them. */
	protected static function loadCommonStorageOptions(): array
	{
		$options = [];
		$iterator = \Bitrix\Disk\Storage::getList([
			'select' => ['NAME', 'ENTITY_ID', 'SITE_ID'],
			'filter' => ['=ENTITY_TYPE' => \Bitrix\Disk\ProxyType\Common::className()],
			'order' => ['SITE_ID' => 'ASC', 'NAME' => 'ASC'],
		]);
		while ($row = $iterator->fetch())
		{
			$options[(string)$row['ENTITY_ID']] = '[' . $row['SITE_ID'] . '] ' . $row['NAME'];
		}

		return $options;
	}

	private static function savedProperties($activity): array
	{
		$properties = is_array($activity) ? ($activity['Properties'] ?? null) : null;

		return is_array($properties) ? $properties : [];
	}

	/** A list keeps only its first item: the form holds one object. */
	private static function firstValue(mixed $value): mixed
	{
		while (is_array($value))
		{
			$value = $value === [] ? null : reset($value);
		}

		return $value;
	}

	/** The saved source: its expression for the expression field, otherwise the id of the chosen object. */
	private static function readSource($activity, bool $expression): mixed
	{
		$source = self::firstValue(self::savedProperties($activity)['SourceId'] ?? null);
		$isExpression = CBPActivity::isExpression($source);

		if ($expression)
		{
			return $isExpression ? $source : '';
		}

		return $isExpression ? null : $source;
	}

	/** Only the pair of the saved target type is filled, the others stay empty. */
	private static function readTarget($activity, string $entityType, bool $expression): mixed
	{
		$properties = self::savedProperties($activity);
		$entityId = ($properties['EntityType'] ?? null) === $entityType
			? self::firstValue($properties['EntityId'] ?? null)
			: null
		;
		$isExpression = CBPActivity::isExpression($entityId);

		if ($expression)
		{
			return $isExpression ? $entityId : '';
		}
		if ($isExpression)
		{
			return $entityType === 'folder' ? null : '';
		}
		if ($entityType === 'folder')
		{
			return $entityId;
		}

		return is_scalar($entityId) ? (string)$entityId : '';
	}

	private static function printUsers(mixed $users, array $template, array $documentType): string
	{
		if (CBPActivity::isExpression($users))
		{
			return $users;
		}
		if ($users === null || $users === '' || $users === [])
		{
			return '';
		}

		return (string)CBPHelper::UsersArrayToString($users, $template, $documentType);
	}

	/**
	 * The chosen object as the form shows it. An object the current user may not read is told as a missing one:
	 * only its id is kept, so the form does not show whether it exists or what it is.
	 *
	 * @return array{id: int, kind: 'file'|'folder'|null, name: string|null, state: 'empty'|'ok'|'missing'}
	 */
	private static function describeDiskObject(mixed $value, bool $folderOnly): array
	{
		$id = (is_int($value) || (is_string($value) && is_numeric(trim($value)))) ? (int)$value : 0;
		if ($id <= 0)
		{
			return ['id' => 0, 'kind' => null, 'name' => null, 'state' => 'empty'];
		}

		$missing = ['id' => $id, 'kind' => null, 'name' => null, 'state' => 'missing'];
		$object = \Bitrix\Disk\BaseObject::loadById($id);
		$storage = $object?->getStorage();
		if (
			!$object
			|| !$storage
			|| $object->isDeleted()
			|| ($folderOnly && !($object instanceof \Bitrix\Disk\Folder))
			|| !$object->canRead($storage->getCurrentUserSecurityContext())
		)
		{
			return $missing;
		}

		$kind = $object instanceof \Bitrix\Disk\Folder ? 'folder' : 'file';

		return ['id' => $id, 'kind' => $kind, 'name' => (string)$object->getName(), 'state' => 'ok'];
	}
}
?>