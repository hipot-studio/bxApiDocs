<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Template;

use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Repository\Template\TemplateRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;
use Bitrix\Tasks\V2\Internal\Service\Consistency\PostCommitActionCollection;
use Closure;
use Throwable;

class TemplateMutationService
{
	public function __construct(
		private readonly ConsistencyResolverInterface $consistencyResolver,
		private readonly TemplateMutationLock $templateMutationLock,
		private readonly TemplateRowLock $templateRowLock,
		private readonly TemplateRepositoryInterface $templateRepository,
	)
	{
	}

	public function execute(int $templateId, Closure $operation): mixed
	{
		return $this->executeUnderLock(
			$templateId,
			fn (PostCommitActionCollection $postCommitActions): mixed => $this->consistencyResolver
				->resolve('template.update')
				->wrap(function () use ($templateId, $operation, $postCommitActions): mixed {
					$this->templateRowLock->lock($templateId);

					return $operation($postCommitActions);
				}),
		);
	}

	public function executeStandalone(int $templateId, Closure $operation): mixed
	{
		return $this->executeUnderLock($templateId, $operation);
	}

	private function executeUnderLock(int $templateId, Closure $operation): mixed
	{
		$postCommitActions = new PostCommitActionCollection();

		try
		{
			$result = $this->templateMutationLock->wrap(
				$templateId,
				fn (): mixed => $operation($postCommitActions),
			);
		}
		catch (Throwable $throwable)
		{
			try
			{
				$this->templateRepository->invalidate($templateId);
			}
			catch (Throwable $invalidateThrowable)
			{
				LogFacade::logThrowable($invalidateThrowable);
			}

			throw $throwable;
		}

		$postCommitActions->execute();

		return $result;
	}
}
