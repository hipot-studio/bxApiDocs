<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template\CheckList\Item;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\DiskFileDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\DiskFileDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\OperationFailedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Response\GetDiskFileResponse;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFile;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Provider\DiskFileProvider;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment\AttachFilesCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment\DetachFilesCommand;
use Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment\UploadFileCommand;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;

class Attachment extends RestController
{
	private const NEW_FILE_PREFIX = 'n';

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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ATTACHMENT_ATTACHACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ATTACHMENT_ATTACHACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function attachAction(
		int $templateId,
		int $itemId,
		array $fileIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanSave($templateId, $this->context);
		$this->assertIntegerIds($fileIds, 'fileIds');

		try
		{
			$result = (new AttachFilesCommand(
				checkListItemId: $itemId,
				templateId: $templateId,
				fileIds: array_map(
					static fn (int $fileId): string => self::NEW_FILE_PREFIX . $fileId,
					$fileIds,
				),
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $itemId);

		return new BooleanResponse();
	}

	#[Idempotent]
	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ATTACHMENT_UPLOADACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ATTACHMENT_UPLOADACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function uploadAction(
		int $templateId,
		int $itemId,
		string $name,
		string $content,
		CheckListProvider $checkListProvider,
		DiskFileProvider $diskFileProvider,
		DiskFileDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): GetDiskFileResponse
	{
		$accessChecker->assertCanSave($templateId, $this->context);

		try
		{
			$result = (new UploadFileCommand(
				checkListItemId: $itemId,
				templateId: $templateId,
				name: $name,
				content: $content,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $itemId);

		return new GetDiskFileResponse(
			$this->readAttachment(
				$templateId,
				$itemId,
				(int)$result->getId(),
				$checkListProvider,
				$diskFileProvider,
				$mapper,
			),
		);
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ATTACHMENT_DETACHACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CHECKLIST_ITEM_ATTACHMENT_DETACHACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function detachAction(
		int $templateId,
		int $itemId,
		array $attachmentIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanSave($templateId, $this->context);
		$this->assertIntegerIds($attachmentIds, 'attachmentIds');

		try
		{
			$result = (new DetachFilesCommand(
				checkListItemId: $itemId,
				templateId: $templateId,
				attachmentIds: $attachmentIds,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $itemId);

		return new BooleanResponse();
	}

	private function readAttachment(
		int $templateId,
		int $itemId,
		int $attachmentId,
		CheckListProvider $checkListProvider,
		DiskFileProvider $diskFileProvider,
		DiskFileDtoMapper $mapper,
	): DiskFileDto
	{
		$checkList = $checkListProvider->getByEntity(
			$templateId,
			$this->userId,
			Entity\CheckList\Type::Template,
		);

		$item = $checkList->findOneById($itemId);

		if (!$item instanceof Entity\CheckList\CheckListItem)
		{
			throw new OperationFailedException();
		}

		$attachment = $item->attachments?->findOneById($attachmentId);
		if (!$attachment instanceof Entity\Attachment)
		{
			throw new OperationFailedException();
		}

		$files = $diskFileProvider->getTemplateCheckListsAttachmentsByIds(
			[$attachmentId],
			$templateId,
			$this->userId,
		);

		$file = $files->find(
			static fn (DiskFile $file): bool => is_numeric($file->id) && (int)$file->id === $attachmentId,
		);

		if (!$file instanceof DiskFile)
		{
			throw new OperationFailedException();
		}

		return $mapper->mapToDto($file);
	}

	private function assertIntegerIds(array $ids, string $field): void
	{
		foreach ($ids as $id)
		{
			if (!is_int($id))
			{
				throw new InvalidRequestFieldTypeException($field, 'integer');
			}
		}
	}

	private function checkCommandResult(Result $result, int $itemId): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			$exception = match (DomainExceptionMap::resolve($error->getCode()))
			{
				NotFoundException::class => new NotFoundException($itemId),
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
