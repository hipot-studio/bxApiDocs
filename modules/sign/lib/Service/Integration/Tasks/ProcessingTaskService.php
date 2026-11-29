<?php

namespace Bitrix\Sign\Service\Integration\Tasks;

use Bitrix\Intranet;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Item;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Integration\HumanResources\StructureNodeService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\Sign\UrlGeneratorService;
use Bitrix\Sign\Service\UserService;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Tasks\Access\ActionDictionary as TaskActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\V2\Internal\Entity\Task;
use Bitrix\Tasks\V2\Internal\Entity\User as TaskUser;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Public\Command\Task\AddTaskCommand;

/**
 * The task the responsible of the template gets once a document of an employee is accepted. It is
 * the only thing they are told: the responsible may never open the module at all, so the title and
 * the description carry the whole case - which template, whose application, when it was filed and
 * where the document is.
 */
class ProcessingTaskService
{
	public const RESULT_TASK_ID = 'taskId';

	/**
	 * The title the task was created with. The history of the document keeps it as it was then,
	 * instead of reading it back from the module of tasks on every render.
	 */
	public const RESULT_TASK_TITLE = 'taskTitle';

	public const ERROR_DOCUMENT_INVALID = 'SIGN_PROCESSING_TASK_DOCUMENT_INVALID';
	public const ERROR_TASKS_MODULE_MISSING = 'SIGN_PROCESSING_TASK_MODULE_MISSING';
	public const ERROR_EMPLOYEE_NOT_FOUND = 'SIGN_PROCESSING_TASK_EMPLOYEE_NOT_FOUND';
	public const ERROR_RESPONSIBLE_UNAVAILABLE = 'SIGN_PROCESSING_TASK_RESPONSIBLE_UNAVAILABLE';
	public const ERROR_RESPONSIBLE_NOT_ASSIGNABLE = 'SIGN_PROCESSING_TASK_RESPONSIBLE_NOT_ASSIGNABLE';
	public const ERROR_ADD_FAILED = 'SIGN_PROCESSING_TASK_ADD_FAILED';

	private const TASKS_MODULE_ID = 'tasks';

	/** The limit of the title column of a task. */
	private const TITLE_LENGTH_LIMIT = 255;

	/** How much of the title the name of the template is allowed to take. */
	private const TEMPLATE_NAME_LENGTH_LIMIT = 40;

	private const ELLIPSIS = "\u{2026}";
	private const SECONDS_IN_DAY = 86400;
	private const FALLBACK_AUTHOR_USER_ID = 1;

	private readonly MemberService $memberService;
	private readonly UserService $userService;
	private readonly StructureNodeService $structureNodeService;
	private readonly UrlGeneratorService $urlGeneratorService;

	public function __construct(
		?MemberService $memberService = null,
		?UserService $userService = null,
		?StructureNodeService $structureNodeService = null,
		?UrlGeneratorService $urlGeneratorService = null,
	)
	{
		$container = Container::instance();

		$this->memberService = $memberService ?? $container->getMemberService();
		$this->userService = $userService ?? $container->getUserService();
		$this->structureNodeService = $structureNodeService ?? $container->getHumanResourcesStructureNodeService();
		$this->urlGeneratorService = $urlGeneratorService ?? $container->getUrlGeneratorService();
	}

	/**
	 * Builds the task of the processing and hands it to the module of tasks.
	 *
	 * Whether the document is due a task at all is decided by the operation above, not here: this
	 * service is the shape of the task and the call to the foreign module.
	 *
	 * @return Main\Result with self::RESULT_TASK_ID and self::RESULT_TASK_TITLE in the data of a
	 *   successful one
	 */
	public function createForDocument(Item\Document $document): Main\Result
	{
		$result = new Main\Result();

		if (($document->id ?? 0) < 1)
		{
			return $result->addError(new Main\Error('Empty document ID.', self::ERROR_DOCUMENT_INVALID));
		}

		if (!$this->isTasksModuleInstalled())
		{
			return $result->addError(
				new Main\Error('Module tasks is not installed.', self::ERROR_TASKS_MODULE_MISSING),
			);
		}

		$employee = $this->memberService->getSigner($document);
		$employeeUserId = $employee === null
			? null
			: $this->memberService->getUserIdForMember($employee, $document)
		;
		if ($employee === null || ($employeeUserId ?? 0) < 1)
		{
			return $result->addError(
				new Main\Error('Employee of the document is not found.', self::ERROR_EMPLOYEE_NOT_FOUND),
			);
		}

		$responsibleUserId = $this->resolveResponsibleUserId($document, $employeeUserId);
		if ($responsibleUserId < 1 || !$this->isUserActive($responsibleUserId))
		{
			// A responsible who left the company or was deactivated is a failure of the
			// creation and nothing more. No replacement is looked for, and the document stays accepted.
			return $result->addError(
				new Main\Error(
					'Responsible of the document is not available.',
					self::ERROR_RESPONSIBLE_UNAVAILABLE,
					['documentId' => $document->id, 'responsibleUserId' => $responsibleUserId],
				),
			);
		}

		// the task is put on behalf of the portal, so it goes only where the user who set the template
		// up may put a task; a template saved before the user was kept is not checked
		$setById = (int)($document->responsibleSetById ?? 0);
		if ($setById > 0 && !$this->canUserAssignTask($setById, $responsibleUserId))
		{
			return $result->addError(
				new Main\Error(
					'User who set the template up may not assign a task to the responsible.',
					self::ERROR_RESPONSIBLE_NOT_ASSIGNABLE,
					['documentId' => $document->id, 'responsibleUserId' => $responsibleUserId, 'setById' => $setById],
				),
			);
		}

		return $this->addTask(
			title: $this->buildTitle(
				(string)$document->title,
				(string)$this->memberService->getMemberRepresentedName($employee),
			),
			description: $this->buildDescription($document),
			responsibleUserId: $responsibleUserId,
			authorUserId: $this->getAuthorUserId(),
			deadlineTs: $this->buildDeadlineTimestamp($document),
		);
	}

	/**
	 * The call to the module of tasks, kept apart from everything the service decides on its own.
	 *
	 * @return Main\Result with self::RESULT_TASK_ID and self::RESULT_TASK_TITLE in the data of a
	 *   successful one
	 */
	protected function addTask(
		string $title,
		string $description,
		int $responsibleUserId,
		int $authorUserId,
		?int $deadlineTs,
	): Main\Result
	{
		$result = new Main\Result();

		try
		{
			$task = new Task(
				title: $title,
				description: $description,
				creator: new TaskUser(id: $authorUserId),
				responsible: new TaskUser(id: $responsibleUserId),
				deadlineTs: $deadlineTs,
			);
			$commandResult = (new AddTaskCommand($task, new AddConfig(userId: $authorUserId)))->run();
		}
		catch (\Throwable $exception)
		{
			return $result->addError(new Main\Error($exception->getMessage(), self::ERROR_ADD_FAILED));
		}

		if (!$commandResult->isSuccess())
		{
			return $result->addError(
				new Main\Error(
					(string)$commandResult->getError()?->getMessage(),
					self::ERROR_ADD_FAILED,
				),
			);
		}

		// The identifier is read from the data and not from the entity of the result: `run()` is
		// declared to return a Main\Result, and only the result of the module of tasks knows
		// `getObject()`. Both of them carry the identifier under the same key.
		$taskId = (int)($commandResult->getData()['id'] ?? 0);
		if ($taskId < 1)
		{
			return $result->addError(new Main\Error('Task is created without an id.', self::ERROR_ADD_FAILED));
		}

		return $result->setData([self::RESULT_TASK_ID => $taskId, self::RESULT_TASK_TITLE => $title]);
	}

	/**
	 * Whether the user setting up the template may put a task on the responsible themselves. The task is
	 * created later on behalf of the portal, so without this check the template would hand out tasks
	 * its editor has no right to hand out. Without the module of tasks no task is put at all, so there
	 * is nothing to refuse.
	 */
	public function canUserAssignTask(int $userId, int $responsibleUserId): bool
	{
		if (!$this->isTasksModuleInstalled())
		{
			return true;
		}

		$task = TaskModel::createFromArray([
			'CREATED_BY' => $userId,
			'RESPONSIBLE_ID' => $responsibleUserId,
		]);

		return TaskAccessController::can($userId, TaskActionDictionary::ACTION_TASK_SAVE, null, $task);
	}

	protected function isTasksModuleInstalled(): bool
	{
		return Main\Loader::includeModule(self::TASKS_MODULE_ID);
	}

	/**
	 * The responsible the task is put on, for those who speak of them apart from the task: the
	 * employee is told who got the document, and the responsible is told the task did not happen.
	 *
	 * @return int zero when the document names nobody or the role of the structure is vacant
	 */
	public function getResponsibleUserId(Item\Document $document): int
	{
		if ($document->responsibleEntityType !== EntityType::ROLE)
		{
			return $this->resolveResponsibleUserId($document, 0);
		}

		$employee = $this->memberService->getSigner($document);
		$employeeUserId = $employee === null
			? 0
			: (int)$this->memberService->getUserIdForMember($employee, $document)
		;

		return $employeeUserId > 0 ? $this->resolveResponsibleUserId($document, $employeeUserId) : 0;
	}

	/**
	 * A role of the structure names the responsible relative to the employee, the same way the
	 * composition of the document resolves one.
	 *
	 * @see \Bitrix\Sign\Operation\Document\Template\SetupTemplateMembers::prepareMemberData()
	 */
	private function resolveResponsibleUserId(Item\Document $document, int $employeeUserId): int
	{
		$entityId = $document->responsibleEntityId ?? 0;
		if ($entityId < 1)
		{
			return 0;
		}

		return match ($document->responsibleEntityType)
		{
			EntityType::USER => $entityId,
			EntityType::ROLE => $this->resolveUserIdByStructureRole($employeeUserId, $entityId),
			default => 0,
		};
	}

	protected function resolveUserIdByStructureRole(int $employeeUserId, int $roleId): int
	{
		return $this->structureNodeService->getNearestUserIdByEmployeeUserIdAndRoleId($employeeUserId, $roleId);
	}

	private function isUserActive(int $userId): bool
	{
		return $this->userService->getUserById($userId)?->isActive === true;
	}

	/**
	 * The title is cut in the middle, and the middle is the name of the template: two applications of
	 * one template differ by the employee alone, so a cut from the right would eat the only part that
	 * tells the tasks apart. The name of the employee is cut the same way, and only when it alone
	 * overflows the column.
	 */
	private function buildTitle(string $templateName, string $employeeName): string
	{
		$pattern = (string)Loc::getMessage('SIGN_PROCESSING_TASK_TITLE');
		$frameLength = mb_strlen(str_replace(['#TEMPLATE_NAME#', '#EMPLOYEE_NAME#'], '', $pattern));

		$templateName = $this->truncateMiddle($templateName, self::TEMPLATE_NAME_LENGTH_LIMIT);
		$employeeName = $this->truncateMiddle(
			$employeeName,
			max(0, self::TITLE_LENGTH_LIMIT - $frameLength - mb_strlen($templateName)),
		);

		return str_replace(
			['#TEMPLATE_NAME#', '#EMPLOYEE_NAME#'],
			[$templateName, $employeeName],
			$pattern,
		);
	}

	private function buildDescription(Item\Document $document): string
	{
		return (string)Loc::getMessage(
			'SIGN_PROCESSING_TASK_DESCRIPTION',
			[
				'#DATE#' => $this->formatSubmissionDate($document),
				'#LINK#' => $this->buildDocumentLink($document),
			],
		);
	}

	private function formatSubmissionDate(Item\Document $document): string
	{
		$date = $document->dateCreate ?? new Main\Type\DateTime();
		$format = Main\Context::getCurrent()?->getCulture()?->getLongDateFormat() ?? 'j F Y';

		return (string)FormatDate($format, $date->getTimestamp());
	}

	/**
	 * The address the module itself points at a document by, made absolute: the responsible reads the
	 * task wherever tasks reach them, and a path alone is of no use there.
	 */
	private function buildDocumentLink(Item\Document $document): string
	{
		return Main\Engine\UrlManager::getInstance()->getHostUrl()
			. $this->urlGeneratorService->getSigningProcessLink($document)
		;
	}

	/**
	 * The deadline of the template is a number of days counted from the moment the task is
	 * put, and a template without it puts a task with no deadline at all.
	 */
	private function buildDeadlineTimestamp(Item\Document $document): ?int
	{
		$days = $document->taskDeadlineDays ?? 0;

		return $days > 0 ? time() + $days * self::SECONDS_IN_DAY : null;
	}

	/**
	 * The task comes from the system and not from a colleague, and the module of tasks has no
	 * author but a user, so the account of the portal itself stands for the system here.
	 *
	 * @see \Bitrix\Sign\Operation\Signers\InstallRejectedList the same stand-in for the same reason
	 */
	private function getAuthorUserId(): int
	{
		$admins = [];
		if (Main\Loader::includeModule('intranet'))
		{
			$admins = Intranet\Service\ServiceContainer::getInstance()->getUserService()->getAdminUserIds();
		}

		return empty($admins) ? self::FALLBACK_AUTHOR_USER_ID : (int)reset($admins);
	}

	private function truncateMiddle(string $text, int $limit): string
	{
		if (mb_strlen($text) <= $limit)
		{
			return $text;
		}

		if ($limit <= mb_strlen(self::ELLIPSIS))
		{
			return mb_substr($text, 0, $limit);
		}

		$kept = $limit - mb_strlen(self::ELLIPSIS);
		$head = (int)ceil($kept / 2);

		return mb_substr($text, 0, $head) . self::ELLIPSIS . mb_substr($text, -($kept - $head));
	}
}
