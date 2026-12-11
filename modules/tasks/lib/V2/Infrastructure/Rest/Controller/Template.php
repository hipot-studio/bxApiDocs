<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Request\AddRequest;
use Bitrix\Rest\V3\Interaction\Request\DeleteRequest;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\UpdateRequest;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Interaction\Response\UpdateResponse;
use Bitrix\Rest\V3\Structure\FieldsStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\TemplateDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\TemplateListRequestMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TemplateDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\FieldNotSupportedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\PermissionsRestrictedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\ListRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Service\TaskRightService;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Add;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Delete;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Read;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Update;
use Bitrix\Tasks\V2\Internal\Access\Task\Permission\Read as TaskRead;
use Bitrix\Tasks\V2\Internal\Entity\TaskCollection;
use Bitrix\Tasks\V2\Internal\Entity\Task as TaskEntity;
use Bitrix\Tasks\V2\Internal\Entity\Template as TemplateEntity;
use Bitrix\Tasks\V2\Internal\Exception\Template\ChangeRightsDeniedException;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Repository\Task\Select as TaskSelect;
use Bitrix\Tasks\V2\Internal\Repository\TaskReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Repository\Template\RelatedTaskTemplateRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\TariffService;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Add\Config\AddConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Copy\Config\CopyConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Delete\Config\DeleteConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Author\AuthorAssignmentSubject;
use Bitrix\Tasks\V2\Public\Command\Template\AddTemplateCommand;
use Bitrix\Tasks\V2\Public\Command\Template\Copy\CopyTemplateCommand;
use Bitrix\Tasks\V2\Public\Command\Template\DeleteTemplateCommand;
use Bitrix\Tasks\V2\Public\Command\Template\UpdateTemplateCommand;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\TemplateParams;
use Bitrix\Tasks\V2\Public\Provider\Template\TemplateProvider;

#[DtoType(TemplateDto::class)]
class Template extends RestController
{
	private const UNSUPPORTED_GET_FIELDS = [
		'parent',
		'templateChildrenCount',
		'subTemplateIds',
	];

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

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_GET_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function getAction(
		GetRequest $request,
		TemplateProvider $templateProvider,
		TemplateDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): GetResponse
	{
		$templateId = $this->assertId($request->id);
		$accessChecker->assertExists($templateId);

		if (!(new Read())->check(TemplateEntity::mapFromId($templateId), $this->context))
		{
			throw new AccessDeniedException();
		}

		$this->checkSelectIsSupported($request->select);

		$template = $this->readTemplate($templateId, $templateProvider, $request);
		$template = $this->loadTaskRelation($template, $request);

		return new GetResponse($mapper->mapByTemplateAndRequest($template, $request));
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_LIST_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_LIST_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function listAction(
		ListRequest $request,
		TemplateProvider $templateProvider,
		TemplateDtoMapper $mapper,
	): ListResponse
	{
		$templates = $templateProvider->getList(
			TemplateListRequestMapper::mapToListParams($request, $this->userId),
		);

		return new ListResponse(
			$mapper->mapTemplateList($templates, $request, TemplateDtoMapper::DEFAULT_LIST_FIELDS),
		);
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_ADD_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_ADD_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function addAction(
		AddRequest $request,
		TemplateProvider $templateProvider,
		TemplateDtoMapper $mapper,
		TariffService $tariffService,
	): GetResponse
	{
		/** @var TemplateDto $templateDto */
		$templateDto = $request->fields->convertToDto((RequiredGroup::Add)->value);
		$this->assertCanReadRequestedRelatedTasks($request->fields, $templateDto);
		$template = $mapper->getTemplateByDto($templateDto);

		if (!(new Add())->check($template, $this->context))
		{
			throw new AccessDeniedException();
		}

		$this->checkPermissionsAreManageable($request->fields, $tariffService);

		try
		{
			/** @var Result $result */
			$result = (new AddTemplateCommand(
				template: $template,
				config: new AddConfig(
					userId: $this->userId,
					authorSubject: AuthorAssignmentSubject::fromAuthenticatedUser(),
				),
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result);

		$created = $this->readTemplate((int)$result->getId(), $templateProvider);

		return new GetResponse($mapper->mapByTemplateAndRequest($created));
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_UPDATE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_UPDATE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function updateAction(
		UpdateRequest $request,
		TemplateDtoMapper $mapper,
		TariffService $tariffService,
		TemplateAccessChecker $accessChecker,
	): UpdateResponse
	{
		if ($request->id === null)
		{
			throw new RequiredFieldInRequestException('id');
		}

		$templateId = $this->assertId($request->id);
		$accessChecker->assertExists($templateId);

		/** @var TemplateDto $templateDto */
		$templateDto = $request->fields->convertToDto((RequiredGroup::Update)->value);
		$templateDto->id = $templateId;
		$this->assertCanReadRequestedRelatedTasks($request->fields, $templateDto);
		$this->keepUnreadableRelatedTasks($templateId, $request->fields, $templateDto);
		$template = $mapper->getTemplateByDto($templateDto);

		if (!(new Update())->check($template, $this->context))
		{
			throw new AccessDeniedException();
		}

		$this->checkPermissionsAreManageable($request->fields, $tariffService);

		try
		{
			/** @var Result $result */
			$result = (new UpdateTemplateCommand(
				template: $template,
				config: new UpdateConfig(
					userId: $this->userId,
					authorSubject: AuthorAssignmentSubject::fromAuthenticatedUser(),
				),
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new UpdateResponse(true);
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_DELETE_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_DELETE_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function deleteAction(DeleteRequest $request, TemplateAccessChecker $accessChecker): DeleteResponse
	{
		if ($request->id === null)
		{
			throw new RequiredFieldInRequestException('id');
		}

		$templateId = $this->assertId($request->id);
		$accessChecker->assertExists($templateId);

		if (!(new Delete())->check(TemplateEntity::mapFromId($templateId), $this->context))
		{
			throw new AccessDeniedException();
		}

		try
		{
			/** @var Result $result */
			$result = (new DeleteTemplateCommand(
				templateId: $templateId,
				config: new DeleteConfig(userId: $this->userId),
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new DeleteResponse();
	}

	#[Idempotent]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_COPY_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_COPY_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function copyAction(
		int $id,
		TemplateProvider $templateProvider,
		TemplateDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): GetResponse
	{
		$accessChecker->assertExists($id);

		if (!(new Read())->check(TemplateEntity::mapFromId($id), $this->context))
		{
			throw new AccessDeniedException();
		}

		$source = $templateProvider->get(
			new TemplateParams(
				templateId: $id,
				userId: $this->userId,
				checkTemplateAccess: false,
			),
		);

		if ($source === null)
		{
			throw new NotFoundException($id);
		}

		$source = $source->cloneWith(['task' => null, 'taskId' => null]);

		if (!(new Add())->check($source, $this->context))
		{
			throw new AccessDeniedException();
		}

		try
		{
			/** @var Result $result */
			$result = (new CopyTemplateCommand(
				templateData: $source,
				config: new CopyConfig(
					userId: $this->userId,
					authorSubject: AuthorAssignmentSubject::fromAuthenticatedUser(),
				),
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $id);

		$copy = $this->readTemplate((int)$result->getId(), $templateProvider);

		return new GetResponse($mapper->mapByTemplateAndRequest($copy));
	}

	/**
	 * @throws NotFoundException
	 */
	private function readTemplate(
		int $templateId,
		TemplateProvider $templateProvider,
		?GetRequest $request = null,
	): TemplateEntity
	{
		$requested = $this->getRequestedFields($request?->select);
		if ($request !== null && $requested === [])
		{
			$requested = TemplateDtoMapper::DEFAULT_DIRECT_FIELDS;
		}

		$template = $templateProvider->get($this->buildTemplateParams($templateId, $requested, $request));
		if ($template === null)
		{
			throw new NotFoundException($templateId);
		}

		return $template;
	}

	private function buildTemplateParams(int $templateId, array $requested, ?GetRequest $request): TemplateParams
	{
		return new TemplateParams(
			templateId: $templateId,
			userId: $this->userId,
			group: $request?->getRelation('group') !== null,
			members: (
				$this->isRequested(
					$requested,
					'creatorId',
					'responsibleId',
					'responsibleLastName',
					'responsibleCollection',
					'accomplices',
					'auditors',
				)
				|| $request?->getRelation('creator') !== null
			),
			checkLists: $this->isRequested($requested, 'checklist'),
			crm: $this->isRequested($requested, 'crmItemIds'),
			tags: $this->isRequested($requested, 'tags'),
			subTemplates: false,
			userFields: (
				$this->isRequested($requested, 'fileIds')
				|| $request?->getRelation('userFields') !== null
			),
			relatedTasks: $this->isRequested($requested, 'dependsOn'),
			permissions: $this->isRequested($requested, 'permissions'),
			parent: $this->isRequested($requested, 'parentId', 'baseTemplateId'),
			checkTemplateAccess: false,
			params: $this->isRequested($requested, 'requireResult', 'checklistAutonumbering'),
		);
	}

	private function loadTaskRelation(
		TemplateEntity $template,
		GetRequest $request,
	): TemplateEntity
	{
		if ($request->getRelation('task') === null)
		{
			return $template;
		}

		$taskId = (int)($template->taskId ?? $template->task?->id);
		$task = null;
		if (
			$taskId > 0
			&& (new TaskRead())->check(new TaskEntity(id: $taskId), $this->context)
		)
		{
			/** @var TaskReadRepositoryInterface $taskReadRepository */
			$taskReadRepository = Container::getInstance()->get(TaskReadRepositoryInterface::class);
			$task = $taskReadRepository->getById($taskId, new TaskSelect());
		}

		return $template->cloneWith(['task' => $task]);
	}

	/**
	 * @throws FieldNotSupportedException
	 */
	private function checkSelectIsSupported(?SelectStructure $select): void
	{
		TemplateDtoMapper::checkNestedSelectIsSupported($select);

		foreach ($this->getRequestedFields($select) as $field)
		{
			if (in_array($field, self::UNSUPPORTED_GET_FIELDS, true))
			{
				throw new FieldNotSupportedException($field);
			}
		}
	}

	/**
	 * @throws PermissionsRestrictedException
	 */
	private function checkPermissionsAreManageable(FieldsStructure $fields, TariffService $tariffService): void
	{
		if (
			array_key_exists('permissions', $fields->getItems())
			&& !$tariffService->canManageTemplatePermissions()
		)
		{
			throw new PermissionsRestrictedException();
		}
	}

	private function assertCanReadRelatedTasks(?array $taskIds): void
	{
		if ($taskIds === null || $taskIds === [])
		{
			return;
		}

		if (count($taskIds) > 50)
		{
			throw new InvalidRequestFieldTypeException('dependsOn', 'array');
		}

		foreach ($taskIds as $taskId)
		{
			if (!is_int($taskId) || $taskId <= 0)
			{
				throw new InvalidRequestFieldTypeException('dependsOn', 'integer');
			}
		}

		if (!(new TaskRead())->check(TaskCollection::mapFromIds($taskIds), $this->context))
		{
			throw new AccessDeniedException();
		}
	}

	private function assertCanReadRequestedRelatedTasks(FieldsStructure $fields, TemplateDto $templateDto): void
	{
		if (!array_key_exists('dependsOn', $fields->getItems()))
		{
			return;
		}

		$this->assertCanReadRelatedTasks($templateDto->dependsOn);
	}

	private function keepUnreadableRelatedTasks(
		int $templateId,
		FieldsStructure $fields,
		TemplateDto $templateDto,
	): void
	{
		if (!array_key_exists('dependsOn', $fields->getItems()) || !is_array($templateDto->dependsOn))
		{
			return;
		}

		$container = Container::getInstance();
		$storedTaskIds = $container
			->get(RelatedTaskTemplateRepositoryInterface::class)
			->getRelatedTaskIds($templateId)
		;
		$unreadableTaskIds = array_diff(
			$storedTaskIds,
			$container->get(TaskRightService::class)->filterReadable($this->userId, $storedTaskIds),
		);

		$templateDto->dependsOn = array_values(array_unique([...$templateDto->dependsOn, ...$unreadableTaskIds]));
	}

	private function assertId(?string $id): int
	{
		if ($id === null || $id === '')
		{
			throw new RequiredFieldInRequestException('id');
		}

		if (preg_match('/^[0-9]+$/D', $id) !== 1 || $id === '0' || $id[0] === '0')
		{
			throw new InvalidRequestFieldTypeException('id', 'integer');
		}

		return (int)$id;
	}

	/**
	 * @throws TemplateRestException
	 * @throws AccessDeniedException
	 * @throws DtoValidationException
	 */
	private function checkCommandResult(Result $result, int|string $entityId = 0): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === ChangeRightsDeniedException::ERROR_CODE)
			{
				throw new AccessDeniedException();
			}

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

	/**
	 * @return string[]
	 */
	private function getRequestedFields(?SelectStructure $select): array
	{
		if ($select === null)
		{
			return [];
		}

		$fields = [];
		foreach ($select->getStructuredList() as $field => $value)
		{
			$name = is_string($field) ? $field : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return $fields;
	}

	private function isRequested(array $requested, string ...$fields): bool
	{
		return $requested === [] || array_intersect($fields, $requested) !== [];
	}
}
