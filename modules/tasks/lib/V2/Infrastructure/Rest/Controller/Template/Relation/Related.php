<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template\Relation;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\AutoWire\Parameter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template\Relation\RelatedTaskDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TaskDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\FieldNotSupportedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\Relation\Related\ListRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Task\Permission\Read as TaskRead;
use Bitrix\Tasks\V2\Internal\Entity\TaskCollection;
use Bitrix\Tasks\V2\Internal\Repository\Template\RelatedTaskTemplateRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\Relation\AddRelatedTaskTemplatesCommand;
use Bitrix\Tasks\V2\Public\Command\Template\Relation\DeleteRelatedTaskTemplatesCommand;
use Bitrix\Tasks\V2\Public\Provider\Params\Relation\RelationTaskByIdsParams;
use Bitrix\Tasks\V2\Public\Provider\Params\Relation\RelationTaskParams;
use Bitrix\Tasks\V2\Public\Provider\Params\Relation\RelationTaskSelect;
use Bitrix\Tasks\V2\Public\Provider\Relation\RelatedTaskTemplateProvider;

#[DtoType(TaskDto::class)]
class Related extends RestController
{
	private const IDS_LIMIT = 50;

	protected ?Context $context = null;

	protected int $userId;

	protected function init(): void
	{
		$this->userId = (int)CurrentUser::get()->getId();
		$this->context = new Context($this->userId);

		parent::init();
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IsEnabledFilter(),
		];
	}

	public function getAutoWiredParameters(): array
	{
		return [
			...parent::getAutoWiredParameters(),
			new Parameter(
				RelatedTaskTemplateRepositoryInterface::class,
				fn () => ServiceLocator::getInstance()->get(RelatedTaskTemplateRepositoryInterface::class),
			),
		];
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_LIST_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_LIST_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function listAction(
		ListRequest $request,
		RelatedTaskTemplateProvider $provider,
		RelatedTaskDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$accessChecker->assertCanRead($request->templateId, $this->context);
		$this->assertListControlsAreSupported($request);
		$pagination = $this->getPagination($request->pagination);
		$tasks = $provider->getTasks(new RelationTaskParams(
			userId: $this->userId,
			taskId: 0,
			templateId: $request->templateId,
			pager: new Pager($pagination->getLimit(), $pagination->getOffset()),
			select: $this->buildSelect($request),
			checkRootAccess: false,
			withSubTasks: false,
		));

		return new ListResponse($mapper->mapToDtoCollection($tasks, $request));
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_LIST_BY_IDS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_LIST_BY_IDS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function listByIdsAction(
		int $templateId,
		array $taskIds,
		RelatedTaskTemplateProvider $provider,
		RelatedTaskDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
		RelatedTaskTemplateRepositoryInterface $repository,
	): ListResponse
	{
		$accessChecker->assertCanRead($templateId, $this->context);
		$this->assertTaskIds($taskIds);

		$relatedIds = $repository->getRelatedTaskIds($templateId);
		$taskIds = array_values(array_intersect($taskIds, $relatedIds));
		$tasks = $provider->getTasksByIds(new RelationTaskByIdsParams(
			taskIds: $taskIds,
			userId: $this->userId,
			withSubTasks: false,
		));

		return new ListResponse($mapper->mapToDtoCollection($tasks));
	}

	#[Idempotent]
	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_ADD_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_ADD_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function addAction(
		int $templateId,
		array $taskIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanUpdate($templateId, $this->context);
		$this->assertCanReadTasks($taskIds);

		try
		{
			$result = (new AddRelatedTaskTemplatesCommand(
				templateId: $templateId,
				relatedTaskIds: $taskIds,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_DELETE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_RELATED_DELETE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function deleteAction(
		int $templateId,
		array $taskIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanUpdate($templateId, $this->context);
		$this->assertCanReadTasks($taskIds);

		try
		{
			$result = (new DeleteRelatedTaskTemplatesCommand(
				templateId: $templateId,
				relatedTaskIds: $taskIds,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
	}

	private function getPagination(?PaginationStructure $pagination): PaginationStructure
	{
		$pagination ??= PaginationStructure::create([]);
		if ($pagination->getLimit() < 1)
		{
			throw new InvalidPaginationException(['limit' => $pagination->getLimit()]);
		}

		if ($pagination->getOffset() < 0)
		{
			throw new InvalidPaginationException(['offset' => $pagination->getOffset()]);
		}

		return $pagination;
	}

	private function assertListControlsAreSupported(ListRequest $request): void
	{
		if ($request->filter !== null)
		{
			throw new FieldNotSupportedException('filter');
		}
		if ($request->order !== null)
		{
			throw new FieldNotSupportedException('order');
		}
	}

	private function buildSelect(ListRequest $request): ?RelationTaskSelect
	{
		if ($request->select === null)
		{
			return null;
		}

		$structured = $request->select->getStructuredList();
		if ($structured === [])
		{
			return null;
		}

		$fieldMap = [
			'id' => 'id',
			'title' => 'title',
			'responsibleId' => 'responsible',
			'responsible' => 'responsible',
			'deadline' => 'deadline',
			'status' => 'status',
			'groupId' => 'group',
			'group' => 'group',
			'allowsChangeDeadline' => 'allowChangeDeadline',
			'activity' => 'activityDate',
			'changed' => 'changedDate',
		];
		$select = ['id'];
		foreach ($structured as $field => $value)
		{
			$name = is_string($field) ? $field : $value;
			if (!is_string($name) || !array_key_exists($name, $fieldMap))
			{
				throw new FieldNotSupportedException((string)$name);
			}

			$select[] = $fieldMap[$name];
		}

		return new RelationTaskSelect(array_values(array_unique($select)));
	}

	private function assertCanReadTasks(array $taskIds): void
	{
		$this->assertTaskIds($taskIds);

		if (!(new TaskRead())->check(TaskCollection::mapFromIds($taskIds), $this->context))
		{
			throw new AccessDeniedException();
		}
	}

	private function assertTaskIds(array $taskIds): void
	{
		if ($taskIds === [])
		{
			throw new RequiredFieldInRequestException('taskIds');
		}

		if (count($taskIds) > self::IDS_LIMIT)
		{
			throw new InvalidRequestFieldTypeException('taskIds', 'array');
		}

		foreach ($taskIds as $taskId)
		{
			if (!is_int($taskId))
			{
				throw new InvalidRequestFieldTypeException('taskIds', 'integer');
			}
		}
	}

	private function checkCommandResult(Result $result, int $entityId): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			$exceptionClass = DomainExceptionMap::resolve($error->getCode());
			if ($exceptionClass === null)
			{
				continue;
			}

			throw match ($exceptionClass)
			{
				NotFoundException::class => new NotFoundException($entityId),
				default => new $exceptionClass(),
			};
		}

		throw new DtoValidationException($result->getErrors());
	}
}
