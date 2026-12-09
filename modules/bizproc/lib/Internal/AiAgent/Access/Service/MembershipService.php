<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\Service;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Integration\Im\AgentAccessRequestNotification;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Model\AiAgent\AgentAccessRequestTable;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query\LaunchedCopyQuery;
use Bitrix\Bizproc\Internal\Service\User\PortalUserStateProvider;
use Bitrix\Bizproc\Internal\Service\User\UserStateProvider;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * The composition of a launched AI agent copy: who takes part in it, who joins and who leaves.
 *
 * Joining and leaving are not symmetric. A member is written down first and the value reaches the audience of
 * the agent afterwards, because the composition is the source of truth of the feature. A removal goes the
 * other way round: the row is handed to the delayed removal at once - for the person the membership is already
 * over - and disappears only once the value is out of the audience, because a value left behind keeps
 * addressing the agent to somebody who is no member any more.
 */
class MembershipService
{
	public const MAX_BATCH_SIZE = 300;

	public const LOGGER_ID = 'bizproc.ai_agent_membership';

	private const LOG_MESSAGE = 'bizproc ai agent membership: {operation}';

	private readonly AgentMembershipRepositoryInterface $members;
	private readonly AgentAccessRequestRepositoryInterface $requests;
	private readonly UserStateProvider $userState;
	private readonly AgentAudienceService $audience;
	private readonly AudienceSyncService $audienceSync;

	private ?LoggerInterface $logger;
	private bool $loggerResolved = false;

	public function __construct(
		?AgentMembershipRepositoryInterface $members = null,
		?AgentAccessRequestRepositoryInterface $requests = null,
		?UserStateProvider $userState = null,
		?LoggerInterface $logger = null,
		?AgentAudienceService $audience = null,
		?AudienceSyncService $audienceSync = null,
		private readonly ?AgentAccessRequestNotification $notification = null,
	)
	{
		$this->audience = $audience ?? new AgentAudienceService();
		$this->members = $members ?? Container::getAgentMembershipRepository() ?? new AgentMembershipRepository();
		$this->audienceSync = $audienceSync ?? new AudienceSyncService($this->audience, members: $this->members);
		$this->requests
			= $requests
			?? Container::getAgentAccessRequestRepository()
			?? new AgentAccessRequestRepository()
		;
		$this->userState = $userState ?? new PortalUserStateProvider();
		$this->logger = $logger;
		$this->loggerResolved = $logger !== null;
	}

	/**
	 * Lists the users as members of the copy. Idempotent for a user who already takes part in it, and a
	 * membership awaiting its removal comes back instead of being written anew.
	 *
	 * The batch is written whole or not at all: a refusal on the third employee of a selection of five used
	 * to leave the first two in the composition with their requests accepted, while the action answered the
	 * owner with a refusal and sent them no notification of an addition they had already got.
	 *
	 * @param list<int> $userIds
	 */
	public function add(int $templateId, array $userIds, int $actorId, bool $revokeNotifications = true): Result
	{
		if (count($userIds) > self::MAX_BATCH_SIZE)
		{
			return (new Result())->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());
		}

		return MembershipMutationLock::run(
			$templateId,
			fn (): Result => $this->addUnderLock($templateId, $userIds, $actorId, $revokeNotifications),
		);
	}

	private function addUnderLock(int $templateId, array $userIds, int $actorId, bool $revokeNotifications): Result
	{
		$result = new Result();

		if (!$this->isLiveLaunchedCopy($templateId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->getCodedError());
		}

		if (!$this->audience->acceptsMembers($templateId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_NO_AUDIENCE->getCodedError());
		}

		$added = $this->writeBatch($templateId, $this->normalizeUserIds($userIds), $actorId, $result);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$this->log('add', [
			'templateId' => $templateId,
			'userIds' => $added,
			'actorId' => $actorId,
		]);

		$requestIds = $result->getData()['closedRequestIds'] ?? [];
		$result->setData(['userIds' => $added, 'closedRequestIds' => $requestIds]);
		$notification = $this->notification ?? new AgentAccessRequestNotification($this->requests);
		if ($revokeNotifications && $requestIds !== [] && $notification->isAvailable())
		{
			foreach ($requestIds as $requestId)
			{
				$notification->revoke($requestId);
			}
		}

		// The delayed removals of this copy are finished by the same operation: it is the next one over
		// this agent, and nothing else brings them to an end.
		$this->finishPendingRevokes($templateId);

		return $result->addErrors($this->applyAudience($templateId, $added)->getErrors());
	}

	/**
	 * Takes the member out of the composition at the request of the owner. The row goes to the delayed
	 * removal, and the pair is free from this moment on.
	 *
	 * @param bool $syncAudience false for a caller that owns a transaction: the constants of the agent are
	 *   never written inside one, so such a caller leaves the row in the delayed removal and calls
	 *   {@see self::syncAudience()} itself after the commit.
	 */
	public function remove(int $templateId, int $userId, int $actorId, bool $syncAudience = true): Result
	{
		return MembershipMutationLock::run(
			$templateId,
			fn (): Result => $this->removeUnderLock($templateId, $userId, $actorId, $syncAudience),
		);
	}

	private function removeUnderLock(int $templateId, int $userId, int $actorId, bool $syncAudience): Result
	{
		$result = new Result();

		if ($this->members->findMember($templateId, $userId) === null)
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());
		}

		return $this->retire($templateId, $userId, $actorId, 'remove', $syncAudience);
	}

	/**
	 * Takes the person out of every composition of the snapshot at once, with writes that do not grow with
	 * the number of the copies: a dismissal holds the lock of every one of them until it commits, so the
	 * work under those locks is counted in queries and not in copies.
	 *
	 * The snapshot is the one the caller read under those locks - nothing may join it in between - and the
	 * audience is none of this call: the caller owns a transaction, and the write of the constants opens
	 * one of its own (ADR §3). The rows whose value never reached the audience go at once all the same, so
	 * that the delayed removal is left only what it is really for.
	 *
	 * @param list<array{TEMPLATE_ID: int}> $members rows of the person, whatever their state
	 */
	public function removeManyOfUser(int $userId, array $members, int $actorId): Result
	{
		$templateIds = [];
		foreach ($members as $member)
		{
			$templateId = (int)$member['TEMPLATE_ID'];
			if ($templateId > 0)
			{
				$templateIds[$templateId] = $templateId;
			}
		}
		$templateIds = array_values($templateIds);
		if ($templateIds === [])
		{
			return new Result();
		}

		return MembershipMutationLock::runMany(
			$templateIds,
			fn (): Result => $this->removeManyOfUserUnderLock($userId, $templateIds, $actorId),
		);
	}

	/**
	 * @param list<int> $templateIds
	 */
	private function removeManyOfUserUnderLock(int $userId, array $templateIds, int $actorId): Result
	{
		$result = new Result();

		// The pairs are released first: an accepted request outliving the membership would hold the key of
		// the pair for good and the person could never ask again. A refusal of the composition afterwards
		// takes this back with it - the caller owns the transaction both of them are written in.
		$this->requests->closeLockingPairsOfUser($userId, $templateIds);

		if (!$this->members->markRevokeRequestedBatch($userId, $templateIds, new DateTime()))
		{
			return $result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		}

		foreach ($templateIds as $templateId)
		{
			$this->log('remove', [
				'templateId' => $templateId,
				'userId' => $userId,
				'actorId' => $actorId,
			]);
		}

		$this->syncPendingMany($templateIds);

		return $result;
	}

	/**
	 * The member leaves the composition himself. The path of the row of the grid, where no right to dispose
	 * of the copy stands: otherwise a member would not pass his own leave.
	 */
	public function leave(int $templateId, int $userId): Result
	{
		return MembershipMutationLock::run(
			$templateId,
			fn (): Result => $this->leaveUnderLock($templateId, $userId),
		);
	}

	private function leaveUnderLock(int $templateId, int $userId): Result
	{
		$result = new Result();

		if (!$this->members->isMember($templateId, $userId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());
		}

		return $this->retire($templateId, $userId, $userId, 'leave', true);
	}

	/**
	 * Finishes the delayed removals of the copy. No background pass stands behind them: the next operation
	 * of membership over this agent - and the write of the constants by the wizard - brings them to an end.
	 *
	 * A row whose value never reached the audience is removed right away; a row that still holds a value
	 * there waits for the translation of the composition into the audience to take it out.
	 */
	public function syncPending(int $templateId): void
	{
		MembershipMutationLock::runManyOrFail(
			[$templateId],
			fn () => $this->syncPendingUnderLock($templateId),
		);
	}

	private function syncPendingUnderLock(int $templateId): void
	{
		$userIds = [];
		foreach ($this->members->listPendingRevoke($templateId) as $member)
		{
			if (($member['AUDIENCE_CONSTANT_IDS'] ?? []) === [])
			{
				$userIds[] = (int)$member['USER_ID'];
			}
		}

		$this->members->deletePending($templateId, $userIds);
	}

	/**
	 * The same for several copies at once, for a caller that holds the lock of every one of them: one read
	 * and one removal instead of a pair of them per copy.
	 *
	 * @param list<int> $templateIds
	 */
	public function syncPendingMany(array $templateIds): void
	{
		MembershipMutationLock::runManyOrFail(
			$templateIds,
			fn () => $this->syncPendingManyUnderLock($templateIds),
		);
	}

	/**
	 * @param list<int> $templateIds
	 */
	private function syncPendingManyUnderLock(array $templateIds): void
	{
		$memberIds = [];
		foreach ($this->members->listPendingRevokeByTemplates($templateIds) as $member)
		{
			if (($member['AUDIENCE_CONSTANT_IDS'] ?? []) === [])
			{
				$memberIds[] = (int)$member['ID'];
			}
		}

		$this->members->deletePendingByIds($memberIds);
	}

	/**
	 * Brings the audience of the agent to the composition of the copy: the members are listed in it, the
	 * delayed removals are finished and only then do their rows go away.
	 *
	 * Called after the write of the constants by the wizard, which has just run the values of the owner
	 * over them, and by a caller that had to leave the audience alone while it owned a transaction. Never
	 * inside one: the write of the constants opens a transaction of its own.
	 */
	public function syncAudience(int $templateId): Result
	{
		return MembershipMutationLock::run(
			$templateId,
			fn (): Result => $this->syncAudienceUnderLock($templateId),
		);
	}

	private function syncAudienceUnderLock(int $templateId): Result
	{
		$this->audience->invalidate($templateId);
		$result = $this->finishPendingRevokes($templateId);
		$applied = $this->applyAudience($templateId, $this->members->getMemberIds($templateId));

		return $result->addErrors($applied->getErrors());
	}

	/**
	 * The transactional part of the addition: the check of the employee, the row of the composition and the
	 * acceptance of his request, for every user of the batch. A refusal and a failed write take the whole
	 * batch back, so the composition the caller is answered about is the one the base really holds.
	 *
	 * The journal, the data of the result and the translation of the composition into the audience stay
	 * outside: the write of the constants opens a transaction of its own (ADR §3), and a record of a batch
	 * that was taken back would describe members nobody has.
	 *
	 * @param list<int> $userIds
	 * @return list<int> the users really written, empty for a refused batch
	 */
	private function writeBatch(int $templateId, array $userIds, int $actorId, Result $result): array
	{
		$connection = Application::getConnection();
		$added = [];

		// Taking back a transaction that was never opened - a failed start - or one the commit has already
		// closed would take the transaction of the caller instead of this one, so the rollback of an
		// unforeseen cause is asked for only while the transaction of the batch is really open.
		$transactionOpen = false;

		try
		{
			$connection->startTransaction();
			$transactionOpen = true;

			if (!$this->areAvailableEmployees($userIds))
			{
				self::rollbackQuietly($connection);
				$result->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());

				return [];
			}

			if (!$this->members->addBatch($templateId, $userIds, $actorId))
			{
				self::rollbackQuietly($connection);
				$result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());

				return [];
			}

			$closedRequestIds = $this->requests->acceptPairs($templateId, $userIds, $actorId);
			$added = $userIds;

			$transactionOpen = false;
			$connection->commitTransaction();
			$result->setData(['closedRequestIds' => $closedRequestIds]);
		}
		catch (\Throwable)
		{
			// A failure of the write itself - the commit included - leaves the batch with the same refusal a
			// registry answering false leaves it with, and nothing half written: an exception must not carry
			// the caller past the composition it was answered about.
			if ($transactionOpen)
			{
				self::rollbackQuietly($connection);
			}

			$result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());

			return [];
		}

		return $added;
	}

	/**
	 * Takes the writes of a refused batch back and lets nothing of the rollback itself leave.
	 *
	 * A caller is free to run the addition inside a transaction of its own - the acceptance of a request
	 * does - and a rollback of a nested transaction returns the rows to its savepoint and throws afterwards.
	 * That throw is swallowed on purpose: what leaves is the refusal being reported, and answering the throw
	 * with a second rollback would close the transaction of the caller instead of this one.
	 */
	private static function rollbackQuietly(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * Lists the users in the audience of the agent and marks the memberships the value reached, so that a
	 * recipient the owner listed by hand is never taken out of it later.
	 *
	 * A failure leaves the membership where it is: the composition is the source of truth of the feature,
	 * and the person is a member whether his value got there or not.
	 *
	 * @param list<int> $userIds
	 */
	private function applyAudience(int $templateId, array $userIds): Result
	{
		$result = new Result();

		if ($userIds === [] || !$this->audience->acceptsMembers($templateId))
		{
			return $result;
		}

		$applied = $this->audienceSync->apply($templateId, $userIds);
		if (!$applied->isSuccess())
		{
			$this->log('audienceApplyFailed', [
				'templateId' => $templateId,
				'userIds' => $userIds,
				'errors' => $applied->getErrorMessages(),
			]);

			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_AUDIENCE_SYNC_FAILED->getCodedError());
		}

		return $result;
	}

	/**
	 * The delayed removals of the copy: a row whose value never reached the audience goes at once, and a
	 * row that still holds one there goes only once the value is really out.
	 */
	private function finishPendingRevokes(int $templateId): Result
	{
		$result = new Result();
		$pending = $this->members->listPendingRevoke($templateId);
		if ($pending === [])
		{
			return $result;
		}

		$this->syncPending($templateId);

		if (!$this->audience->acceptsMembers($templateId))
		{
			return $result;
		}

		$userIds = [];
		foreach ($pending as $member)
		{
			if (($member['AUDIENCE_CONSTANT_IDS'] ?? []) !== [])
			{
				$userIds[] = (int)$member['USER_ID'];
			}
		}

		if ($userIds === [])
		{
			return $result;
		}

		$revoked = $this->audienceSync->revoke($templateId, $userIds);
		if (!$revoked->isSuccess())
		{
			$this->log('audienceRevokeFailed', [
				'templateId' => $templateId,
				'userIds' => $userIds,
				'errors' => $revoked->getErrorMessages(),
			]);

			return $result->addErrors($revoked->getErrors());
		}

		$this->members->deletePending($templateId, $userIds);

		return $result;
	}

	private function retire(
		int $templateId,
		int $userId,
		int $actorId,
		string $operation,
		bool $syncAudience,
	): Result
	{
		$result = new Result();

		if (!$this->members->markRevokeRequested($templateId, $userId))
		{
			return $result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		}

		// The pair is released at once: an accepted request outliving the membership would hold the key of
		// the pair for good and the excluded member could never ask again.
		$this->closeRequestOfPair($templateId, $userId, AgentAccessRequestTable::STATUS_CLOSED, null);

		$this->log($operation, [
			'templateId' => $templateId,
			'userId' => $userId,
			'actorId' => $actorId,
		]);

		if ($syncAudience)
		{
			$this->finishPendingRevokes($templateId);
		}
		else
		{
			$this->syncPending($templateId);
		}

		return $result;
	}

	/**
	 * Brings the request of the pair to $status while it still holds the pair, so that neither a refused nor
	 * an already closed request is written over.
	 */
	private function closeRequestOfPair(
		int $templateId,
		int $userId,
		string $status,
		?int $deciderId,
	): void
	{
		$request = $this->requests->findByPair($templateId, $userId);
		if ($request === null)
		{
			return;
		}

		if (!in_array($request['STATUS'], AgentAccessRequestTable::getLockingStatuses(), true))
		{
			return;
		}

		$this->requests->setStatus($request['ID'], $status, $deciderId);
	}

	/**
	 * A copy that can carry a composition at all: a launched copy of an AI agent (TYPE=Nodes of the
	 * AI_AGENT section, SYSTEM_CODE IS NULL) that is started and switched on. A deleted and a stopped copy
	 * answer the same way, and that is the whole meaning of the refusal.
	 *
	 * The section is part of the predicate, the same way the owner of a copy is looked for by it: a
	 * composition belongs to an agent and to nothing else.
	 */
	private function isLiveLaunchedCopy(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('ID', $templateId)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->setLimit(1)
		;
		LaunchedCopyQuery::applyActive($query);
		LaunchedCopyQuery::applyAiAgentSection($query);

		return is_array($query->fetch());
	}

	/**
	 * An agent belongs to employees: an external participant, a bot and an account switched off take no part
	 * in a composition.
	 *
	 * Without the module of the intranet the answer is no, the same way the request answers it
	 * ({@see AccessRequestService}): a portal that cannot tell an employee from an external participant must
	 * not write one into the composition instead of skipping the question.
	 */
	private function areAvailableEmployees(array $userIds): bool
	{
		if ($this->userState->filterActive($userIds) !== $userIds)
		{
			return false;
		}

		return Loader::includeModule('intranet')
			&& (new \Bitrix\Intranet\Integration\HumanResources\HrUserService())
				->filterEmployeesByUserIds($userIds) === $userIds
		;
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	private function normalizeUserIds(array $userIds): array
	{
		$ids = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$ids[$userId] = $userId;
			}
		}

		return array_values($ids);
	}

	private function log(string $operation, array $context): void
	{
		$this->getLogger()?->info(self::LOG_MESSAGE, ['operation' => $operation] + $context);
	}

	/**
	 * Null while the journal of membership is switched off: there is nothing to write the diagnostics to, so
	 * the record is skipped instead of feeding a logger that discards everything.
	 */
	private function getLogger(): ?LoggerInterface
	{
		if (!$this->loggerResolved)
		{
			$this->loggerResolved = true;
			$this->logger ??= (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
		}

		return $this->logger;
	}
}
