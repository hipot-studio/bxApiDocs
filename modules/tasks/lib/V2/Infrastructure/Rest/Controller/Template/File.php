<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\AutoWire\Parameter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\DiskFileDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\DiskFileDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Provider\DiskFileProvider;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateReadRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\Attachment\AttachFilesCommand;
use Bitrix\Tasks\V2\Public\Command\Template\Attachment\DetachFilesCommand;

#[DtoType(DiskFileDto::class)]
class File extends RestController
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

	public function getAutoWiredParameters(): array
	{
		return [
			...parent::getAutoWiredParameters(),
			new Parameter(
				TemplateReadRepositoryInterface::class,
				fn () => ServiceLocator::getInstance()->get(TemplateReadRepositoryInterface::class),
			),
		];
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_FILE_LIST_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_FILE_LIST_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function listAction(
		int $templateId,
		DiskFileProvider $provider,
		DiskFileDtoMapper $mapper,
		TemplateReadRepositoryInterface $templateReadRepository,
		TemplateAccessChecker $accessChecker,
		?array $ids = null,
	): ListResponse
	{
		$accessChecker->assertCanRead($templateId, $this->context);

		$ids ??= [];
		$this->assertIntegerIds($ids, 'ids');

		if ($ids === [])
		{
			$ids = $templateReadRepository->getAttachmentIds($templateId);
		}

		$files = $provider->getTemplateAttachmentsByIdsForRest($ids, $templateId, $this->userId);

		return new ListResponse($mapper->mapToDtoCollection($files));
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_FILE_ATTACH_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_FILE_ATTACH_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function attachAction(
		int $templateId,
		array $fileIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanUpdate($templateId, $this->context);
		$this->assertIntegerIds($fileIds, 'fileIds');

		try
		{
			$result = (new AttachFilesCommand(
				templateId: $templateId,
				userId: $this->userId,
				fileIds: array_map(static fn (int $id): string => 'n' . $id, $fileIds),
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_FILE_DETACH_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_FILE_DETACH_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function detachAction(
		int $templateId,
		array $fileIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertCanUpdate($templateId, $this->context);
		$this->assertIntegerIds($fileIds, 'fileIds');

		try
		{
			$result = (new DetachFilesCommand(
				templateId: $templateId,
				userId: $this->userId,
				fileIds: $fileIds,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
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
