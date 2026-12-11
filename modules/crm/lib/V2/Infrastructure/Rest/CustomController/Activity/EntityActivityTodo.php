<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Crm\FileUploader\TodoActivityUploaderController;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\TodoActivityDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity\ActivityListRequestMapper;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Activity\TodoActivityMapper;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\ContextGetActivityRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\ContextListActivityRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\Todo\AddTodoActivityRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity\Todo\UpdateTodoActivityRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\ResponseMapper\Activity\ActivityReadingMapper;
use Bitrix\Crm\V2\Public\Command\Activity\AbstractActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\AddTodoActivityCommand;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\TodoActivityData;
use Bitrix\Crm\V2\Public\Command\Activity\Todo\UpdateTodoActivityCommand;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Activity\ActivityProvider;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListFilter;
use Bitrix\Crm\V2\Public\Provider\Activity\Param\ActivityListSort;
use Bitrix\Crm\V2\Public\Provider\Activity\TodoActivityProvider;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Realisation\FileDtoProcessor;
use Bitrix\Rest\V3\Schema\CheckEnabledProvider;

/**
 * `crm.{lead|deal|contact|company}.activity.todo.add|update|get|list` and the same of `crm.smartprocess<id>`: the
 * to-dos in the context of the entity type of the route, with the section of a to-do next to the fields of
 * `crm.<entity>.activity.get`.
 *
 * A write answers the to-do as `get` reads it right after. An activity of another provider is not found, as is one
 * bound to no object of the type. The type is the trusted one of the route and nothing else, as for
 * {@see EntityActivity}.
 *
 * Transport only: the rules and the write belong to {@see AddTodoActivityCommand} and
 * {@see UpdateTodoActivityCommand}, the reading to {@see TodoActivityProvider}. The transport uploads the new files
 * as temporary ones of {@see TodoActivityUploaderController}, the uploader the command stores them by, and removes
 * them when the command refuses.
 */
#[DtoType(TodoActivityDto::class)]
final class EntityActivityTodo extends AbstractActivityWriteController
{
	/** @var \Closure(int, int, int, string[]): Result */
	private \Closure $reader;

	/** @var \Closure(int, int, int, ActivityListFilter, ActivityListSort, Pager, string[]): Result */
	private \Closure $lister;

	/**
	 * @param (\Closure(AbstractActivityCommand $command): Result)|null $commandRunner as the parent takes it.
	 * @param (\Closure(int $userId, int $id, int $entityTypeId, string[] $select): Result)|null $reader reads one
	 *        to-do the way {@see TodoActivityProvider::getInContext()} does, which is what it is by default.
	 * @param (\Closure(int $userId, int $entityTypeId, int $ownerId, ActivityListFilter $filter,
	 *        ActivityListSort $sort, Pager $pager, string[] $select): Result)|null $lister reads a page of the
	 *        to-dos of a parent the way {@see TodoActivityProvider::listInContext()} does, which is what it is by
	 *        default.
	 */
	public function __construct(
		?Request $request = null,
		?CheckEnabledProvider $availability = null,
		?\Closure $commandRunner = null,
		?\Closure $reader = null,
		?\Closure $lister = null,
	)
	{
		parent::__construct($request, $availability, $commandRunner);

		$this->reader = $reader
			?? static fn(int $userId, int $id, int $entityTypeId, array $select): Result =>
				(new TodoActivityProvider($userId))->getInContext($id, $entityTypeId, $select)
		;
		$this->lister = $lister
			?? static fn(
				int $userId,
				int $entityTypeId,
				int $ownerId,
				ActivityListFilter $filter,
				ActivityListSort $sort,
				Pager $pager,
				array $select,
			): Result => (new TodoActivityProvider($userId))
				->listInContext($entityTypeId, $ownerId, $filter, $sort, $pager, $select)
		;
	}

	public static function isSupportedEntityTypeId(int $entityTypeId): bool
	{
		return
			in_array($entityTypeId, RouteBuilder::TODO_ENTITY_TYPE_IDS, true)
			|| EntityType::isPossibleSmartProcessTypeId($entityTypeId)
		;
	}

	/**
	 * Creates a to-do bound to the object `ownerId` of the type of the route and answers it whole.
	 */
	#[McpTool]
	public function addAction(
		AddTodoActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): GetResponse
	{
		$rawFields = $request->fields->getItems();
		$userId = (int)$currentUser->getId();
		$ownerId = (int)($rawFields[TodoActivityData::OWNER_ID] ?? 0);

		$id = $this->write(
			$rawFields,
			$entityType,
			$ownerId,
			null,
			static fn(TodoActivityData $data): AbstractActivityCommand =>
				new AddTodoActivityCommand($data, $userId, $entityType->getId()),
		)->getData()[AddTodoActivityCommand::DATA_ID];

		return new GetResponse($this->read($userId, (int)$id, $entityType, [], []));
	}

	/**
	 * Writes the fields the request carries into the to-do and answers it as the select asks. Empty fields change
	 * nothing, yet are checked as a change.
	 */
	#[McpTool]
	public function updateAction(
		UpdateTodoActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): GetResponse
	{
		$rawFields = $request->fields->getItems();
		$userId = (int)$currentUser->getId();
		$ownerId = (int)($rawFields[TodoActivityData::OWNER_ID] ?? 0);
		if ($ownerId <= 0 && TodoActivityMapper::hasUploads($rawFields))
		{
			$ownerId = $this->fileOwnerOf($userId, $request->id, $entityType);
			$rawFields[TodoActivityData::OWNER_ID] = $ownerId;
		}

		$this->write(
			$rawFields,
			$entityType,
			$ownerId,
			$request->id,
			static fn(TodoActivityData $data): AbstractActivityCommand =>
				new UpdateTodoActivityCommand($request->id, $data, $userId, $entityType->getId()),
		);

		return new GetResponse($this->read(
			$userId,
			$request->id,
			$entityType,
			ActivityReadingMapper::selectedNames($request->select),
			ActivityReadingMapper::nestedNames($request->select),
		));
	}

	/**
	 * One to-do bound to at least one object of the type of the route. A to-do that does not exist, one the user
	 * may not read, one bound to no object of the type and an activity of another provider get one answer, the
	 * standard not found of REST.
	 */
	#[McpTool]
	public function getAction(
		ContextGetActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): GetResponse
	{
		return new GetResponse($this->read(
			(int)$currentUser->getId(),
			$request->id,
			$entityType,
			ActivityReadingMapper::selectedNames($request->select),
			ActivityReadingMapper::nestedNames($request->select),
		));
	}

	/**
	 * A page of the to-dos bound to the object of the type of the route the filter names by `ownerId`, as
	 * `crm.<entity>.activity.list` pages the activities, the other providers left out.
	 */
	#[McpTool]
	public function listAction(
		ContextListActivityRequest $request,
		CurrentUser $currentUser,
		EntityType $entityType,
	): ListResponse
	{
		$select = ActivityReadingMapper::selectedNames($request->select);
		$nested = ActivityReadingMapper::nestedNames($request->select);
		$mapper = new ActivityListRequestMapper();
		$ownerId = $request->filter->getOwnerId();
		$result = ($this->lister)(
			(int)$currentUser->getId(),
			$entityType->getId(),
			$ownerId,
			$mapper->mapContextFilter($request->filter),
			$mapper->mapSort($request->order),
			$mapper->mapPager($request->pagination),
			$select,
		);
		if (!$result->isSuccess())
		{
			throw ActivityReadingMapper::refusalOf($result, $ownerId);
		}

		$todoMapper = new TodoActivityMapper();
		$items = new DtoCollection(TodoActivityDto::class);
		foreach ($result->getData()[ActivityProvider::DATA_ITEMS] as $item)
		{
			$items->add($todoMapper->toDto(
				$item[ActivityProvider::DATA_ACTIVITY],
				$item[ActivityProvider::DATA_FILES],
				$item[TodoActivityProvider::DATA_SECTION] ?? null,
				$select,
				$nested,
			));
		}

		return new ListResponse($items);
	}

	protected function getMethodName(Action $action): string
	{
		$routeEntityTypeId = $this->getSourceParametersList()[0]['entityTypeId'] ?? null;
		$segment = is_int($routeEntityTypeId) && self::isSupportedEntityTypeId($routeEntityTypeId)
			? mb_strtolower((string)EntityType::fromId($routeEntityTypeId)->getCode()) . '.'
			: ''
		;

		return 'crm.' . $segment . 'activity.todo.' . mb_strtolower($action->getName());
	}

	/**
	 * Only the route names the type. Unlike the parent, a route without one does not fall back to the body:
	 * a type the client could name is a type it could substitute.
	 */
	protected function getEntityType(string $paramName = 'entityTypeId'): EntityType
	{
		$routeEntityTypeId = $this->getSourceParametersList()[0][$paramName] ?? null;
		if (!is_int($routeEntityTypeId) || !self::isSupportedEntityTypeId($routeEntityTypeId))
		{
			throw new EntityNotFoundException(is_int($routeEntityTypeId) ? $routeEntityTypeId : 0);
		}

		return EntityType::fromId($routeEntityTypeId);
	}

	/**
	 * Uploads the new files, runs the command and removes the uploads when it refuses: a stored upload is
	 * persistent already, and one left temporary would be made persistent by the processor.
	 *
	 * @param \Closure(TodoActivityData): AbstractActivityCommand $commandOf
	 */
	private function write(
		array $rawFields,
		EntityType $entityType,
		int $fileOwnerId,
		?int $activityId,
		\Closure $commandOf,
	): Result
	{
		$processor = new FileDtoProcessor(new TodoActivityUploaderController([
			'entityTypeId' => $entityType->getId(),
			'entityId' => $fileOwnerId,
			'activityId' => $activityId,
		]));
		$tokens = [];
		try
		{
			$data = (new TodoActivityMapper())->toData($rawFields, $processor);
			$tokens = $data->getFiles()?->getUploadTokens() ?? [];

			return $this->perform($commandOf($data), $activityId ?? 0);
		}
		catch (\Throwable $refusal)
		{
			if ($tokens !== [])
			{
				$processor->uploader->getPendingFiles($tokens)->remove();
			}

			throw $refusal;
		}
	}

	/**
	 * The object whose storage keeps the files a write uploads without naming `ownerId`: the first binding of the
	 * to-do to the type of the route, the object the command stores them for.
	 */
	private function fileOwnerOf(int $userId, int $id, EntityType $entityType): int
	{
		$result = ($this->reader)($userId, $id, $entityType->getId(), []);
		if (!$result->isSuccess())
		{
			throw ActivityReadingMapper::refusalOf($result, $id);
		}

		foreach ($result->getData()[ActivityProvider::DATA_ACTIVITY]->getBindings() ?? [] as $binding)
		{
			if ($binding->getOwnerType()->getId() === $entityType->getId())
			{
				return (int)$binding->getOwnerId();
			}
		}

		throw new EntityNotFoundException($id);
	}

	/**
	 * @param string[] $select
	 * @param array<string, string[]> $nested
	 */
	private function read(int $userId, int $id, EntityType $entityType, array $select, array $nested): TodoActivityDto
	{
		$result = ($this->reader)($userId, $id, $entityType->getId(), $select);
		if (!$result->isSuccess())
		{
			throw ActivityReadingMapper::refusalOf($result, $id);
		}

		$data = $result->getData();

		return (new TodoActivityMapper())->toDto(
			$data[ActivityProvider::DATA_ACTIVITY],
			$data[ActivityProvider::DATA_FILES],
			$data[TodoActivityProvider::DATA_SECTION] ?? null,
			$select,
			$nested,
		);
	}
}
