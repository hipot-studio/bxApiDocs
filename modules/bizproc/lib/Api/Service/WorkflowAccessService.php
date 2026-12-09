<?php

namespace Bitrix\Bizproc\Api\Service;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanEditObserversRequest;
use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewFacesRequest;
use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CheckStartWorkflowRequest;
use Bitrix\Bizproc\Api\Response\Error;
use Bitrix\Bizproc\Api\Response\WorkflowAccessService\CanEditObserversResponse;
use Bitrix\Bizproc\Api\Response\WorkflowAccessService\CanViewFacesResponse;
use Bitrix\Bizproc\Api\Response\WorkflowAccessService\CanViewTimelineResponse;
use Bitrix\Bizproc\Api\Response\WorkflowAccessService\CheckAccessResponse;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Bizproc\Internal\Access\AccessController;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\ManualStartPolicyService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Forum\Comments\Feed;
use Bitrix\Iblock\IblockTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Query\Query;

class WorkflowAccessService
{
	/** How the forum addresses the comments of a process: the type of the entity and the prefix of its topic. */
	private const LEGACY_ENTITY_TYPE = 'WF';
	private const LEGACY_XML_ID_PREFIX = 'WF_';

	/** The right of an information block a reader of its element holds. */
	private const ELEMENT_READ_OPERATION = 'element_read';

	/**
	 * Who started which process, kept for the lifetime of the service. The question does not depend on the
	 * user asked about, while canViewComments() is asked user by user - im filters whole lists of them -
	 * and the answer costs a join over the state of the process that nothing caches.
	 *
	 * @var array<string, int>
	 */
	private array $starterIds = [];

	/**
	 * Who of the users asked about holds a row of participation in which process. The first branch of
	 * canViewComments() answers from here, and filterUsersWhoCanViewComments() fills it for a whole list
	 * in one query - the chat of a process is filtered by the list of its members, and the branch used to
	 * be a point query for each of them.
	 *
	 * @var array<string, array<int, bool>>
	 */
	private array $participants = [];

	/**
	 * The element of the information block a process runs over, and the block it belongs to, or null for a
	 * process that runs over anything else. Kept beside the two above for the same reason: the fourth
	 * branch reads it and it does not depend on the user asked about.
	 *
	 * @var array<string, array{int, int}|null>
	 */
	private array $documentElements = [];
	private ?ManualStartPolicyService $manualStartAccess = null;

	public function checkStartWorkflow(CheckStartWorkflowRequest $request): CheckAccessResponse
	{
		$response = new CheckAccessResponse();
		if (!$this->hasStartAccess($request))
		{
			$response->addError(new Error(Loc::getMessage(
				'BIZPROC_LIB_API_WORKFLOW_ACCESS_SERVICE_START_WORKFLOW_RIGHTS_ERROR'
			)));
		}

		return $response;
	}

	private function hasStartAccess(CheckStartWorkflowRequest $request): bool
	{
		$templateId = (int)($request->parameters['WorkflowTemplateId'] ?? 0);
		$documentType = $request->complexDocumentType ?? [];
		$manualStartAccess = $this->manualStartAccess ??= new ManualStartPolicyService();

		if ($manualStartAccess->isPolicyApplied($templateId, $documentType, $request->manualStartContext))
		{
			return $manualStartAccess->canStart(
				$request->userId,
				$templateId,
				$documentType,
				$request->complexDocumentId,
				$request->parameters,
			);
		}

		return \CBPDocument::canUserOperateDocument(
			\CBPCanUserOperateOperation::StartWorkflow,
			$request->userId,
			$request->complexDocumentId,
			$request->parameters,
		);
	}

	public function canViewTimeline(CanViewTimelineRequest $request): CanViewTimelineResponse
	{
		$workflowUser =
			WorkflowUserTable::query()
				->setSelect(['*'])
				->setFilter([
					'=WORKFLOW_ID' => $request->workflowId,
					'=USER_ID' => $request->userId,
				])
				->setLimit(1)
				->exec()
				->fetchObject()
		;

		if (!$workflowUser && !$this->canViewWorkflow($request->workflowId, $request->userId))
		{
			return CanViewTimelineResponse::createError(static::getViewAccessDeniedError());
		}

		return new CanViewTimelineResponse();
	}

	/**
	 * Which of the users may take part in the discussion of the process. The rule is the one of
	 * {@see canViewComments()} and lives nowhere else; what the list buys is its first branch - the rows of
	 * participation of the whole list are read in one query instead of a point query for each user. im
	 * filters whole lists of members this way, at every reading of the relations of the chat and at every
	 * synchronization of its composition, so a process a task of which was handed out to a department used
	 * to pay a query for each of them.
	 *
	 * @param array<int, int> $userIds
	 * @return list<int>
	 */
	public function filterUsersWhoCanViewComments(string $workflowId, array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($id) => $id > 0)));
		if ($workflowId === '' || !$userIds)
		{
			return [];
		}

		$this->primeParticipants($workflowId, $userIds);

		$withAccess = [];
		foreach ($userIds as $userId)
		{
			if ($this->canViewComments(new CanViewTimelineRequest($workflowId, $userId))->isSuccess())
			{
				$withAccess[] = $userId;
			}
		}

		return $withAccess;
	}

	/**
	 * Whether the user may take part in the discussion of the process: the only place that rule lives in.
	 * Everything that asks it - the chat of im through Chat::hasAccess, the slider of the accumulated
	 * comments, the sandbox of the task and the mobile page - asks it here instead of repeating it, so the
	 * set of rights on the discussion of a process cannot come apart between the ways into it.
	 *
	 * The set is the one the portal had before the feature, the four branches of
	 * Forum\Comments\WorkflowEntity::canRead: a participant of the process, its starter, an administrator of
	 * the portal, and the one who may read the element the process runs over. What is new is that every
	 * branch is asked about the identifier passed and not about the current user, which the old storage had
	 * no way of doing.
	 *
	 * The reading of the timeline is not asked here any more. For the documents of crm it comes down to the
	 * ordinary right to read the entity, and in the chat that is a plain widening of the discussion: the
	 * reader of a deal would write into it and join it by auto-join. What the timeline answers is the
	 * business of the timeline, and the two questions are kept apart.
	 */
	public function canViewComments(CanViewTimelineRequest $request): CanViewTimelineResponse
	{
		if ($request->workflowId === '' || $request->userId <= 0)
		{
			return CanViewTimelineResponse::createError(static::getViewAccessDeniedError());
		}

		if (
			$this->isWorkflowParticipant($request->workflowId, $request->userId)
			|| $request->userId === $this->getStarterId($request->workflowId)
			|| $this->isPortalAdministrator($request->userId)
			|| $this->canReadDocumentElement($request->workflowId, $request->userId)
		)
		{
			return new CanViewTimelineResponse();
		}

		return CanViewTimelineResponse::createError(static::getViewAccessDeniedError());
	}

	/**
	 * Whether the user may see the comments the process accumulated in the forum, asked by the three old
	 * ways in: the slider of the card, the sandbox of the task and the mobile page.
	 *
	 * A portal that has moved the discussion of a process to the chat answers with the rule of the chat, so
	 * the history and the chat are open to the same people. A portal that has not keeps the check of the old
	 * storage, the very one that sits inside forum.comments, and lets in exactly whom it used to. The two
	 * answer the same set: the branch of the element of the old storage asks the class of the document and
	 * takes only a whole number for the element, just as the rule of the chat does.
	 *
	 * ASK IT ABOUT THE CURRENT USER ONLY. With the feature off the answer comes from canReadLegacyStorage,
	 * which asks the entity of the forum, and that one decides by the global current user alone:
	 * Forum\Comments\WorkflowEntity::checkHasAccess() declares a user id and DOES NOT USE IT - the
	 * identifier appears in the signature and nowhere else in the body, while the rows of participants, the
	 * starter and the right on the element are all asked about $USER.
	 *
	 * So a question about another user is not refused here - it is answered, about the asker, with nothing
	 * to show that the answer is about the wrong person. For everything that asks today the two are the
	 * same user, which is why the limit stays invisible. Measured 2026-09-23: the rule refuses the starter
	 * of a process when asked with no current user installed and allows them when asked as that starter.
	 *
	 * A question about another user - filtering a list of them, say - belongs to canViewComments(): every
	 * branch of it is asked about the identifier passed and about nothing else, which is what that rule was
	 * rebuilt for.
	 */
	public function canViewLegacyComments(CanViewTimelineRequest $request): CanViewTimelineResponse
	{
		if (WorkflowChatFeature::isAvailable())
		{
			return $this->canViewComments($request);
		}

		if ($this->canReadLegacyStorage($request))
		{
			return new CanViewTimelineResponse();
		}

		return CanViewTimelineResponse::createError(static::getViewAccessDeniedError());
	}

	/**
	 * The one who started the process, or zero for a process the portal no longer knows.
	 */
	public function getStarterId(string $workflowId): int
	{
		if ($workflowId === '')
		{
			return 0;
		}

		if (!isset($this->starterIds[$workflowId]))
		{
			$state = \CBPStateService::getWorkflowStateInfo($workflowId);
			$this->starterIds[$workflowId] = $state ? (int)$state['STARTED_BY'] : 0;
		}

		return $this->starterIds[$workflowId];
	}

	private function isWorkflowParticipant(string $workflowId, int $userId): bool
	{
		if (isset($this->participants[$workflowId][$userId]))
		{
			return $this->participants[$workflowId][$userId];
		}

		$row =
			WorkflowUserTable::query()
				->setSelect(['USER_ID'])
				->setFilter([
					'=WORKFLOW_ID' => $workflowId,
					'=USER_ID' => $userId,
				])
				->setLimit(1)
				->fetch()
		;

		return $this->participants[$workflowId][$userId] = !empty($row);
	}

	/**
	 * @param list<int> $userIds
	 */
	private function primeParticipants(string $workflowId, array $userIds): void
	{
		$rows = WorkflowUserTable::query()
			->setSelect(['USER_ID'])
			->where('WORKFLOW_ID', $workflowId)
			->whereIn('USER_ID', $userIds)
			->fetchAll()
		;

		$known = array_fill_keys($userIds, false);
		foreach ($rows as $row)
		{
			$known[(int)$row['USER_ID']] = true;
		}

		$this->participants[$workflowId] = array_replace($this->participants[$workflowId] ?? [], $known);
	}

	/**
	 * The fourth branch of the set: the one who may read the element of the information block the process
	 * runs over. It holds the reader of a list, who takes part in no process of it and reads what the
	 * processes over its elements discussed.
	 *
	 * Three conditions make the branch. The module of the document is loaded first, because the classes of
	 * the documents of wiki and webdav are registered by the include.php of those modules and say nothing
	 * about themselves until it runs. The document is then taken by its CLASS and not by the identifier of
	 * its module: the documents of lists live in the module lists, and a check of the module would turn the
	 * branch off for the reader of a list. And the element has to be there: the topic of a process outlives
	 * the process, so by the time somebody opens what was written the element may be gone, which is no
	 * right to read anything and no error either.
	 *
	 * A document whose identifier is a bare number - a task, an item of rpa, a file of disk - is left out
	 * by the condition of the class, and an identifier that only begins with digits is no number of an
	 * element: neither may hand the discussion to whoever reads a stranger of the same number. The entity of
	 * the forum, Forum\Comments\WorkflowEntity::canReadDocumentElement(), decides by the same conditions.
	 */
	private function canReadDocumentElement(string $workflowId, int $userId): bool
	{
		$element = $this->getDocumentElement($workflowId);
		if (!$element)
		{
			return false;
		}

		[$iblockId, $elementId] = $element;

		return $this->hasElementReadRight($iblockId, $elementId, $userId);
	}

	/**
	 * The half of the branch that does not depend on the user asked about, read once for the process: the
	 * element the process runs over and the information block it belongs to.
	 *
	 * @return array{int, int}|null
	 */
	private function getDocumentElement(string $workflowId): ?array
	{
		if (!array_key_exists($workflowId, $this->documentElements))
		{
			$this->documentElements[$workflowId] = $this->readDocumentElement($workflowId);
		}

		return $this->documentElements[$workflowId];
	}

	/**
	 * @return array{int, int}|null
	 */
	private function readDocumentElement(string $workflowId): ?array
	{
		$documentId = \CBPStateService::getStateDocumentId($workflowId);
		if (!$documentId)
		{
			return null;
		}

		[$moduleId, $documentClass, $elementId] = $documentId;

		if ((string)$moduleId === '' || !Loader::includeModule((string)$moduleId) || !Loader::includeModule('iblock'))
		{
			return null;
		}

		if (!is_a((string)$documentClass, \CIBlockDocument::class, true))
		{
			return null;
		}

		$elementId = (string)$elementId;
		if (preg_match('/^[0-9]+$/D', $elementId) !== 1 || (int)$elementId <= 0)
		{
			return null;
		}
		$elementId = (int)$elementId;

		$element = \CIBlockElement::getList([], ['ID' => $elementId], false, false, ['IBLOCK_ID'])->fetch();
		$iblockId = (int)($element['IBLOCK_ID'] ?? 0);

		return $iblockId > 0 ? [$iblockId, $elementId] : null;
	}

	/**
	 * The right to read the element by the identifier passed, in both modes of rights of an information
	 * block: CIBlockElementRights::userHasRightTo, which the old storage calls, reads the current user and
	 * would answer about somebody else.
	 */
	private function hasElementReadRight(int $iblockId, int $elementId, int $userId): bool
	{
		$operations =
			\CIBlock::GetArrayByID($iblockId, 'RIGHTS_MODE') === IblockTable::RIGHTS_EXTENDED
				? \CIBlockElementRights::GetUserOperations($elementId, $userId)
				: \CIBlockRights::LetterToOperations(\CIBlock::GetPermission($iblockId, $userId))
		;

		return isset($operations[self::ELEMENT_READ_OPERATION]);
	}

	private function isPortalAdministrator(int $userId): bool
	{
		if (AccessController::getInstance($userId)->isAdmin())
		{
			return true;
		}

		return (new \CUser())->CanDoOperation('bitrix24_config', $userId);
	}

	/**
	 * The answer of the entity of the old storage. It is asked through the bridge of the forum and not by
	 * hand, because that is what forum.comments itself asks, and the two must not diverge.
	 */
	private function canReadLegacyStorage(CanViewTimelineRequest $request): bool
	{
		if ($request->workflowId === '' || $request->userId <= 0 || !Loader::includeModule('forum'))
		{
			return false;
		}

		$forumId = \CBPHelper::getForumId();
		if ($forumId <= 0)
		{
			return false;
		}

		return (new Feed(
			$forumId,
			[
				'type' => self::LEGACY_ENTITY_TYPE,
				'id' => \CBPStateService::getWorkflowIntegerId($request->workflowId),
				'xml_id' => self::LEGACY_XML_ID_PREFIX . $request->workflowId,
			],
			$request->userId,
		))->canRead();
	}

	private function canViewWorkflow($workflowId, $userId): bool
	{
		$documentId = \CBPStateService::getStateDocumentId($workflowId);

		return (
			$documentId
			&& \CBPDocument::canUserOperateDocument(
				\CBPCanUserOperateOperation::ViewWorkflow,
				$userId,
				$documentId,
				[
					'WorkflowId' => $workflowId,
				]
			)
		);
	}

	/**
	 * The processes the user may manage by the rule of the card of a process: an administrator of the processes
	 * manages all of them, a participant manages his own, anyone else needs the right to view the processes of
	 * the document. The participants of the whole batch are read at once.
	 *
	 * @param array<string, array|null> $documentIdsByWorkflowId workflow id => complex document id
	 *
	 * @return list<string> the manageable workflow ids in the order of the input
	 */
	public function filterManageableWorkflowIds(array $documentIdsByWorkflowId, int $userId): array
	{
		$workflowIds = array_map('strval', array_keys($documentIdsByWorkflowId));
		if (!$workflowIds || $userId <= 0)
		{
			return [];
		}

		if ((new \CBPWorkflowTemplateUser($userId))->isAdmin())
		{
			return $workflowIds;
		}

		$participantOf = array_flip(array_column(
			WorkflowUserTable::query()
				->setSelect(['WORKFLOW_ID'])
				->where('USER_ID', $userId)
				->whereIn('WORKFLOW_ID', $workflowIds)
				->fetchAll(),
			'WORKFLOW_ID',
		));

		$manageable = [];
		foreach ($workflowIds as $workflowId)
		{
			$documentId = $documentIdsByWorkflowId[$workflowId];
			if (
				isset($participantOf[$workflowId])
				|| (
					is_array($documentId)
					&& \CBPDocument::canUserOperateDocument(
						\CBPCanUserOperateOperation::ViewWorkflow,
						$userId,
						$documentId,
						['WorkflowId' => $workflowId],
					)
				)
			)
			{
				$manageable[] = $workflowId;
			}
		}

		return $manageable;
	}

	public function canCreateWorkflow(array $complexDocumentType, int $userId, array $parameters = []): bool
	{
		return \CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateWorkflow,
			$userId,
			$complexDocumentType,
			$parameters
		);
	}

	public static function getViewAccessDeniedError(): \Bitrix\Bizproc\Error
	{
		return new \Bitrix\Bizproc\Error(Loc::getMessage(
			'BIZPROC_LIB_API_WORKFLOW_ACCESS_SERVICE_VIEW_TIMELINE_RIGHTS_ERROR_MSGVER_1'
		));
	}

	public function canViewFaces(CanViewFacesRequest $request): CanViewFacesResponse
	{
		if (empty($request->workflowId) || $request->userId <= 0)
		{
			return CanViewFacesResponse::createError(self::getViewAccessDeniedError());
		}

		// admin can view all bp content
		if ($request->currentUserId > 0 && (new \CBPWorkflowTemplateUser($request->currentUserId))->isAdmin())
		{
			return CanViewFacesResponse::createOk();
		}

		$canViewResponse = $this->canViewTimeline(
			new CanViewTimelineRequest(
				$request->workflowId,
				$request->userId
			)
		);
		if (!$canViewResponse->isSuccess())
		{
			return CanViewFacesResponse::createError(self::getViewAccessDeniedError());
		}

		if (
			$request->currentUserId > 0
			&& $request->currentUserId !== $request->userId
			&& !\CBPHelper::checkUserSubordination($request->currentUserId, $request->userId)
		)
		{
			return CanViewFacesResponse::createError(self::getViewAccessDeniedError());
		}

		return CanViewFacesResponse::createOk();
	}

	/**
	 * The right to change the observers of a process is answered by the passed user id alone: the author,
	 * an administrator of the processes or a participant of a task (the executor or the one who delegated it).
	 */
	public function canEditObservers(CanEditObserversRequest $request): CanEditObserversResponse
	{
		$workflowId = $request->workflowId;
		$userId = $request->userId;

		if (trim($workflowId) === '' || $userId <= 0)
		{
			return CanEditObserversResponse::createError(self::getEditObserversAccessDeniedError());
		}

		$state =
			WorkflowStateTable::query()
				->setSelect(['STARTED_BY'])
				->where('ID', $workflowId)
				->setLimit(1)
				->fetch()
		;
		if (!$state)
		{
			return CanEditObserversResponse::createError(self::getEditObserversAccessDeniedError());
		}

		if ((int)$state['STARTED_BY'] === $userId)
		{
			return CanEditObserversResponse::createOk();
		}

		if ((new \CBPWorkflowTemplateUser($userId))->isAdmin())
		{
			return CanEditObserversResponse::createOk();
		}

		$participation =
			TaskUserTable::query()
				->setSelect(['ID'])
				->where('USER_TASKS.WORKFLOW_ID', $workflowId)
				->where(
					Query::filter()
						->logic('or')
						->where('USER_ID', $userId)
						->where('ORIGINAL_USER_ID', $userId)
				)
				->setLimit(1)
				->fetch()
		;
		if ($participation)
		{
			return CanEditObserversResponse::createOk();
		}

		return CanEditObserversResponse::createError(self::getEditObserversAccessDeniedError());
	}

	public static function getEditObserversAccessDeniedError(): \Bitrix\Bizproc\Error
	{
		return new \Bitrix\Bizproc\Error(
			Loc::getMessage('BIZPROC_LIB_API_WORKFLOW_ACCESS_SERVICE_EDIT_OBSERVERS_RIGHTS_ERROR'),
			CanEditObserversResponse::ERROR_ACCESS_DENIED,
		);
	}
}
