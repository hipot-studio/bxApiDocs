<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\FieldsStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template\CheckListItemDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\CheckListItemDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\CheckList\ItemCycleException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\OperationFailedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\GetRequest;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CheckList\SaveRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Provider\DiskFileProvider;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\CompleteCheckListItemsCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\RenewCheckListItemsCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\SaveCheckListCommand;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

#[DtoType(CheckListItemDto::class)]
class CheckList extends RestController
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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_GETACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_GETACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function getAction(
		GetRequest $request,
		CheckListProvider $provider,
		DiskFileProvider $diskFileProvider,
		CheckListItemDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$accessChecker->assertCanRead($request->templateId, $this->context);

		$checkList = $provider->getByEntity(
			$request->templateId,
			$this->userId,
			Entity\CheckList\Type::Template,
		);

		$files = null;
		if ($mapper->isFieldSelected($request, 'attachments'))
		{
			$attachmentIds = [];
			foreach ($checkList as $item)
			{
				foreach ($item->attachments?->getIds() ?? [] as $attachmentId)
				{
					$attachmentIds[] = $attachmentId;
				}
			}

			$files = $diskFileProvider->getTemplateCheckListsAttachmentsByIds(
				$attachmentIds,
				$request->templateId,
				$this->userId,
			);
		}

		return new ListResponse($mapper->mapToDtoCollection($checkList, $request, $files));
	}

	#[Idempotent]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_SAVEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_SAVEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function saveAction(
		SaveRequest $request,
		CheckListItemDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanSave($request->templateId, $this->context);

		$checkList = $this->buildCheckList($request, $mapper);

		try
		{
			$result = (new SaveCheckListCommand(
				template: new Entity\Template(id: $request->templateId, checklist: $checkList),
				updatedBy: $this->userId,
				resolveCurrentState: true,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $request->templateId);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_COMPLETEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_COMPLETEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function completeAction(
		int $templateId,
		CheckListProvider $provider,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertExists($templateId);

		$ids = $this->resolveToggleableIds($templateId, $provider);

		if ($ids === [])
		{
			$accessChecker->assertCanSave($templateId, $this->context);

			return new BooleanResponse();
		}

		try
		{
			$result = (new CompleteCheckListItemsCommand(
				ids: $ids,
				userId: $this->userId,
				templateId: $templateId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_RENEWACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_RENEWACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function renewAction(
		int $templateId,
		CheckListProvider $provider,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertExists($templateId);

		$ids = $this->resolveToggleableIds($templateId, $provider);

		if ($ids === [])
		{
			$accessChecker->assertCanSave($templateId, $this->context);

			return new BooleanResponse();
		}

		try
		{
			$result = (new RenewCheckListItemsCommand(
				ids: $ids,
				userId: $this->userId,
				templateId: $templateId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
	}

	/** @return int[] */
	private function resolveToggleableIds(int $templateId, CheckListProvider $provider): array
	{
		$checkList = $provider->getByEntity($templateId, $this->userId, Entity\CheckList\Type::Template);

		$template = new Entity\Template(id: $templateId, checklist: $checkList->toArray());

		if (!(new Permission\CheckList\Toggle())->check($template, $this->context))
		{
			throw new AccessDeniedException();
		}

		return $checkList->getIds();
	}

	private function buildCheckList(
		SaveRequest $request,
		CheckListItemDtoMapper $mapper,
	): array
	{
		$checkList = [];

		foreach ($request->items as $index => $rawItem)
		{
			if (!is_array($rawItem))
			{
				throw new InvalidRequestFieldTypeException('items.' . $index, 'array');
			}

			$item = $mapper->mapToEntity(
				FieldsStructure::create($rawItem, CheckListItemDto::class, $request)->convertToDto('save'),
			);

			if ($item->id === null && $item->title === null)
			{
				throw new RequiredFieldInRequestException('items.' . $index . '.title');
			}

			$checkList[] = [
				'id' => $item->id,
				'title' => $item->title,
				'accomplices' => $item->accomplices?->toArray(),
				'auditors' => $item->auditors?->toArray(),
				'isComplete' => $item->isComplete,
				'isImportant' => $item->isImportant,
				'parentId' => $item->parentId,
				'sortIndex' => $item->sortIndex,
			];
		}

		return $checkList;
	}

	private function checkCommandResult(Result $result, int $templateId): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			$customData = (array)$error->getCustomData();
			$exception = match (DomainExceptionMap::resolve($error->getCode()))
			{
				NotFoundException::class => new NotFoundException($customData['id'] ?? $templateId),
				ItemCycleException::class => new ItemCycleException(
					$customData['id'] ?? $templateId,
					$customData['parentId'] ?? 0,
				),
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
