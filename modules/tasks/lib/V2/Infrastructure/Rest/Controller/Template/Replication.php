<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Update;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\Replication\SetReplicationStateCommand;

class Replication extends RestController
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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_REPLICATION_SETSTATEACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_REPLICATION_SETSTATEACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function setStateAction(
		int $templateId,
		bool $replicate,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertExists($templateId);

		$template = new Template(id: $templateId, replicate: $replicate);

		if (!(new Update())->check($template, $this->context))
		{
			throw new AccessDeniedException();
		}

		try
		{
			/** @var Result $result */
			$result = (new SetReplicationStateCommand(
				template: $template,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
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
