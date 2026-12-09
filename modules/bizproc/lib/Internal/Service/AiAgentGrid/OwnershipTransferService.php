<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid;

use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipMutationLock;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\AccessRequestService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipService;
use Bitrix\Bizproc\Internal\AiAgent\Lifecycle\Service\SystemAiAgentLifecycleService;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstance;
use Bitrix\Bizproc\Internal\Entity\AiAgent\ManagedAgentInstanceState;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\ManagedAgentInstanceRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Public\Command\AiAgent\Enum\SystemAiAgentErrorCode;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityServiceInterface;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use CBPWorkflowTemplateUser;

/**
 * Hands a launched AI-agent over to another employee.
 *
 * Ownership of an agent is the ACTIVATED_BY field of its launched copy, and this service is the only
 * writer of it: the controller asks the transfer predicate first to answer with a precise error code, but
 * the right is checked here as well, so a second caller - a mass transfer, a console scenario - can never
 * get a transfer without one.
 *
 * A managed copy carries a second record of its owner, the managed instance, and its configuration
 * signature is derived from the owner too. Both are reconciled by the lifecycle service under its own
 * named lock, which is taken before the transaction opens: a lock released while writes are still
 * uncommitted would let a background pass of the same instance in before the commit.
 *
 * Transactional changes share one transaction. Only a confirmed rollback before the commit attempt proves
 * that a refused write was taken back; a thrown commit leaves its outcome unknown. Callers must finish
 * their external transaction before invoking this service. Post-commit failures do not undo ownership.
 */
final class OwnershipTransferService
{
	/**
	 * Stable error codes of the operation. accessDenied and templateStale keep the meaning the section
	 * already gave them - a real denial of the right against data that is out of date - so the frontend
	 * handlers of the grid do not learn a second vocabulary for the same two answers.
	 */
	public const ERROR_CODE_ACCESS_DENIED = 'accessDenied';

	public const ERROR_CODE_TEMPLATE_STALE = 'templateStale';

	public const ERROR_CODE_INVALID_RECIPIENT = 'invalidRecipient';

	/** The recipient chosen in the selector already owns the agent; a refusal of its own (Q-1). */
	public const ERROR_CODE_ALREADY_OWNER = 'alreadyOwner';

	/** A transfer failure; the separate commit fact determines whether a write may have survived. */
	public const ERROR_CODE_TRANSFER_FAILED = 'transferFailed';

	public const ERROR_CODE_COMMIT_UNKNOWN = 'commitUnknown';

	public const ERROR_CODE_POST_COMMIT_FAILED = 'postCommitFailed';

	private const LOG_MESSAGE = 'AI agent ownership transfer';

	private readonly ?ManagedAgentInstanceRepositoryInterface $instanceRepository;

	private readonly ?SystemAiAgentLifecycleService $lifecycleService;

	/**
	 * The access layer of the agent is resolved lazily and kept nullable on purpose: a caller may build this
	 * service without the constructor at all, and a transfer must not break over a dependency it has not
	 * reached yet.
	 */
	private ?AgentMembershipRepositoryInterface $members = null;

	private ?AccessRequestService $accessRequests = null;

	private ?MembershipService $membership = null;

	public function __construct(
		private readonly AiAgentRepository $aiAgentRepository = new AiAgentRepository(),
		?ManagedAgentInstanceRepositoryInterface $instanceRepository = null,
		?SystemAiAgentLifecycleService $lifecycleService = null,
		?AccessRequestService $accessRequests = null,
		?MembershipService $membership = null,
	)
	{
		$locator = ServiceLocator::getInstance();

		$this->instanceRepository = $instanceRepository ?? Container::getManagedAgentInstanceRepository();
		$this->lifecycleService = $lifecycleService ?? (
			$locator->has(SystemAiAgentLifecycleService::SERVICE_CODE)
				? $locator->get(SystemAiAgentLifecycleService::SERVICE_CODE)
				: null
		);
		$this->accessRequests = $accessRequests;
		$this->membership = $membership;
	}

	private function members(): AgentMembershipRepositoryInterface
	{
		return $this->members ??= Container::getAgentMembershipRepository() ?? new AgentMembershipRepository();
	}

	private function membership(): MembershipService
	{
		return $this->membership ??= new MembershipService($this->members());
	}

	private function accessRequests(): AccessRequestService
	{
		return $this->accessRequests ??= new AccessRequestService(null, $this->members(), $this->membership());
	}

	/**
	 * Transfers the launched copy $templateId from $expectedOwnerId to $newOwnerId.
	 *
	 * @param int $expectedOwnerId Owner the caller saw. A transfer of a copy that has another owner by
	 *   now is refused as out of date and never silently applied to whoever owns it at the moment.
	 * @param CBPWorkflowTemplateUser $initiator Actor of the operation, resolved server-side.
	 * @param ?bool $committed false for no write or confirmed pre-commit rollback, true after commit returns.
	 *   null means that the write outcome could not be confirmed. Call after the caller's external commit.
	 */
	public function transfer(
		int $templateId,
		int $expectedOwnerId,
		int $newOwnerId,
		CBPWorkflowTemplateUser $initiator,
		?bool &$committed = false,
	): Result
	{
		$committed = false;
		$result = new Result();
		$cleanupFailed = false;

		try
		{
			$copy = $this->aiAgentRepository->findStartedLaunchedCopy($templateId);
			if ($copy === null || (int)$copy['ACTIVATED_BY'] !== $expectedOwnerId)
			{
				return $result->addError(self::staleError());
			}

			$error = $this->admissionError($copy, $newOwnerId, $initiator);
			if ($error !== null)
			{
				return $result->addError($error);
			}

			if ($this->instanceRepository === null)
			{
				return $result->addError(self::transferError());
			}

			$instance = $this->instanceRepository->findByTemplateId($templateId);
			if ($instance !== null)
			{
				$error = self::managedAdmissionError($instance, $templateId, $expectedOwnerId);
				if ($error !== null)
				{
					return $result->addError($error);
				}
			}

			$body = function () use (
				$templateId, $expectedOwnerId, $newOwnerId, $instance, $initiator, &$committed, &$result,
			): Result {
				$result = $this->apply($templateId, $expectedOwnerId, $newOwnerId, $instance, $initiator, $committed);
				if ($committed === true)
				{
					$result = $this->handOverAccess($templateId, $result);
				}

				return $result;
			};

			if ($instance === null)
			{
				$scope = MembershipMutationLock::run($templateId, $body, $cleanupFailed);
			}
			else
			{
				if ($this->lifecycleService === null)
				{
					return $result->addError(self::transferError());
				}

				$scope = $this->lifecycleService->runOwnerTransferUnderLock(
					$instance,
					static function () use ($templateId, $body, &$cleanupFailed): Result {
						return MembershipMutationLock::run($templateId, $body, $cleanupFailed);
					},
				);
			}

			if ($scope !== $result)
			{
				$result->addErrors($scope->getErrors());
			}

			return self::normalizeOutcome($result, $committed, $cleanupFailed);
		}
		catch (\Throwable $exception)
		{
			$result->addError(self::transferError());
			self::journalCause($templateId, $exception);

			return self::normalizeOutcome($result, $committed, $cleanupFailed);
		}
	}

	public function transferManaged(
		ManagedAgentInstance $instance,
		int $newOwnerId,
		array $expectedConstants,
		?bool &$committed = false,
	): Result
	{
		$committed = false;
		$result = new Result();
		$cleanupFailed = false;
		$templateId = (int)$instance->getTemplateId();

		try
		{
			if ($this->lifecycleService === null)
			{
				return $result->addError(self::transferError());
			}

			$copy = $this->aiAgentRepository->findStartedLaunchedCopy($templateId);
			if ($copy === null)
			{
				return $result->addError(SystemAiAgentErrorCode::ConfigurationConflict->createError());
			}

			$expectedOwnerId = (int)$copy['ACTIVATED_BY'];
			$error = self::managedAdmissionError($instance, $templateId, $expectedOwnerId);
			if ($error !== null)
			{
				return $result->addError($error);
			}

			if ($newOwnerId === $expectedOwnerId)
			{
				return $result->addError(
					ErrorMessage::AI_AGENT_TRANSFER_ALREADY_OWNER->getError([], self::ERROR_CODE_ALREADY_OWNER),
				);
			}

			$body = function () use (
				$templateId, $expectedOwnerId, $newOwnerId, $instance, $expectedConstants, &$committed, &$result,
			): Result {
				$result = $this->apply(
					$templateId,
					$expectedOwnerId,
					$newOwnerId,
					$instance,
					null,
					$committed,
					$expectedConstants,
				);
				if ($committed === true)
				{
					$result = $this->handOverAccess($templateId, $result);
				}

				return $result;
			};

			$scope = MembershipMutationLock::run($templateId, $body, $cleanupFailed);
			if ($scope !== $result)
			{
				$result->addErrors($scope->getErrors());
			}

			return self::normalizeOutcome($result, $committed, $cleanupFailed);
		}
		catch (\Throwable $exception)
		{
			$result->addError(self::transferError());
			self::journalCause($templateId, $exception);

			return self::normalizeOutcome($result, $committed, $cleanupFailed);
		}
	}

	/**
	 * Hands the buttons of the undecided requests over to the new owner and takes the value of the new
	 * owner out of the audience of the agent, once the copy has really changed hands.
	 *
	 * Both after the commit on purpose: a notification is not taken back by a rollback, and the previous
	 * owner would lose the buttons of a transfer that never happened, while the write of the constants
	 * opens a transaction of its own and has no place inside the one of the transfer.
	 */
	private function handOverAccess(int $templateId, Result $result): Result
	{
		try
		{
			if (!$result->isSuccess())
			{
				return $result;
			}

			$this->accessRequests()->revokeNotifications($result->getData()['closedRequestIds'] ?? []);
			$renotified = $this->accessRequests()->renotifyPendingRequests($templateId);
			$result->addErrors($renotified->getErrors());

			$synced = $this->membership()->syncAudience($templateId);
			if (!$synced->isSuccess())
			{
				$result->addErrors($synced->getErrors());
				(new LoggerFactory(alwaysReturnLogger: false))
					->createById(MembershipService::LOGGER_ID)
					?->error(self::LOG_MESSAGE, [
						'operation' => 'audienceSyncAfterOwnerTransfer',
						'templateId' => $templateId,
						'errors' => $synced->getErrorMessages(),
					])
				;
			}
		}
		catch (\Throwable $exception)
		{
			$result->addError(self::transferError());
			self::journalCause($templateId, $exception);
		}

		return $result;
	}

	/**
	 * The transactional part of the transfer.
	 *
	 * The right of the initiator is asked again here, against the row locked by this transaction: the
	 * answer given before it was an answer about a state another transfer of the same copy may have moved
	 * since. Only then does the conditional update run, which doubles as the actuality check, so nothing is
	 * written into the managed instance before the copy itself has changed hands. A confirmed pre-commit
	 * rollback takes all transactional changes back; a failed rollback or commit attempt remains unknown.
	 */
	private function apply(
		int $templateId,
		int $expectedOwnerId,
		int $newOwnerId,
		?ManagedAgentInstance $instance,
		?CBPWorkflowTemplateUser $initiator,
		?bool &$committed,
		array $expectedConstants = [],
	): Result
	{
		$result = new Result();
		$connection = Application::getConnection();

		$transactionOpen = false;
		$commitAttempted = false;

		try
		{
			$connection->startTransaction();
			$transactionOpen = true;

			$copy = $this->aiAgentRepository->lockStartedLaunchedCopy($templateId);
			if ($copy === null || (int)$copy['ACTIVATED_BY'] !== $expectedOwnerId)
			{
				$transactionOpen = false;
				self::rollbackQuietly($connection);

				return $result->addError(self::staleError());
			}

			$lockedInstance = $this->lockMatchingInstance($instance, $templateId, $expectedOwnerId);
			if ($lockedInstance instanceof Error)
			{
				$transactionOpen = false;
				self::rollbackQuietly($connection);

				return $result->addError($lockedInstance);
			}

			$error = $initiator === null ? null : $this->admissionError($copy, $newOwnerId, $initiator);
			if ($error !== null)
			{
				$transactionOpen = false;
				self::rollbackQuietly($connection);

				return $result->addError($error);
			}

			if ($newOwnerId === $expectedOwnerId)
			{
				$transactionOpen = false;
				self::rollbackQuietly($connection);

				return $result->addError(
					ErrorMessage::AI_AGENT_TRANSFER_ALREADY_OWNER->getError([], self::ERROR_CODE_ALREADY_OWNER),
				);
			}

			$committed = null;
			if (!$this->aiAgentRepository->changeOwnerIfCurrent($templateId, $expectedOwnerId, $newOwnerId))
			{
				$transactionOpen = false;
				self::rollbackQuietly($connection);
				$committed = false;

				return $result->addError(
					ErrorMessage::TEMPLATE_NOT_FOUND->getError(
						['#ID#' => $templateId],
						self::ERROR_CODE_TEMPLATE_STALE,
					),
				);
			}

			if ($lockedInstance !== null)
			{
				$reconciled = $this->lifecycleService->transferOwner(
					$lockedInstance,
					$newOwnerId,
					$expectedConstants,
					$initiator !== null,
				);
				if (!$reconciled->isSuccess())
				{
					$transactionOpen = false;
					if (self::rollbackQuietly($connection))
					{
						$committed = false;
					}

					return $result->addErrors($reconciled->getErrors());
				}
			}

			// The new owner disposes of the copy, so a membership and a request of his to it have no
			// subject left: the undecided requests of everybody else stay as they are, because what they
			// wait for is the owner of the copy and not a person.
			$closedRequestIds = $this->accessRequests()->moveToNewOwner($templateId, $newOwnerId);

			if ($this->members()->findMember($templateId, $newOwnerId) !== null)
			{
				// The audience of the agent is left alone here: the write of the constants opens a
				// transaction of its own, so the row goes to the delayed removal and the value leaves the
				// audience after the commit, in handOverAccess().
				$retired = $this->membership()->remove(
					$templateId,
					$newOwnerId,
					(int)$initiator?->getId(),
					syncAudience: false,
				);
				if (!$retired->isSuccess())
				{
					$transactionOpen = false;
					if (self::rollbackQuietly($connection))
					{
						$committed = false;
					}

					return $result->addErrors($retired->getErrors());
				}
			}

			$commitAttempted = true;
			$committed = null;
			$connection->commitTransaction();
			$committed = true;
			$transactionOpen = false;
			$result->setData($result->getData() + ['closedRequestIds' => $closedRequestIds]);
		}
		catch (\Throwable $exception)
		{
			if ($transactionOpen)
			{
				$transactionOpen = false;
				$rolledBack = self::rollbackQuietly($connection);
				if (!$commitAttempted && $rolledBack)
				{
					$committed = false;
				}
			}

			self::journalCause($templateId, $exception);

			return $result->addError(
				ErrorMessage::AI_AGENT_TRANSFER_ERROR->getError([], self::ERROR_CODE_TRANSFER_FAILED),
			);
		}

		return $result;
	}

	private static function normalizeOutcome(Result $result, ?bool $committed, bool $cleanupFailed): Result
	{
		$code = null;
		if ($committed === null)
		{
			$code = self::ERROR_CODE_COMMIT_UNKNOWN;
		}
		elseif ($committed === true && ($cleanupFailed || !$result->isSuccess()))
		{
			$code = self::ERROR_CODE_POST_COMMIT_FAILED;
		}
		elseif ($committed === false && $result->isSuccess())
		{
			$code = self::ERROR_CODE_TRANSFER_FAILED;
		}

		if ($code !== null)
		{
			$result->addError(ErrorMessage::AI_AGENT_TRANSFER_ERROR->getError([], $code));
		}

		return $result;
	}

	/**
	 * Writes the class of the cause a transfer was refused with, the same way the lifecycle layer writes
	 * one: only the name of the code reaches the journal and no value of it, and the record goes into the
	 * channel of the same agent. A logger failure cannot replace the operation's original failure.
	 */
	private static function journalCause(int $templateId, \Throwable $exception): void
	{
		try
		{
			$logger = (new LoggerFactory(alwaysReturnLogger: false))
				->createById(SystemAiAgentLifecycleService::LOGGER_ID)
			;

			$logger?->warning(self::LOG_MESSAGE, [
				'operation' => SystemAiAgentLifecycleService::OPERATION_TRANSFER_OWNER,
				'templateId' => $templateId,
				'cause' => $exception::class,
			]);
		}
		catch (\Throwable)
		{
		}
	}

	private function admissionError(array $copy, int $newOwnerId, CBPWorkflowTemplateUser $initiator): ?Error
	{
		$locator = ServiceLocator::getInstance();
		$region = $locator->get(RegionAvailabilityServiceInterface::class);
		if (!$region instanceof RegionAvailabilityServiceInterface)
		{
			return self::transferError();
		}

		if (!$region->isAvailable())
		{
			return ErrorMessage::UNKNOWN_ERROR->getError([], 'AI_AGENTS_UNAVAILABLE_BY_REGION');
		}

		$feature = $locator->get(AiAgentsFeature::class);
		if (!$feature instanceof AiAgentsFeature)
		{
			return self::transferError();
		}

		if (!$feature->isRestartAvailable((int)$copy['ID']))
		{
			return $feature->makeUnavailableByTariffError();
		}

		if (!(new OwnershipTransferAccessService($copy))->canTransfer((int)$initiator->getId()))
		{
			return ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED);
		}

		if ($newOwnerId !== (int)$copy['ACTIVATED_BY'] && !$this->isUsableRecipient($newOwnerId))
		{
			return ErrorMessage::AI_AGENT_TRANSFER_INVALID_RECIPIENT->getError([], self::ERROR_CODE_INVALID_RECIPIENT);
		}

		return null;
	}

	/**
	 * A classification or identity change cannot be followed under the lock discovered before the transaction.
	 */
	private function lockMatchingInstance(
		?ManagedAgentInstance $discovered,
		int $templateId,
		int $expectedOwnerId,
	): ManagedAgentInstance|Error|null
	{
		if ($this->instanceRepository === null)
		{
			return self::transferError();
		}

		$current = $this->instanceRepository->findByTemplateId($templateId);
		if ($discovered === null && $current === null)
		{
			return null;
		}

		if ($discovered === null || $current === null || !self::sameInstanceIdentity($discovered, $current))
		{
			return SystemAiAgentErrorCode::ConfigurationConflict->createError();
		}

		$locked = $this->instanceRepository->lockById((int)$current->getId());
		if ($locked === null || !self::sameInstanceIdentity($discovered, $locked))
		{
			return SystemAiAgentErrorCode::ConfigurationConflict->createError();
		}

		return self::managedAdmissionError($locked, $templateId, $expectedOwnerId) ?? $locked;
	}

	private static function sameInstanceIdentity(ManagedAgentInstance $first, ManagedAgentInstance $second): bool
	{
		return $first->getId() === $second->getId()
			&& $first->getTemplateId() === $second->getTemplateId()
			&& $first->getIdentityHash() === $second->getIdentityHash()
			&& $first->getSystemCode() === $second->getSystemCode()
			&& $first->getContextNamespace() === $second->getContextNamespace()
			&& $first->getContextType() === $second->getContextType()
			&& $first->getContextId() === $second->getContextId();
	}

	private static function managedAdmissionError(
		ManagedAgentInstance $instance,
		int $templateId,
		int $expectedOwnerId,
	): ?Error
	{
		if (
			(int)$instance->getId() <= 0
			|| $instance->getTemplateId() !== $templateId
			|| $instance->getUserId() !== $expectedOwnerId
		)
		{
			return SystemAiAgentErrorCode::ConfigurationConflict->createError();
		}

		return $instance->getState() === ManagedAgentInstanceState::Enabled
			? null
			: SystemAiAgentErrorCode::OperationConflict->createError();
	}

	private static function staleError(): Error
	{
		return ErrorMessage::TEMPLATE_NOT_FOUND->getError([], self::ERROR_CODE_TEMPLATE_STALE);
	}

	private static function transferError(): Error
	{
		return ErrorMessage::AI_AGENT_TRANSFER_ERROR->getError([], self::ERROR_CODE_TRANSFER_FAILED);
	}

	/**
	 * Reports whether rollback returned without throwing. It cannot resolve an attempted commit.
	 * A thrown rollback is not retried: it may have already rolled back a nested savepoint.
	 */
	private static function rollbackQuietly(Connection $connection): bool
	{
		try
		{
			$connection->rollbackTransaction();

			return true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * Whether $userId may own an AI-agent: an active employee of the portal who is neither an external
	 * participant nor a bot.
	 */
	private function isUsableRecipient(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		try
		{
			if (!Loader::includeModule('intranet'))
			{
				return false;
			}

			$row = UserTable::query()
				->setSelect(['ID'])
				->where('ID', $userId)
				->where('ACTIVE', 'Y')
				->where('IS_REAL_USER', 'Y')
				->setLimit(1)
				->fetch()
			;

			return is_array($row) && \Bitrix\Intranet\Util::isIntranetUser($userId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
