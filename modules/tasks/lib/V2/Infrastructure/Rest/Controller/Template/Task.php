<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\TaskDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TaskDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\Task\AddRequest;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\Task\GetRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\Template\Task\Add\Config\AddTaskConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Task\Add\TaskOverrideFieldPolicy;
use Bitrix\Tasks\V2\Public\Command\Template\Task\AddTaskCommand;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\Task\TemplateToTaskParams;
use Bitrix\Tasks\V2\Public\Provider\Template\Task\TemplateToTaskProvider;

#[DtoType(TaskDto::class)]
class Task extends RestController
{
	/**
	 * The template supplies title, creatorId and responsibleId, so this validation group does not require them.
	 */
	private const VALIDATION_GROUP = 'addFromTemplate';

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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_TASK_GETACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_TASK_GETACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function getAction(
		GetRequest $request,
		TemplateToTaskProvider $provider,
		TaskDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): GetResponse
	{
		$this->checkReadAccess($request->templateId, $accessChecker);

		$task = $provider->get(new TemplateToTaskParams(
			userId: $this->userId,
			templateId: $request->templateId,
		));
		if ($task === null)
		{
			throw new NotFoundException($request->templateId);
		}

		return new GetResponse($mapper->mapByTaskAndRequest($task, $request));
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_TASK_ADDACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_TASK_ADDACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function addAction(
		AddRequest $request,
		TaskDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): GetResponse
	{
		$this->checkReadAccess($request->templateId, $accessChecker);
		$this->assertAllowedOverrideFields($request);

		/** @var TaskDto $taskDto */
		$taskDto = $request->fields->convertToDto(self::VALIDATION_GROUP);
		$taskFields = $mapper->getTaskFieldsByDto($taskDto);

		try
		{
			/** @var Result $result */
			$result = (new AddTaskCommand(
				templateId: $request->templateId,
				taskData: Entity\Task::mapFromArray($taskFields),
				overrideFields: array_keys($taskFields),
				config: new AddTaskConfig(
					userId: $this->userId,
					withSubTasks: $request->withSubTasks,
					view: $request->view,
				),
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $request->templateId);

		/** @var Entity\Task $created */
		$created = $result->getObject();

		return new GetResponse($mapper->mapByTaskAndRequest($created));
	}

	private function assertAllowedOverrideFields(AddRequest $request): void
	{
		$unsupportedFields = TaskOverrideFieldPolicy::getUnsupportedRestFields(
			$request->fields->getItems(),
			$request->fields->getUserFields(),
		);
		if ($unsupportedFields === [])
		{
			return;
		}

		throw new RequestValidationException(array_map(
			static fn (string $field): Error => new Error('Field is not allowed to write', $field),
			$unsupportedFields,
		));
	}

	/**
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 */
	private function checkReadAccess(int $templateId, TemplateAccessChecker $accessChecker): void
	{
		$accessChecker->assertCanRead($templateId, $this->context);
	}

	/**
	 * @throws TemplateRestException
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
			if ($error->getCode() === 'ACCESS_DENIED')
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
}
