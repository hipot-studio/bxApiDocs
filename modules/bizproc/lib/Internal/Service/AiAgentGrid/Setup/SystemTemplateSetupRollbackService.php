<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid\Setup;

use Bitrix\Bizproc\Infrastructure\Agent\ManagedSystemAiAgentCleanupAgent;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentLifecycleService;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstance;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstanceState;
use Bitrix\Bizproc\Internal\Repository\AiAgent\ManagedAgentInstanceRepositoryInterface;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\TemplateDeleteService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

final class SystemTemplateSetupRollbackService
{
	public const ERROR_ROLLBACK_PENDING = 'AI_AGENT_SETUP_ROLLBACK_PENDING';

	private const LOG_MESSAGE = 'System AI agent setup rollback is pending';

	private readonly ?ManagedAgentInstanceRepositoryInterface $instanceRepository;

	private readonly \Closure $templateExists;

	private ?LoggerInterface $logger;

	private bool $loggerResolved = false;

	public function __construct(
		?ManagedAgentInstanceRepositoryInterface $instanceRepository = null,
		private readonly TemplateDeleteService $templateDeleteService = new TemplateDeleteService(),
		?LoggerInterface $logger = null,
		?\Closure $templateExists = null,
	)
	{
		$this->instanceRepository = $instanceRepository ?? Container::getManagedAgentInstanceRepository();
		$this->logger = $logger;
		$this->templateExists = $templateExists ?? static function(int $templateId): bool {
			return is_array(
				WorkflowTemplateTable::query()
					->setSelect(['ID'])
					->where('ID', $templateId)
					->setLimit(1)
					->fetch(),
			);
		};
	}

	/**
	 * @param ManagedAgentInstance|null $launchRecord the record of the launch as the caller holds it: when the
	 *     binding of the copy was never stored, the pending retry is written onto this record by its id, so the
	 *     background cleanup still learns which template it has to remove
	 */
	public function compensate(
		int $templateId,
		int $userId,
		string $failureCode,
		?ManagedAgentInstance $launchRecord = null,
	): Result
	{
		if ($templateId <= 0)
		{
			return new Result();
		}

		try
		{
			$this->templateDeleteService->rollbackFailedTemplateCopy(
				$templateId,
				new \CBPWorkflowTemplateUser($userId),
			);
		}
		catch (\Throwable)
		{
		}

		try
		{
			$templateExists = ($this->templateExists)($templateId);
		}
		catch (\Throwable)
		{
			$templateExists = true;
		}

		$instance = $this->findBoundInstance($templateId, $launchRecord);
		if (!$templateExists)
		{
			$this->deleteInstance($instance);

			return new Result();
		}

		$this->scheduleRetry($instance, $failureCode);
		$this->warn($templateId, $failureCode);

		return (new Result())->addError(new Error(
			'System AI agent setup rollback is pending',
			self::ERROR_ROLLBACK_PENDING,
			['failureCode' => $failureCode],
		));
	}

	private function findBoundInstance(int $templateId, ?ManagedAgentInstance $launchRecord): ?ManagedAgentInstance
	{
		try
		{
			$instance = $this->instanceRepository?->findByTemplateId($templateId);
		}
		catch (\Throwable)
		{
			$instance = null;
		}

		if ($instance !== null || $launchRecord === null || $launchRecord->getId() === null)
		{
			return $instance;
		}

		return $launchRecord->withTemplateId($templateId, new DateTime());
	}

	private function deleteInstance(?ManagedAgentInstance $instance): void
	{
		if ($instance === null || $instance->getId() === null)
		{
			return;
		}

		try
		{
			$this->instanceRepository?->delete($instance->getId());
		}
		catch (\Throwable)
		{
		}
	}

	private function scheduleRetry(?ManagedAgentInstance $instance, string $failureCode): void
	{
		if ($instance === null || $this->instanceRepository === null)
		{
			return;
		}

		$retryCount = $instance->getRetryCount() + 1;
		$pending = $instance
			->withState(ManagedAgentInstanceState::CleanupPending, new DateTime())
			->withRetry(
				$retryCount,
				SystemAiAgentLifecycleService::describeRetryDeadline($retryCount),
				self::ERROR_ROLLBACK_PENDING,
				new DateTime(),
			)
		;

		try
		{
			$this->instanceRepository->save($pending);
		}
		catch (\Throwable)
		{
			// The enabling watchdog keeps the original record eligible for a later cleanup pass.
			return;
		}

		ManagedSystemAiAgentCleanupAgent::wakeUp();
	}

	private function warn(int $templateId, string $failureCode): void
	{
		try
		{
			$logger = $this->getLogger();
			$logger?->warning(self::LOG_MESSAGE, [
				'templateId' => $templateId,
				'failureCode' => $failureCode,
			]);
		}
		catch (\Throwable)
		{
		}
	}

	private function getLogger(): ?LoggerInterface
	{
		if (!$this->loggerResolved)
		{
			$this->loggerResolved = true;
			$this->logger ??= (new LoggerFactory(alwaysReturnLogger: false))
				->createById(SystemAiAgentLifecycleService::LOGGER_ID)
			;
		}

		return $this->logger;
	}
}
