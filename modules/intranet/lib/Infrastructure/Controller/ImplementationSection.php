<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Controller;

use Bitrix\Intranet\ActionFilter\AdminUser;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Intranet\CurrentUser;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\SetupPath;
use Bitrix\Intranet\Public\Command\ImplementationSection\AssignResponsibleCommand;
use Bitrix\Intranet\Public\Command\ImplementationSection\RemoveResponsibleCommand;
use Bitrix\Intranet\Public\Command\ImplementationSection\SelectSetupPathCommand;
use Bitrix\Intranet\Public\Command\ImplementationSection\JoinChatCommand;
use Bitrix\Intranet\Infrastructure\ImplementationSection\PageDtoMapper;
use Bitrix\Intranet\Public\Provider\ImplementationSection\PageDataProvider;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\ImplementationSectionException;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\InvalidResponsibleUserException;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\InvalidSetupPathException;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\SectionUnavailableException;
use Bitrix\Main\Command\CommandInterface;
use Bitrix\Main\Command\Exception\CommandException;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Result;

class ImplementationSection extends Controller
{
	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IntranetUser(),
			new AdminUser(),
		];
	}

	public function configureActions(): array
	{
		return [
			...parent::configureActions(),
			'getPageData' => [
				'-prefilters' => [AdminUser::class],
			],
			'getModuleBlocks' => [
				'-prefilters' => [AdminUser::class],
			],
			'getProgress' => [
				'-prefilters' => [AdminUser::class],
			],
		];
	}

	public function getPageDataAction(): AjaxJson
	{
		$provider = new PageDataProvider();
		if (!$provider->isAvailable())
		{
			return $this->createExceptionResponse(new SectionUnavailableException());
		}

		$page = $provider->getPage((int)CurrentUser::get()->getId());

		return AjaxJson::createSuccess((new PageDtoMapper())->toDto($page));
	}

	public function getModuleBlocksAction(): AjaxJson
	{
		$provider = new PageDataProvider();

		if (!$provider->isAvailable())
		{
			return $this->createExceptionResponse(new SectionUnavailableException());
		}

		return AjaxJson::createSuccess((new PageDtoMapper())->toModuleBlocks($provider->getModuleBlocks()));
	}

	public function getProgressAction(): AjaxJson
	{
		$provider = new PageDataProvider();
		if (!$provider->isAvailable())
		{
			return $this->createExceptionResponse(new SectionUnavailableException());
		}

		return AjaxJson::createSuccess(['isAvailable' => true, 'progress' => $provider->getProgress()]);
	}

	private function createExceptionResponse(ImplementationSectionException $exception): AjaxJson
	{
		return AjaxJson::createError(new ErrorCollection([
			new Error($exception->getLocalizedMessage(), $exception->getErrorCode()),
		]));
	}

	public function joinChatAction(): AjaxJson
	{
		$result = $this->executeCommand(new JoinChatCommand((int)$this->getCurrentUser()->getId()));

		if (!$result->isSuccess())
		{
			return AjaxJson::createError($result->getErrorCollection());
		}

		return AjaxJson::createSuccess($result->getData());
	}

	public function selectSetupPathAction(string $setupPath): AjaxJson
	{
		$setupPathValue = SetupPath::tryFrom($setupPath);
		if ($setupPathValue === null)
		{
			return $this->createExceptionResponse(new InvalidSetupPathException());
		}

		$result = $this->executeCommand(
			new SelectSetupPathCommand((int)$this->getCurrentUser()->getId(), $setupPathValue),
		);
		if (!$result->isSuccess())
		{
			return AjaxJson::createError($result->getErrorCollection());
		}

		return AjaxJson::createSuccess();
	}

	public function assignResponsibleAction(
		string $moduleId,
		string $sectionCode,
		int $responsibleId,
	): AjaxJson
	{
		if ($responsibleId <= 0)
		{
			return $this->createExceptionResponse(new InvalidResponsibleUserException());
		}

		$command = new AssignResponsibleCommand(
			userId: (int)$this->getCurrentUser()->getId(),
			moduleId: $moduleId,
			sectionCode: $sectionCode,
			responsibleId: $responsibleId,
		);
		$result = $this->executeCommand($command);

		if (!$result->isSuccess())
		{
			return AjaxJson::createError($result->getErrorCollection());
		}

		$responsible = (new PageDataProvider())->getUser($responsibleId);

		return AjaxJson::createSuccess([
			...$this->toAssignment($result),
			'responsibleStatus' => $responsible === null ? null : (new PageDtoMapper())->toResponsibleStatus($responsible),
		]);
	}

	public function removeResponsibleAction(
		string $moduleId,
		string $sectionCode,
	): AjaxJson
	{
		$result = $this->executeCommand(new RemoveResponsibleCommand(
			userId: (int)$this->getCurrentUser()->getId(),
			moduleId: $moduleId,
			sectionCode: $sectionCode,
		));

		if (!$result->isSuccess())
		{
			return AjaxJson::createError($result->getErrorCollection());
		}

		return AjaxJson::createSuccess($this->toAssignment($result));
	}

	private function toAssignment(Result $result): array
	{
		$data = $result->getData();

		return (new PageDtoMapper())->toAssignment($data['section'], $data['chatId']);
	}

	private function executeCommand(CommandInterface $command): Result
	{
		if (!(new PageDataProvider())->isAvailable())
		{
			$exception = new SectionUnavailableException();

			return (new Result())->addError(new Error($exception->getLocalizedMessage(), $exception->getErrorCode()));
		}

		try
		{
			return $command->run();
		}
		catch (CommandException $exception)
		{
			$cause = $exception->getPrevious();
			if (!$cause instanceof ImplementationSectionException)
			{
				throw $exception;
			}

			return (new Result())->addError(new Error($cause->getLocalizedMessage(), $cause->getErrorCode()));
		}
	}
}
