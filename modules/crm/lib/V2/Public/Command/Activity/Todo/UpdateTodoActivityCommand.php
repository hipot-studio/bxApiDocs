<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity\Todo;

use Bitrix\Crm\Activity\Entity\ToDo;
use Bitrix\Crm\Activity\Provider\ToDo\ToDo as LegacyToDoProvider;
use Bitrix\Crm\Entity\MessageBuilder\ProcessToDoActivityResponsible;
use Bitrix\Crm\Integration\Im\ProcessEntity\ToDoResponsibleNotification;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Internal\Access\Activity\Operation;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityStorageElement;
use Bitrix\Crm\V2\Internal\Entity\Activity\ProviderPayload;
use Bitrix\Crm\V2\Internal\Entity\Activity\StorageFieldTransit;
use Bitrix\Crm\V2\Internal\Integration\Calendar\CalendarEventEditAccess;
use Bitrix\Crm\V2\Internal\Integration\Disk\TodoFileStorage;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityRepository;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityRepositoryInterface;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityStorageElementRepository;
use Bitrix\Crm\V2\Internal\Service\Activity\ActivityOperationContext;
use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Native\ToDoProvider;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoMeetingRoomCheck;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoWriteAssembler;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoWriteInput;
use Bitrix\Crm\V2\Internal\Service\Activity\Todo\TodoWriteRules;
use Bitrix\Crm\V2\Public\Command\Activity\AbstractActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\ActivityCommandError;
use Bitrix\Crm\V2\Public\Command\Item\Scope;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Changes a to-do of a CRM object through the pipeline of an activity, whatever the position of
 * `Feature_ActivityV2`: the fields the write names, and nothing else.
 *
 * The user needs the right to change the to-do even when the write names no field, and the to-do has to be bound to
 * an object of the type of the route; otherwise the to-do is {@see ActivityCommandError::NOT_FOUND}. A completed
 * to-do is not changed at all ({@see ActivityCommandError::COMPLETED}). Each parent the bindings of the write add or
 * take off has to be one the user may change, and the bindings may not leave the type of the route.
 *
 * FILES. The uploaded files are moved into the hidden storage of the owner of the write: the `ownerId` it names,
 * otherwise the first object of the type of the route the to-do is bound to. Upload tokens are expected to be issued
 * for that owner and the to-do. The files the write takes off are removed once the to-do is stored, the new ones of
 * a write that failed - right away.
 *
 * CALENDAR. Without the right on the calendar event of the to-do, the deadline - the date of the event - is not
 * moved ({@see ActivityCommandError::ACCESS_DENIED}), and a write that keeps it changes the to-do but not the event.
 */
final class UpdateTodoActivityCommand extends AbstractActivityCommand
{
	private const COLUMN_CALENDAR_EVENT_ID = 'CALENDAR_EVENT_ID';

	private const COLUMN_LOCATION = 'LOCATION';

	/**
	 * @param int $routeEntityTypeId the type of the object the to-do is changed in.
	 */
	public function __construct(
		private readonly int $activityId,
		private readonly TodoActivityData $data,
		int $userId,
		private readonly int $routeEntityTypeId,
	)
	{
		parent::__construct($userId);
	}

	protected function execute(): Result
	{
		$access = $this->accessTo($this->activityId);
		if (
			!$access->can($this->getUserId(), $this->activityId, Operation::Update)
			|| !$this->isBoundToType($this->activityId, $this->routeEntityTypeId)
		)
		{
			return self::refusal(ActivityCommandError::NOT_FOUND);
		}

		$state = (new ActivityRepository())->getStateById($this->activityId);
		$current = $state[ActivityRepositoryInterface::STATE_ACTIVITY] ?? null;
		if (!$current instanceof Activity || $current->getProviderId() !== ToDoProvider::ID)
		{
			return self::refusal(ActivityCommandError::NOT_FOUND);
		}

		if ($current->isCompleted())
		{
			return self::refusal(ActivityCommandError::COMPLETED);
		}

		$currentBindings = $access->getBindings($this->activityId);
		$bindings = $this->checkBindings($currentBindings);
		if (!$bindings->isSuccess())
		{
			return $bindings;
		}

		$owner = $this->checkOwner($currentBindings);
		if (!$owner->isSuccess())
		{
			return $owner;
		}

		$storedFileIds = (new ActivityStorageElementRepository())->getElementIds($this->activityId);
		$current->setFiles(...array_map(static fn(int $id) => new ActivityStorageElement($id), $storedFileIds));

		$payload = $state[ActivityRepositoryInterface::STATE_PAYLOAD] ?? null;
		$payload = $payload instanceof ProviderPayload ? $payload : null;
		$storedSettings = $payload?->has(ProviderPayload::settings) ? $payload->get(ProviderPayload::settings) : [];
		$storedSettings = is_array($storedSettings) ? $storedSettings : [];
		$transit = $state[ActivityRepositoryInterface::STATE_TRANSIT] ?? null;
		$transit = $transit instanceof StorageFieldTransit ? $transit : null;
		$storedLocation = $transit?->has(self::COLUMN_LOCATION) ? (string)$transit->get(self::COLUMN_LOCATION) : '';

		$rules = self::service(TodoWriteRules::class)->check(
			$this->data,
			$this->getUserId(),
			$current,
			$storedSettings,
			$storedLocation,
		);
		if (!$rules->isSuccess())
		{
			return $rules;
		}

		$ownerId = $this->fileOwnerIdOf($currentBindings);
		$files = self::service(TodoFileStorage::class);
		$newFileIds = [];
		$uploadTokens = $this->data->has(TodoActivityData::FILES)
			? (array)$this->data->getFiles()?->getUploadTokens()
			: []
		;
		if ($uploadTokens !== [])
		{
			$stored = $files->store($this->routeEntityTypeId, $ownerId, $this->activityId, $uploadTokens);
			if (!$stored->isSuccess())
			{
				return self::answerOf($stored);
			}

			$newFileIds = (array)($stored->getData()['ids'] ?? []);
		}

		$eventId = $transit?->has(self::COLUMN_CALENDAR_EVENT_ID)
			? (int)$transit->get(self::COLUMN_CALENDAR_EVENT_ID)
			: 0
		;
		$input = self::service(TodoWriteAssembler::class)->assemble(
			$this->data,
			$current,
			$payload,
			$this->routeEntityTypeId,
			$this->getUserId(),
			$newFileIds,
			$eventId,
		);

		if ($eventId > 0)
		{
			// The bound event is synchronized whatever the write names, as the legacy save hands it over.
			$input->transit->set(self::COLUMN_CALENDAR_EVENT_ID, $eventId);
			$this->keepThePlaceOfTheEvent($input, $storedSettings, $storedLocation);
		}

		$skipCalendarEvent = false;
		if ($eventId > 0 && $this->getScope() !== Scope::Automation && !$this->canEditEvent($eventId))
		{
			if ($this->isDeadlineChanged($current))
			{
				$files->discard($this->routeEntityTypeId, $ownerId, $newFileIds);

				return self::refusal(ActivityCommandError::ACCESS_DENIED);
			}

			$skipCalendarEvent = true;
		}

		$context = $this->contextOf($input, $skipCalendarEvent);
		$room = self::service(TodoMeetingRoomCheck::class)->check($input, $context, $current, $eventId, $storedLocation);
		if (!$room->isSuccess())
		{
			$files->discard($this->routeEntityTypeId, $ownerId, $newFileIds);

			return $room;
		}

		$serviceResult = $this->lifecycleService()->update($this->activityId, $input->activity, $context);
		if (!$serviceResult->isSuccess())
		{
			$files->discard($this->routeEntityTypeId, $ownerId, $newFileIds);

			return self::answerOf($serviceResult);
		}

		if ($this->data->has(TodoActivityData::FILES))
		{
			$keptIds = array_map(
				static fn(ActivityStorageElement $file): int => $file->getElementId(),
				(array)$input->activity->getFiles(),
			);
			$files->discard($this->routeEntityTypeId, $ownerId, array_diff($storedFileIds, $keptIds));
		}

		$this->notifyResponsible($current, $ownerId, $input);

		return new Result();
	}

	/**
	 * The bindings of the write: each parent it adds or takes off is one the user may change, and one object of the
	 * type of the route stays.
	 *
	 * @param ActivityBinding[] $currentBindings
	 */
	private function checkBindings(array $currentBindings): Result
	{
		if (!$this->data->has(TodoActivityData::BINDINGS))
		{
			return new Result();
		}

		$current = [];
		foreach ($currentBindings as $binding)
		{
			$current[$binding->getOwnerType()->getId() . '_' . $binding->getOwnerId()] = [
				$binding->getOwnerType()->getId(),
				$binding->getOwnerId(),
			];
		}

		$planned = [];
		foreach ((array)$this->data->getBindings() as [$entityTypeId, $entityId])
		{
			$planned[(int)$entityTypeId . '_' . (int)$entityId] = [(int)$entityTypeId, (int)$entityId];
		}

		$access = $this->accessTo(0);
		$changed = array_merge(array_diff_key($planned, $current), array_diff_key($current, $planned));
		foreach ($changed as [$entityTypeId, $entityId])
		{
			if (!$this->canChangeParent($access, $entityTypeId, $entityId))
			{
				return self::refusal(ActivityCommandError::PARENT_ACCESS_DENIED);
			}
		}

		foreach ($planned as [$entityTypeId])
		{
			if ($entityTypeId === $this->routeEntityTypeId)
			{
				return new Result();
			}
		}

		return (new Result())->addError(new Error(
			(string)Loc::getMessage('CRM_TODO_UPDATE_COMMAND_ERROR_ROUTE_BINDING_REQUIRED'),
			ActivityCommandError::INVALID_FIELD,
			[TodoWriteRules::ERROR_FIELD => TodoActivityData::BINDINGS],
		));
	}

	/**
	 * The owner the write names is one of the objects of the type of the route the to-do is bound to, now or by
	 * the bindings of the write: its storage keeps the files and its card is what the responsible is told about.
	 *
	 * @param ActivityBinding[] $currentBindings
	 */
	private function checkOwner(array $currentBindings): Result
	{
		if (!$this->data->has(TodoActivityData::OWNER_ID))
		{
			return new Result();
		}

		$ownerId = (int)$this->data->getOwnerId();
		foreach ($currentBindings as $binding)
		{
			if ($binding->getOwnerType()->getId() === $this->routeEntityTypeId && $binding->getOwnerId() === $ownerId)
			{
				return new Result();
			}
		}

		$planned = $this->data->has(TodoActivityData::BINDINGS) ? (array)$this->data->getBindings() : [];
		foreach ($planned as [$entityTypeId, $entityId])
		{
			if ((int)$entityTypeId === $this->routeEntityTypeId && (int)$entityId === $ownerId)
			{
				return new Result();
			}
		}

		return (new Result())->addError(new Error(
			(string)Loc::getMessage('CRM_TODO_UPDATE_COMMAND_ERROR_OWNER_NOT_BOUND'),
			ActivityCommandError::INVALID_FIELD,
			[TodoWriteRules::ERROR_FIELD => TodoActivityData::OWNER_ID],
		));
	}

	/**
	 * The owner whose hidden storage keeps the files of the write.
	 *
	 * @param ActivityBinding[] $currentBindings
	 */
	private function fileOwnerIdOf(array $currentBindings): int
	{
		$ownerId = $this->data->has(TodoActivityData::OWNER_ID) ? (int)$this->data->getOwnerId() : 0;
		if ($ownerId > 0)
		{
			return $ownerId;
		}

		foreach ($currentBindings as $binding)
		{
			if ($binding->getOwnerType()->getId() === $this->routeEntityTypeId)
			{
				return $binding->getOwnerId();
			}
		}

		return 0;
	}

	/**
	 * The event is saved with the place the write hands over and loses the one it does not, so a write naming neither
	 * the address nor the place of the calendar hands over the stored one, as the legacy editor sends it back.
	 *
	 * @param array<string, mixed> $storedSettings
	 */
	private function keepThePlaceOfTheEvent(TodoWriteInput $input, array $storedSettings, string $storedLocation): void
	{
		$calendar = $this->data->has(TodoActivityData::CALENDAR) ? $this->data->getCalendar() : null;
		if ($this->data->has(TodoActivityData::ADDRESS) || $calendar?->has(TodoCalendarData::LOCATION_ID))
		{
			return;
		}

		$address = (string)($storedSettings[TodoWriteAssembler::SETTING_ADDRESS] ?? '');
		if ($address !== '')
		{
			if (!$input->payload->has(ProviderPayload::settings))
			{
				$input->payload->set(ProviderPayload::settings, $storedSettings);
			}

			return;
		}

		if ($storedLocation !== '' && !$input->transit->has(self::COLUMN_LOCATION))
		{
			$input->transit->set(self::COLUMN_LOCATION, $storedLocation);
		}
	}

	private function canEditEvent(int $eventId): bool
	{
		return self::service(CalendarEventEditAccess::class)->canChangeDeadline($this->getUserId(), $eventId);
	}

	/**
	 * Whether the write moves the deadline of the to-do, which is the date of its calendar event.
	 */
	private function isDeadlineChanged(Activity $current): bool
	{
		if (!$this->data->has(TodoActivityData::DEADLINE_TIME))
		{
			return false;
		}

		$written = $this->data->getDeadlineTime();
		$stored = $current->getDeadline() ?? $current->getStartTime();

		return $written?->getTimestamp() !== $stored?->getTimestamp();
	}

	private function contextOf(TodoWriteInput $input, bool $skipCalendarEvent): ActivityOperationContext
	{
		return new ActivityOperationContext(
			$input->payload,
			$input->transit,
			currentUserId: $this->getUserId(),
			skipCurrentCalendarEvent: $input->skipCurrentCalendarEvent,
			scope: $this->getScope(),
			skipCalendarEvent: $skipCalendarEvent,
			entrySource: ActivityOperationContext::ENTRY_SOURCE_PUBLIC_COMMAND,
			checkPermissions: true,
			calendarInput: $input->calendarInput,
		);
	}

	/**
	 * Tells the new responsible that the to-do is theirs and the previous one that it is not, as the legacy editor
	 * does: the pipeline notifies about calls and meetings alone.
	 */
	private function notifyResponsible(Activity $current, int $ownerId, TodoWriteInput $input): void
	{
		$previousId = (int)$current->getResponsibleId();
		$responsibleId = (int)$input->activity->getResponsibleId();
		if (!$this->data->has(TodoActivityData::ASSIGNED_BY_ID) || $responsibleId === $previousId)
		{
			return;
		}

		$subject = $input->activity->getSubject() ?? $current->getSubject();
		$todo = (new ToDo(new ItemIdentifier($this->routeEntityTypeId, $ownerId), new LegacyToDoProvider()))
			->setId($this->activityId)
			->setSubject((string)$subject)
			->setResponsibleId($responsibleId)
		;

		(new ToDoResponsibleNotification($todo, new ProcessToDoActivityResponsible($this->routeEntityTypeId)))
			->sendWhenUpdate($responsibleId, $previousId, $this->getUserId())
		;
	}

	/**
	 * The instance the locator holds, a new one otherwise, see {@see AddTodoActivityCommand}.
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
