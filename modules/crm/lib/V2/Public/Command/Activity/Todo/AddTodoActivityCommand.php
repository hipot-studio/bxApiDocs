<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity\Todo;

use Bitrix\Crm\Activity\Entity\ToDo;
use Bitrix\Crm\Activity\Provider\ToDo\ToDo as LegacyToDoProvider;
use Bitrix\Crm\Entity\MessageBuilder\ProcessToDoActivityResponsible;
use Bitrix\Crm\Integration\Im\ProcessEntity\ToDoResponsibleNotification;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Internal\Integration\Disk\TodoFileStorage;
use Bitrix\Crm\V2\Internal\Service\Activity\ActivityOperationContext;
use Bitrix\Crm\V2\Internal\Service\Activity\Mapper\LegacyOutputMapper;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoMeetingRoomCheck;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoWriteAssembler;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoWriteInput;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoWriteRules;
use Bitrix\Crm\V2\Public\Command\Activity\AbstractActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\ActivityCommandError;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Creates a to-do of a CRM object through the pipeline of an activity, whatever the position of
 * `Feature_ActivityV2`.
 *
 * The to-do is bound to the owner the write names in the type of the route and to the bindings it lists, and the
 * user has to be allowed to change each of them. The rules of a to-do are checked before anything is stored, the
 * uploaded files are moved into the hidden storage of the owner, and a write the pipeline refused leaves none of
 * them behind.
 *
 * A success answers the id of the new to-do under {@see self::DATA_ID}. A refusal carries
 * {@see ActivityCommandError::PARENT_ACCESS_DENIED}, {@see ActivityCommandError::INVALID_FIELD} - one error per
 * field - or the code the pipeline or the storage of the files refused with.
 */
final class AddTodoActivityCommand extends AbstractActivityCommand
{
	/** The key of the id of the new to-do in the answer of a success. */
	public const DATA_ID = 'id';

	/**
	 * @param int $routeEntityTypeId the type of the object the to-do is created for; the owner of the write is an
	 *        object of this type.
	 */
	public function __construct(
		private readonly TodoActivityData $data,
		int $userId,
		private readonly int $routeEntityTypeId,
	)
	{
		parent::__construct($userId);
	}

	protected function execute(): Result
	{
		$ownerId = (int)$this->data->getOwnerId();
		if ($ownerId <= 0)
		{
			return (new Result())->addError(new Error(
				(string)Loc::getMessage('CRM_TODO_ADD_COMMAND_ERROR_OWNER_REQUIRED'),
				ActivityCommandError::INVALID_FIELD,
				[TodoWriteRules::ERROR_FIELD => TodoActivityData::OWNER_ID],
			));
		}

		if (!$this->canChangeParents($ownerId))
		{
			return self::refusal(ActivityCommandError::PARENT_ACCESS_DENIED);
		}

		$rules = self::service(TodoWriteRules::class)->check($this->data, $this->getUserId(), null);
		if (!$rules->isSuccess())
		{
			return $rules;
		}

		$files = self::service(TodoFileStorage::class);
		$newFileIds = [];
		$uploadTokens = $this->data->has(TodoActivityData::FILES)
			? (array)$this->data->getFiles()?->getUploadTokens()
			: []
		;
		if ($uploadTokens !== [])
		{
			$stored = $files->store($this->routeEntityTypeId, $ownerId, null, $uploadTokens);
			if (!$stored->isSuccess())
			{
				return self::answerOf($stored);
			}

			$newFileIds = (array)($stored->getData()['ids'] ?? []);
		}

		$input = self::service(TodoWriteAssembler::class)->assemble(
			$this->data,
			null,
			null,
			$this->routeEntityTypeId,
			$this->getUserId(),
			$newFileIds,
		);

		$context = $this->contextOf($input);
		$room = self::service(TodoMeetingRoomCheck::class)->check($input, $context, null, 0, '');
		if (!$room->isSuccess())
		{
			$files->discard($this->routeEntityTypeId, $ownerId, $newFileIds);

			return $room;
		}

		$serviceResult = $this->lifecycleService()->add($input->activity, $context);
		$activityId = LegacyOutputMapper::activityIdOf($serviceResult);
		if ($activityId === null)
		{
			$files->discard($this->routeEntityTypeId, $ownerId, $newFileIds);

			return self::answerOf($serviceResult);
		}

		$this->notifyResponsible($activityId, $ownerId, $input);

		return (new Result())->setData([self::DATA_ID => $activityId]);
	}

	/**
	 * Whether the user may bind a to-do to the owner and to every binding of the write.
	 */
	private function canChangeParents(int $ownerId): bool
	{
		$access = $this->accessTo(0);

		$parents = [[$this->routeEntityTypeId, $ownerId]];
		if ($this->data->has(TodoActivityData::BINDINGS))
		{
			array_push($parents, ...(array)$this->data->getBindings());
		}

		foreach ($parents as [$entityTypeId, $entityId])
		{
			if (!$this->canChangeParent($access, (int)$entityTypeId, (int)$entityId))
			{
				return false;
			}
		}

		return true;
	}

	private function contextOf(TodoWriteInput $input): ActivityOperationContext
	{
		return new ActivityOperationContext(
			$input->payload,
			$input->transit,
			currentUserId: $this->getUserId(),
			skipCurrentCalendarEvent: $input->skipCurrentCalendarEvent,
			scope: $this->getScope(),
			entrySource: ActivityOperationContext::ENTRY_SOURCE_PUBLIC_COMMAND,
			checkPermissions: true,
			calendarInput: $input->calendarInput,
		);
	}

	/**
	 * Tells the responsible the user named that the to-do is theirs, as the legacy editor does: the pipeline
	 * notifies about calls and meetings alone.
	 */
	private function notifyResponsible(int $activityId, int $ownerId, TodoWriteInput $input): void
	{
		$responsibleId = (int)$input->activity->getResponsibleId();
		if (!$this->data->has(TodoActivityData::ASSIGNED_BY_ID) || $responsibleId === $this->getUserId())
		{
			return;
		}

		$todo = (new ToDo(new ItemIdentifier($this->routeEntityTypeId, $ownerId), new LegacyToDoProvider()))
			->setId($activityId)
			->setSubject((string)$input->activity->getSubject())
			->setResponsibleId($responsibleId)
		;

		(new ToDoResponsibleNotification($todo, new ProcessToDoActivityResponsible($this->routeEntityTypeId)))
			->sendWhenAdd($responsibleId, $this->getUserId())
		;
	}

	/**
	 * The instance the locator holds, a new one otherwise: the rules remember the users they asked about, so they
	 * are not kept for the rest of the process.
	 *
	 * @template T
	 * @param class-string<T> $className
	 * @return T
	 */
	private static function service(string $className): object
	{
		$locator = ServiceLocator::getInstance();

		return $locator->has($className) ? $locator->get($className) : new $className();
	}
}
