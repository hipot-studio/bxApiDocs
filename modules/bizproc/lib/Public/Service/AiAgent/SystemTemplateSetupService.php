<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\AiAgent;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Enum\Template\CreateSource;
use Bitrix\Bizproc\Api\Enum\Template\TemplateChangeRequestSource;
use Bitrix\Bizproc\Infrastructure\Agent\ManagedSystemAiAgentCleanupAgent;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\ManagedAgentResourceRegistry;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentLifecycleService;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentResolver;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\ValueObject\ManagedAgentIdentity;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstance;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstanceState;
use Bitrix\Bizproc\Internal\Repository\AiAgent\ManagedAgentInstanceRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Result\AiAgentStartResult;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Result\TemplateCreatedResult;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Setup\SystemTemplatePresetRegistry;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Setup\SystemTemplateSetupRollbackService;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\SystemTemplateActivationService;
use Bitrix\Bizproc\Public\Command\AiAgent\Dto\SystemAiAgentContext;
use Bitrix\Bizproc\Public\Dto\AiAgent\SystemTemplateSetupAvailability;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

final class SystemTemplateSetupService
{
	public const ERROR_UNAVAILABLE = 'AI_AGENT_SETUP_UNAVAILABLE';

	public const ERROR_COPY_FAILED = 'AI_AGENT_SETUP_COPY_FAILED';

	public const ERROR_PREFILL_FAILED = 'AI_AGENT_SETUP_PREFILL_FAILED';

	public const ERROR_START_FAILED = 'AI_AGENT_SETUP_START_FAILED';

	public const ERROR_STORAGE_FAILED = 'AI_AGENT_SETUP_STORAGE_FAILED';

	private const CONTEXT_NAMESPACE = 'bizproc';

	private const CONTEXT_TYPE = 'system-setup';

	private const LOG_MESSAGE_RECORD_STUCK = 'System AI agent setup record outlived a started agent';

	/**
	 * The identity of a setup launch is unique to the call, so nothing competes for its lock and the wait is
	 * only there to keep the contract of an operation scope: it is announced while the lock is held.
	 */
	private const OPERATION_LOCK_TIMEOUT_SECONDS = 5;

	private readonly ?ManagedAgentInstanceRepositoryInterface $instanceRepository;

	private readonly \Closure $resolveSystemAgent;

	private readonly \Closure $prefillTemplate;

	private readonly ?ManagedAgentResourceRegistry $registry;

	private ?LoggerInterface $logger;

	private bool $loggerResolved = false;

	public function __construct(
		private readonly SystemTemplateSetupAvailabilityService $availabilityService
			= new SystemTemplateSetupAvailabilityService(),
		private readonly SystemTemplatePresetRegistry $presetRegistry = new SystemTemplatePresetRegistry(),
		?SystemTemplateActivationService $activationService = null,
		?SystemTemplateSetupRollbackService $rollbackService = null,
		?ManagedAgentInstanceRepositoryInterface $instanceRepository = null,
		?SystemAiAgentResolver $resolver = null,
		?\Closure $resolveSystemAgent = null,
		?\Closure $prefillTemplate = null,
		?ManagedAgentResourceRegistry $registry = null,
		?LoggerInterface $logger = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		// The very registry of the request: the operation scope and the one time marker live in its memory,
		// and a registry of its own would not be seen by the barrier of the starting workflow.
		$this->registry = $registry ?? (
			$locator->has(ManagedAgentResourceRegistry::SERVICE_CODE)
				? $locator->get(ManagedAgentResourceRegistry::SERVICE_CODE)
				: null
		);
		$this->logger = $logger;
		$this->activationService = $activationService
			?? new SystemTemplateActivationService(new AiAgentRepository());
		$this->instanceRepository = $instanceRepository ?? Container::getManagedAgentInstanceRepository();
		$this->rollbackService = $rollbackService ?? new SystemTemplateSetupRollbackService(
			instanceRepository: $this->instanceRepository,
		);

		$resolver ??= new SystemAiAgentResolver();
		$this->resolveSystemAgent = $resolveSystemAgent
			?? static fn(ManagedAgentIdentity $identity): Result => $resolver->resolve($identity);
		$this->prefillTemplate = $prefillTemplate
			?? static fn(int $templateId, array $constantValues, int $userId): Result => self::prefill(
				$templateId,
				$constantValues,
				$userId,
			);
	}

	private readonly SystemTemplateActivationService $activationService;

	private readonly SystemTemplateSetupRollbackService $rollbackService;

	public function prepare(string $systemCode, int $userId, array $presetValues): Result
	{
		$validation = $this->presetRegistry->validate($systemCode, $presetValues);
		if (!$validation->isSuccess())
		{
			return $validation;
		}

		$availability = $this->availabilityService->check($systemCode, $userId);
		if ($availability->state !== SystemTemplateSetupAvailability::READY)
		{
			return $this->fail(self::ERROR_UNAVAILABLE);
		}

		try
		{
			$identity = self::createIdentity($systemCode);
			$sourceResult = ($this->resolveSystemAgent)($identity);
		}
		catch (\Throwable)
		{
			return $this->fail(self::ERROR_UNAVAILABLE);
		}

		if (!$sourceResult instanceof Result || !$sourceResult->isSuccess())
		{
			return $this->fail(self::ERROR_UNAVAILABLE);
		}

		$source = $sourceResult->getData();
		$preset = $this->presetRegistry->resolve($systemCode, $presetValues, $source);
		if (!$preset->isSuccess())
		{
			return $preset;
		}

		$instance = $this->createLaunchRecord($identity, $userId);
		if ($instance === null)
		{
			return $this->fail(self::ERROR_STORAGE_FAILED);
		}

		$templateId = 0;
		try
		{
			$copy = $this->activationService->copyTemplate(
				(int)($source[SystemAiAgentResolver::DATA_TEMPLATE_ID] ?? 0),
				$userId,
				CreateSource::User,
			);
		}
		catch (\Throwable)
		{
			$this->deleteLaunchRecord($instance);

			return $this->fail(self::ERROR_COPY_FAILED);
		}

		if (!$copy instanceof TemplateCreatedResult || $copy->templateId <= 0)
		{
			$this->deleteLaunchRecord($instance);

			return $this->fail(self::ERROR_COPY_FAILED);
		}

		$templateId = $copy->templateId;
		try
		{
			$instance = $this->instanceRepository->save(
				$instance->withTemplateId($templateId, new DateTime()),
			);
		}
		catch (\Throwable)
		{
			return $this->failAfterCopy($instance, $templateId, $userId, self::ERROR_STORAGE_FAILED);
		}

		// A producer that ran while the copy was still unbound has already classified it as unmanaged for the
		// rest of the request, so that answer is dropped before the barrier of the start may need it.
		$this->registry?->forgetClassification($templateId);

		$constantValues = (array)($preset->getData()[SystemTemplatePresetRegistry::DATA_CONSTANT_VALUES] ?? []);
		if ($constantValues !== [])
		{
			try
			{
				$prefill = ($this->prefillTemplate)($templateId, $constantValues, $userId);
			}
			catch (\Throwable)
			{
				return $this->failAfterCopy($instance, $templateId, $userId, self::ERROR_PREFILL_FAILED);
			}

			if (!$prefill instanceof Result || !$prefill->isSuccess())
			{
				return $this->failAfterCopy($instance, $templateId, $userId, self::ERROR_PREFILL_FAILED);
			}
		}

		try
		{
			$start = $this->startWithOperationMarker($identity, $templateId, $userId);
		}
		catch (\Throwable)
		{
			return $this->failAfterCopy($instance, $templateId, $userId, self::ERROR_START_FAILED);
		}

		$setupTemplateData = $start->getData()[AiAgentStartResult::SETUP_TEMPLATE_DATA] ?? null;
		if (!$start->isSuccess() || !is_array($setupTemplateData))
		{
			return $this->failAfterCopy($instance, $templateId, $userId, self::ERROR_START_FAILED);
		}

		// The agent of the user is started: from here on a failure of the service bookkeeping is not a reason
		// to destroy it, so the record is released instead of being compensated.
		$this->releaseLaunchRecord($instance, $templateId);

		return (new Result())->setData([
			AiAgentStartResult::SETUP_TEMPLATE_DATA => $setupTemplateData,
		]);
	}

	private function createLaunchRecord(ManagedAgentIdentity $identity, int $userId): ?ManagedAgentInstance
	{
		if ($this->instanceRepository === null)
		{
			return null;
		}

		try
		{
			$instance = $this->instanceRepository->save(new ManagedAgentInstance(
				id: null,
				identityHash: $identity->getHash(),
				systemCode: $identity->getSystemCode(),
				contextNamespace: $identity->getNamespace(),
				contextType: $identity->getType(),
				contextId: $identity->getContextId(),
				userId: $userId,
				templateId: null,
				state: ManagedAgentInstanceState::Enabling,
				configFingerprint: hash('sha256', 'system-template-setup'),
				nextRetryAt: DateTime::createFromTimestamp(
					time() + SystemAiAgentLifecycleService::ENABLING_WATCHDOG_SECONDS,
				),
			));
		}
		catch (\Throwable)
		{
			return null;
		}

		ManagedSystemAiAgentCleanupAgent::wakeUp();

		return $instance;
	}

	private function deleteLaunchRecord(ManagedAgentInstance $instance): void
	{
		try
		{
			if ($instance->getId() !== null)
			{
				$this->instanceRepository?->delete($instance->getId());
			}
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * Starts the copy with the one time marker of the current operation, the way the lifecycle service does:
	 * the record of the launch is still enabling, and the barrier of the registry lets a workflow of such an
	 * instance start only with that marker. The marker travels as a start parameter and is consumed by the
	 * barrier before the workflow is initialized, so it is never persisted.
	 *
	 * A successful start also leaves the managed analytics activation pending until the first successful fill.
	 */
	private function startWithOperationMarker(
		ManagedAgentIdentity $identity,
		int $templateId,
		int $userId,
	): AiAgentStartResult
	{
		$activationService = $this->activationService->withAnalyticsActivationPending('managed');
		if ($this->registry === null)
		{
			// Without the registry there is no barrier to pass either: the plain start is the whole contract.
			return $activationService->startTemplate($templateId, $userId);
		}

		$lockName = ManagedAgentResourceRegistry::buildLockName($identity);
		$connection = null;
		$owned = false;
		$acquired = false;
		$operationEntered = false;
		$borrowed = false;

		try
		{
			$borrowed = $this->registry->hasIdentityLock($identity) || $this->registry->hasOperation($identity);
			if (!$borrowed)
			{
				$primary = Application::getConnection();
				$factory = new \Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\IdentityLockConnectionFactory();
				$connection = $factory->create($primary);
				$owned = $connection !== $primary;
				$acquired = $connection->lock($lockName, self::OPERATION_LOCK_TIMEOUT_SECONDS);
				if (!$acquired)
				{
					throw new \RuntimeException('A managed agent operation cannot be opened');
				}
			}

			if (!$this->registry->hasOperation($identity))
			{
				$this->registry->enterOperation($identity);
				$operationEntered = true;
			}

			return $activationService->startTemplate(
				$templateId,
				$userId,
				startParameters: [
					ManagedAgentResourceRegistry::PARAMETER_OPERATION_MARKER => $this->registry->issueStartMarker($identity),
				],
			);
		}
		finally
		{
			try
			{
				if ($operationEntered)
				{
					$this->registry->leaveOperation($identity);
				}
			}
			finally
			{
				try
				{
					if ($acquired)
					{
						$connection->unlock($lockName);
					}
				}
				catch (\Throwable)
				{
				}
				finally
				{
					try
					{
						if ($owned)
						{
							$connection->disconnect();
						}
					}
					catch (\Throwable)
					{
					}
				}
			}
		}
	}

	/**
	 * Removes the service record of a launch that has succeeded.
	 *
	 * A record that cannot be removed loses its link to the copy instead: the copy belongs to the user from
	 * the moment the start succeeded, and a record still pointing at it would hand a live agent to the
	 * background cleanup. A record without a template owns nothing and is released by the next pass.
	 */
	private function releaseLaunchRecord(ManagedAgentInstance $instance, int $templateId): void
	{
		$instanceId = (int)$instance->getId();

		try
		{
			$this->instanceRepository->delete($instanceId);

			return;
		}
		catch (\Throwable)
		{
		}

		$detached = false;

		try
		{
			$this->instanceRepository->save($instance->withTemplateId(null, new DateTime()));
			$detached = true;
		}
		catch (\Throwable)
		{
		}

		$this->warn($instanceId, $templateId, $detached);
	}

	private function warn(int $instanceId, int $templateId, bool $detached): void
	{
		try
		{
			$this->getLogger()?->warning(self::LOG_MESSAGE_RECORD_STUCK, [
				'instanceId' => $instanceId,
				'templateId' => $templateId,
				'detached' => $detached,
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

	private function failAfterCopy(
		ManagedAgentInstance $instance,
		int $templateId,
		int $userId,
		string $failureCode,
	): Result
	{
		$rollback = $this->rollbackService->compensate($templateId, $userId, $failureCode, $instance);
		if (!$rollback->isSuccess())
		{
			return $rollback;
		}

		return $this->fail($failureCode);
	}

	private function fail(string $code): Result
	{
		return (new Result())->addError(new Error('System AI agent setup failed', $code));
	}

	private static function createIdentity(string $systemCode): ManagedAgentIdentity
	{
		return ManagedAgentIdentity::create(
			$systemCode,
			new SystemAiAgentContext(
				self::CONTEXT_NAMESPACE,
				self::CONTEXT_TYPE,
				bin2hex(random_bytes(16)),
			),
		);
	}

	private static function prefill(int $templateId, array $constantValues, int $userId): Result
	{
		$result = new Result();
		$row = WorkflowTemplateTable::query()
			->setSelect(['CONSTANTS'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		$constants = is_array($row['CONSTANTS'] ?? null) ? $row['CONSTANTS'] : null;
		if ($constants === null)
		{
			return $result->addError(new Error('Copied system template constants are unavailable'));
		}

		foreach ($constantValues as $constantId => $value)
		{
			if (!is_array($constants[$constantId] ?? null))
			{
				return $result->addError(new Error('Copied system template preset target is unavailable'));
			}

			$constants[$constantId]['Default'] = $value;
		}

		$updatedId = \CBPWorkflowTemplateLoader::update(
			$templateId,
			['CONSTANTS' => $constants],
			systemImport: true,
			actorId: $userId,
			changeAttribution: TemplateChangeAttribution::forUser($userId, TemplateChangeRequestSource::Wizard),
		);
		if ((int)$updatedId !== $templateId)
		{
			$result->addError(new Error('Copied system template preset was not saved'));
		}

		return $result;
	}
}
