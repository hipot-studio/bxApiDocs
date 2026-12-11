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
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\TemplateRestException;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Template\Permission\Add;
use Bitrix\Tasks\V2\Internal\Entity\State\StateFlags;
use Bitrix\Tasks\V2\Internal\Entity\Template;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\State\SetStateFlagsCommand;

class State extends RestController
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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_STATE_SETACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_STATE_SETACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function setAction(
		?bool $needsControl = null,
		?bool $matchesWorkTime = null,
		?bool $defaultRequireResult = null,
		?bool $allowsTimeTracking = null,
	): BooleanResponse
	{
		if (!(new Add())->check(new Template(), $this->context))
		{
			throw new AccessDeniedException();
		}

		$flags = new StateFlags(
			needsControl: $needsControl,
			matchesWorkTime: $matchesWorkTime,
			defaultRequireResult: $defaultRequireResult,
			allowsTimeTracking: $allowsTimeTracking,
		);

		try
		{
			/** @var Result $result */
			$result = (new SetStateFlagsCommand(
				flags: $flags,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result);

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
