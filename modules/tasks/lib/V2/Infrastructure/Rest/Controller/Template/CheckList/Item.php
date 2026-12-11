<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template\CheckList;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\RequiredGroup;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\UpdateResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template\CheckListItemDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\CheckListItemDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\CheckList\ItemCycleException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\OperationFailedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\Item\AddRequest;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\Item\DeleteRequest;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\Item\UpdateRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\CollapseCheckListCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\CompleteCheckListItemsCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\ExpandCheckListCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\AddCheckListItemCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\DeleteCheckListItemCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\MoveCheckListItemCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\UpdateCheckListItemCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\RenewCheckListItemsCommand;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

#[DtoType(CheckListItemDto::class)]
class Item extends RestController
{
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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ADDACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ADDACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function addAction(
		AddRequest $request,
		TemplateAccessChecker $accessChecker,
		CheckListProvider $provider,
		CheckListItemDtoMapper $mapper,
	): GetResponse
	{
		/** @var CheckListItemDto $dto */
		$dto = $request->fields->convertToDto((RequiredGroup::Add)->value);

		$item = $mapper->mapToEntity($dto);

		$accessChecker->assertCanSave($request->templateId, $this->context);

		try
		{
			$result = (new AddCheckListItemCommand(
				item: $item,
				templateId: $request->templateId,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $item->parentId ?? $request->templateId);

		$checkList = $provider->getByEntity(
			$request->templateId,
			$this->userId,
			Entity\CheckList\Type::Template,
		);

		$addedItem = $checkList->findOneById((int)$result->getId());

		if (!$addedItem instanceof Entity\CheckList\CheckListItem)
		{
			throw new OperationFailedException();
		}

		return new GetResponse($mapper->mapToDto($addedItem));
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_UPDATEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_UPDATEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function updateAction(
		UpdateRequest $request,
		TemplateAccessChecker $accessChecker,
		CheckListItemDtoMapper $mapper,
	): UpdateResponse
	{
		$id = $this->assertId($request->id);

		/** @var CheckListItemDto $dto */
		$dto = $request->fields->convertToDto((RequiredGroup::Update)->value);
		$dto->id = $id;

		$accessChecker->assertCanSave($request->templateId, $this->context);

		$item = $mapper->mapToEntity($dto);

		try
		{
			$result = (new UpdateCheckListItemCommand(
				item: $item,
				templateId: $request->templateId,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkPositionCommandResult($result, $id, $item->parentId);

		return new UpdateResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_DELETEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_DELETEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function deleteAction(DeleteRequest $request, TemplateAccessChecker $accessChecker): DeleteResponse
	{
		$id = $this->assertId($request->id);

		$accessChecker->assertCanSave($request->templateId, $this->context);

		try
		{
			$result = (new DeleteCheckListItemCommand(
				id: $id,
				templateId: $request->templateId,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $id);

		return new DeleteResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_MOVEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_MOVEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function moveAction(
		int $templateId,
		int $id,
		?int $parentId,
		int $sortIndex,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanSave($templateId, $this->context);

		try
		{
			$result = (new MoveCheckListItemCommand(
				id: $id,
				templateId: $templateId,
				parentId: $parentId,
				sortIndex: $sortIndex,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkPositionCommandResult($result, $id, $parentId);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_COMPLETEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_COMPLETEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function completeAction(
		int $templateId,
		int $id,
		TemplateAccessChecker $accessChecker,
		CheckListProvider $provider,
	): BooleanResponse
	{
		$accessChecker->assertExists($templateId);
		$this->assertCanToggle($templateId, $id, $provider);

		try
		{
			$result = (new CompleteCheckListItemsCommand(
				ids: [$id],
				userId: $this->userId,
				templateId: $templateId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $id);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_RENEWACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_RENEWACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function renewAction(
		int $templateId,
		int $id,
		TemplateAccessChecker $accessChecker,
		CheckListProvider $provider,
	): BooleanResponse
	{
		$accessChecker->assertExists($templateId);
		$this->assertCanToggle($templateId, $id, $provider);

		try
		{
			$result = (new RenewCheckListItemsCommand(
				ids: [$id],
				userId: $this->userId,
				templateId: $templateId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $id);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_COLLAPSEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_COLLAPSEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function collapseAction(
		int $templateId,
		int $id,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanRead($templateId, $this->context);

		try
		{
			$result = (new CollapseCheckListCommand(
				checkListId: $id,
				userId: $this->userId,
				templateId: $templateId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $id);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_EXPANDACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_EXPANDACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function expandAction(
		int $templateId,
		int $id,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanRead($templateId, $this->context);

		try
		{
			$result = (new ExpandCheckListCommand(
				checkListId: $id,
				userId: $this->userId,
				templateId: $templateId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $id);

		return new BooleanResponse();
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

	private function assertCanToggle(int $templateId, int $id, CheckListProvider $provider): void
	{
		$checkList = $provider->getByEntity($templateId, $this->userId, Entity\CheckList\Type::Template);

		$item = $checkList->findOneById($id);

		if (!$item instanceof Entity\CheckList\CheckListItem)
		{
			throw new NotFoundException($id);
		}

		$template = new Entity\Template(id: $templateId, checklist: [$item->toArray()]);

		if (!(new Permission\CheckList\Toggle())->check($template, $this->context))
		{
			throw new AccessDeniedException();
		}
	}

	private function checkPositionCommandResult(Result $result, int $id, ?int $parentId): void
	{
		foreach ($result->getErrors() as $error)
		{
			if (DomainExceptionMap::resolve($error->getCode()) === ItemCycleException::class)
			{
				throw new ItemCycleException($id, $parentId ?? 0);
			}
		}

		$this->checkCommandResult($result, $id);
	}

	private function checkCommandResult(Result $result, int|string $id): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			$exception = match (DomainExceptionMap::resolve($error->getCode()))
			{
				NotFoundException::class => new NotFoundException($id),
				OperationFailedException::class => new OperationFailedException(),
				default => null,
			};

			if ($exception !== null)
			{
				throw $exception;
			}
		}

		throw new DtoValidationException(array_map(
			static fn (Error $error): Error => new Error(
				$error->getLocalizableMessage() ?? $error->getMessage(),
			),
			$result->getErrors(),
		));
	}
}
