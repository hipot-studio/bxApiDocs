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
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Internal\Service\Feature\BaseFeature;
use Bitrix\Bizproc\Internal\Service\User\PortalUserStateProvider;
use Bitrix\Bizproc\Internal\Service\User\UserStateProvider;
use Bitrix\Bizproc\Public\Service\AiAgent\RegionAvailabilityServiceInterface;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Psr\Log\LoggerInterface;

/**
 * Requests for access to a launched AI agent copy.
 *
 * One row per pair agent + requester holds the whole life of the relation. The pair is held by a pending and
 * by an accepted request only: a refusal, a leave, an exclusion and the dismissal of either side release it,
 * and the next request turns that very row back into a pending one.
 *
 * The removal of the agent is the one cause that writes no status: the rows of the copy are deleted, because
 * the row of the template goes the same way and there would be no next request to make of them.
 */
class AccessRequestService
{
	private const LOG_MESSAGE = 'bizproc ai agent access request: {operation}';

	private readonly AgentAccessRequestRepositoryInterface $requests;
	private readonly AgentMembershipRepositoryInterface $members;
	private readonly MembershipService $membership;
	private readonly UserStateProvider $userState;
	private readonly AgentAccessRequestNotification $notification;
	private readonly BaseFeature $accessFeature;

	private ?LoggerInterface $logger;
	private bool $loggerResolved = false;

	public function __construct(
		?AgentAccessRequestRepositoryInterface $requests = null,
		?AgentMembershipRepositoryInterface $members = null,
		?MembershipService $membership = null,
		?UserStateProvider $userState = null,
		?AgentAccessRequestNotification $notification = null,
		?LoggerInterface $logger = null,
		?BaseFeature $accessFeature = null,
	)
	{
		$this->requests =
			$requests
			?? Container::getAgentAccessRequestRepository()
			?? new AgentAccessRequestRepository()
		;
		$this->members = $members ?? Container::getAgentMembershipRepository() ?? new AgentMembershipRepository();
		$this->userState = $userState ?? new PortalUserStateProvider();
		$this->membership = $membership ?? new MembershipService($this->members, $this->requests, $this->userState);
		$this->notification = $notification ?? new AgentAccessRequestNotification($this->requests);
		$this->accessFeature = $accessFeature ?? new AiAgentsFeature();
		$this->logger = $logger;
		$this->loggerResolved = $logger !== null;
	}

	/**
	 * Asks the owner of the copy for access.
	 *
	 * @return Result data of a success: ['requestId' => int]
	 */
	public function request(int $templateId, int $userId): Result
	{
		return MembershipMutationLock::run(
			$templateId,
			fn (): Result => $this->requestUnderLock($templateId, $userId),
		);
	}

	private function requestUnderLock(int $templateId, int $userId): Result
	{
		$result = new Result();

		$ownerId = $this->findLiveCopyOwner($templateId);
		if ($ownerId === null)
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->getCodedError());
		}

		if (!(new AgentAudienceService())->acceptsMembers($templateId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_NO_AUDIENCE->getCodedError());
		}

		// The owner uses the agent by the very fact of owning it, so there is nobody to ask.
		if ($ownerId === $userId || $this->members->isMember($templateId, $userId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_ALREADY_MEMBER->getCodedError());
		}

		if (!$this->isAvailableEmployee($userId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_USER_UNAVAILABLE->getCodedError());
		}

		if (!$this->isAvailableEmployee($ownerId))
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_OWNER_INACTIVE->getCodedError());
		}

		$stored = $this->requests->findByPair($templateId, $userId);
		if ($stored !== null && $stored['STATUS'] === AgentAccessRequestTable::STATUS_PENDING)
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_REQUEST_ALREADY_PENDING->getCodedError());
		}

		if (!$this->notification->isAvailable())
		{
			return $result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		}

		$requestId = $this->requests->upsertPending($templateId, $userId, $stored);
		if ($requestId <= 0)
		{
			return $result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		}

		if (!$this->deliverOwnerNotification($requestId))
		{
			return $result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		}

		return $result->setData(['requestId' => $requestId]);
	}

	/**
	 * The decision of the owner in favour of the requester.
	 *
	 * Only an undecided request is decided: a repeated acceptance, a request already refused and a request
	 * annulled together with the membership it stood for all answer success without writing anything, so the
	 * button of a notification pressed twice reports an outcome instead of an error and adds no second
	 * member. Whether this very call changed anything is told by the data field `applied`.
	 */
	public function accept(int $requestId, int $deciderId, bool $revokeOwnerNotification = true): Result
	{
		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return (new Result())->addError(ErrorMessage::ENTITY_NOT_FOUND->getCodedError());
		}

		return MembershipMutationLock::run(
			(int)$request['TEMPLATE_ID'],
			fn (): Result => $this->acceptUnderLock($requestId, $deciderId, $revokeOwnerNotification),
		);
	}

	private function acceptUnderLock(int $requestId, int $deciderId, bool $revokeOwnerNotification): Result
	{
		$result = new Result();

		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return $result->addError(ErrorMessage::ENTITY_NOT_FOUND->getCodedError());
		}

		$decisionError = $this->findDecisionError((int)$request['TEMPLATE_ID'], $deciderId);
		if ($decisionError !== null)
		{
			return $result->addError($decisionError);
		}

		if ($request['STATUS'] !== AgentAccessRequestTable::STATUS_PENDING)
		{
			if ($request['STATUS'] === AgentAccessRequestTable::STATUS_ACCEPTED
				&& $this->members->isMember((int)$request['TEMPLATE_ID'], (int)$request['USER_ID']))
			{
				$this->closeNotifications($requestId, true, $revokeOwnerNotification);
				$sync = $this->membership->syncAudience((int)$request['TEMPLATE_ID']);
				$result->addErrors($sync->getErrors());
			}
			else
			{
				$this->closeNotifications($requestId, null, $revokeOwnerNotification);
			}

			return $result->setData(['requestId' => $requestId, 'applied' => false]);
		}

		$admissionError = $this->findAdmissionError($deciderId);
		if ($admissionError !== null)
		{
			return $result->addError($admissionError);
		}

		// The membership takes the pair by itself: add() brings the request of the pair to accepted.
		$added = $this->membership->add($request['TEMPLATE_ID'], [$request['USER_ID']], $deciderId, false);
		$decided = $this->requests->findById($requestId);
		if (($decided['STATUS'] ?? null) === AgentAccessRequestTable::STATUS_ACCEPTED)
		{
			// Admission is committed before the audience write. Its outcome survives a failed translation.
			$this->closeNotifications($requestId, true, $revokeOwnerNotification);
		}
		if (!$added->isSuccess())
		{
			return $result->addErrors($added->getErrors());
		}

		return $result->setData(['requestId' => $requestId, 'applied' => true]);
	}

	/**
	 * The refusal of the owner. The pair is released, so the requester may ask again, and the number of
	 * refusals is raised as a diagnostic.
	 *
	 * Decided the same way as the acceptance: a request that is no longer undecided answers success without
	 * writing anything. An accepted request is not refused either - what ends a membership is the exclusion
	 * of the member and not a decision on the request it came from.
	 */
	public function decline(int $requestId, int $deciderId, bool $revokeOwnerNotification = true): Result
	{
		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return (new Result())->addError(ErrorMessage::ENTITY_NOT_FOUND->getCodedError());
		}

		return MembershipMutationLock::run(
			(int)$request['TEMPLATE_ID'],
			fn (): Result => $this->declineUnderLock($requestId, $deciderId, $revokeOwnerNotification),
		);
	}

	private function declineUnderLock(int $requestId, int $deciderId, bool $revokeOwnerNotification): Result
	{
		$result = new Result();

		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return $result->addError(ErrorMessage::ENTITY_NOT_FOUND->getCodedError());
		}

		$decisionError = $this->findDecisionError((int)$request['TEMPLATE_ID'], $deciderId);
		if ($decisionError !== null)
		{
			return $result->addError($decisionError);
		}

		if ($request['STATUS'] !== AgentAccessRequestTable::STATUS_PENDING)
		{
			$this->closeNotifications(
				$requestId,
				$request['STATUS'] === AgentAccessRequestTable::STATUS_DECLINED ? false : null,
				$revokeOwnerNotification,
			);

			return $result->setData(['requestId' => $requestId, 'applied' => false]);
		}

		if (!$this->requests->setStatus($requestId, AgentAccessRequestTable::STATUS_DECLINED, $deciderId))
		{
			return $result->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		}

		$this->requests->incrementDeclineCount($requestId);

		$this->closeNotifications($requestId, false, $revokeOwnerNotification);

		return $result->setData(['requestId' => $requestId, 'applied' => true]);
	}

	public function findByPair(int $templateId, int $userId): ?array
	{
		return $this->requests->findByPair($templateId, $userId);
	}

	/**
	 * The request the decision belongs to. The decision by a button carries its id and nothing else, so the
	 * pair and the state of the request are read back by it.
	 */
	public function findById(int $requestId): ?array
	{
		return $this->requests->findById($requestId);
	}

	/**
	 * Removes the requests of a removed agent, whatever their status, and leaves no live buttons either - a
	 * decision on an agent that is gone would decide nothing.
	 *
	 * Deleted and not closed by a status: the row of the template goes physically, so a request kept behind
	 * would point at a template id that no longer exists, and nothing would ever clear it. The buttons of the
	 * owner are revoked first, while the undecided requests can still be walked through.
	 *
	 * How many requests the removal took away is written to the journal of membership: the rows are gone for
	 * good, so this record is the only thing left to answer a complaint by.
	 *
	 * @param bool $revokeNotifications false for a caller that owns a transaction: a notification is not
	 *   brought back by a rollback, so such a caller revokes by the returned ids after the commit.
	 * @return list<int> the requests whose buttons are live, in the order they are to be revoked
	 */
	/**
	 * Whether the copy carries a request at all. Asked by the clearing of a removed template before it opens
	 * a transaction: most of the templates of the portal are no agents and have nothing of the feature.
	 */
	public function hasAnyByTemplate(int $templateId): bool
	{
		return $this->requests->hasAnyByTemplate($templateId);
	}

	public function deleteByTemplate(int $templateId, bool $revokeNotifications = true): array
	{
		return MembershipMutationLock::runManyOrFail(
			[$templateId],
			fn (): array => $this->deleteByTemplateUnderLock($templateId, $revokeNotifications),
		);
	}

	private function deleteByTemplateUnderLock(int $templateId, bool $revokeNotifications): array
	{
		$pending = $this->notification->isAvailable() ? $this->listPendingIds($templateId) : [];

		if ($revokeNotifications)
		{
			$this->revokeNotifications($pending);
		}

		$deleted = $this->requests->deleteByTemplate($templateId);
		if ($deleted > 0)
		{
			$this->log('templateDelete', [
				'templateId' => $templateId,
				'deletedRequests' => $deleted,
			]);
		}

		return $pending;
	}

	/**
	 * Annuls the undecided requests to every copy of this owner. The dismissal of the owner leaves them
	 * without anybody to decide, so they are closed instead of waiting forever; an accepted request stands
	 * for a membership and is left to the composition.
	 *
	 * @param bool $revokeNotifications false for a caller that owns a transaction; see
	 *   {@see self::deleteByTemplate()}
	 * @return list<int> the requests this call closed
	 */
	public function cancelByOwner(int $ownerId, bool $revokeNotifications = true): array
	{
		return MembershipMutationLock::runManyOrFail(
			$this->findCopiesOfOwner($ownerId),
			fn (): array => $this->cancelByOwnerUnderLock($ownerId, $revokeNotifications),
		);
	}

	private function cancelByOwnerUnderLock(int $ownerId, bool $revokeNotifications): array
	{
		$closed = $this->requests->closePendingByTemplates($this->findCopiesOfOwner($ownerId));
		if ($revokeNotifications)
		{
			$this->revokeNotifications($closed);
		}

		return $closed;
	}

	/**
	 * Takes the buttons of the owner away from the requests named by the ids. Called by a caller that had to
	 * leave the messenger alone while it owned a transaction: the row of the request is not needed for this,
	 * the notification is found by the tag it carries, so the ids outlive the rows they came from.
	 *
	 * @param list<int> $requestIds
	 */
	public function revokeNotifications(array $requestIds): void
	{
		if ($requestIds === [] || !$this->notification->isAvailable())
		{
			return;
		}

		foreach ($requestIds as $requestId)
		{
			$this->notification->revoke($requestId);
		}
	}

	/**
	 * Hands the buttons of the undecided requests of the copy over to whoever owns it now: the notification
	 * of the previous owner is revoked and a new one is sent. Called after the transfer has been committed -
	 * a notification sent inside the transaction would survive a rollback.
	 * Returns observed restoration errors; absence of errors does not confirm delivery.
	 */
	public function renotifyPendingRequests(int $templateId): Result
	{
		$result = new Result();
		$pending = $this->requests->listByTemplateAndStatus(
			$templateId,
			AgentAccessRequestTable::STATUS_PENDING,
		);

		foreach ($pending as $request)
		{
			$requestId = (int)$request['ID'];
			$restored = $this->restorePendingNotification($requestId);
			if (!$restored->isSuccess())
			{
				$result->addErrors($restored->getErrors());
			}
		}

		return $result;
	}

	/** Restores the actionable confirmation after IM has deleted the previous one. */
	public function restorePendingNotification(int $requestId): Result
	{
		$request = $this->requests->findById($requestId);
		if ($request === null)
		{
			return new Result();
		}

		return MembershipMutationLock::run((int)$request['TEMPLATE_ID'], function () use ($requestId): Result {
			$request = $this->requests->findById($requestId);
			if ($request === null || $request['STATUS'] !== AgentAccessRequestTable::STATUS_PENDING)
			{
				return new Result();
			}

			return $this->deliverOwnerNotification($requestId, revokePrevious: true)
				? new Result()
				: (new Result())->addError(ErrorMessage::UNKNOWN_ERROR->getCodedError());
		});
	}

	private function deliverOwnerNotification(int $requestId, bool $revokePrevious = false): bool
	{
		try
		{
			if ($this->notification->isAvailable())
			{
				if ($revokePrevious)
				{
					$this->notification->revoke($requestId);
				}
				if ($this->notification->notifyOwner($requestId))
				{
					return true;
				}
			}
		}
		catch (\Throwable)
		{
		}

		// An undelivered request has no other decision surface. Release the pair for a later retry.
		$this->requests->setStatus($requestId, AgentAccessRequestTable::STATUS_CLOSED, null);
		$this->log('ownerNotificationFailed', ['requestId' => $requestId]);

		return false;
	}

	/** @return list<int> templates whose requests are affected by dismissal */
	public function getAffectedTemplateIdsByUser(int $userId): array
	{
		return array_values(array_unique([
			...$this->findCopiesOfOwner($userId),
			...array_column($this->requests->listPendingByUser($userId), 'TEMPLATE_ID'),
		]));
	}


	/**
	 * Annuls the requests the dismissed or deleted person asked for. An accepted one is closed together with
	 * the membership it stands for, by the service of membership.
	 *
	 * @param bool $revokeNotifications false for a caller that owns a transaction; see
	 *   {@see self::deleteByTemplate()}
	 * @return list<int> the requests this call closed
	 */

	public function cancelByUser(int $userId, bool $revokeNotifications = true): array
	{
		return MembershipMutationLock::runManyOrFail(
			array_column($this->requests->listPendingByUser($userId), 'TEMPLATE_ID'),
			fn (): array => $this->cancelByUserUnderLock($userId, $revokeNotifications),
		);
	}

	private function cancelByUserUnderLock(int $userId, bool $revokeNotifications): array
	{
		// One write for the whole set instead of a read and a write per request: the dismissal holds the
		// lock of every copy of the person while this runs. The buttons are taken away afterwards, when
		// the rows are already written - a notification is not brought back by a rollback.
		$closed = $this->requests->closePendingByUser($userId);
		if ($revokeNotifications)
		{
			$this->revokeNotifications($closed);
		}

		return $closed;
	}

	/**
	 * Hands the undecided requests of the copy over to its new owner: they stay as they are, because the
	 * decider is the owner of the copy and nothing else. Only the request of the new owner himself is closed
	 * - there is nobody left to ask.
	 */
	public function moveToNewOwner(int $templateId, int $newOwnerId): array
	{
		return MembershipMutationLock::runManyOrFail(
			[$templateId],
			fn (): array => $this->moveToNewOwnerUnderLock($templateId, $newOwnerId),
		);
	}

	private function moveToNewOwnerUnderLock(int $templateId, int $newOwnerId): array
	{
		$request = $this->requests->findByPair($templateId, $newOwnerId);
		if ($request === null)
		{
			return [];
		}

		if (!in_array($request['STATUS'], AgentAccessRequestTable::getLockingStatuses(), true))
		{
			return [];
		}

		$this->requests->setStatus($request['ID'], AgentAccessRequestTable::STATUS_CLOSED, null);

		return [$request['ID']];
	}

	private function log(string $operation, array $context): void
	{
		$this->getLogger()?->info(self::LOG_MESSAGE, ['operation' => $operation] + $context);
	}

	/**
	 * The journal of the feature is the one of membership ({@see MembershipService::LOGGER_ID}): both write
	 * about the same relation. Null while the channel is switched off - the record is skipped instead of
	 * feeding a logger that discards everything.
	 */
	private function getLogger(): ?LoggerInterface
	{
		if (!$this->loggerResolved)
		{
			$this->loggerResolved = true;
			$this->logger ??= (new LoggerFactory(alwaysReturnLogger: false))->createById(MembershipService::LOGGER_ID);
		}

		return $this->logger;
	}

	/**
	 * @return list<int> the undecided requests of the copy
	 */
	private function listPendingIds(int $templateId): array
	{
		return array_map(
			static fn (array $request): int => (int)$request['ID'],
			$this->requests->listByTemplateAndStatus($templateId, AgentAccessRequestTable::STATUS_PENDING),
		);
	}

	/**
	 * Launched copies this person owns, started or stopped: a request waits for the owner of the copy, and
	 * a stopped copy keeps the requests it has.
	 *
	 * @return list<int>
	 */
	private function findCopiesOfOwner(int $ownerId): array
	{
		if ($ownerId <= 0)
		{
			return [];
		}

		$rows = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('ACTIVATED_BY', $ownerId)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->whereNull('SYSTEM_CODE')
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * Closes the notifications of a decided request: the buttons of the owner go away and the requester
	 * learns the outcome.
	 *
	 * The revoke is skipped for a decision taken by a button - the messenger removes that notification
	 * itself - and performed for every other path, where the buttons would otherwise stay live. The
	 * requester is told only about a decision that changed something.
	 */
	private function closeNotifications(int $requestId, ?bool $isAccepted, bool $revokeOwnerNotification): void
	{
		if (!$this->notification->isAvailable())
		{
			return;
		}

		if ($revokeOwnerNotification)
		{
			try
			{
				$this->notification->revoke($requestId);
			}
			catch (\Throwable)
			{
				$this->log('ownerNotificationRevokeFailed', ['requestId' => $requestId]);
			}
		}

		$request = $this->requests->findById($requestId);
		if ($isAccepted !== null && ($request['IS_OUTCOME_NOTIFIED'] ?? 'Y') !== 'Y')
		{
			$this->deliverRequesterOutcome($requestId, $isAccepted);
		}
	}

	private function deliverRequesterOutcome(int $requestId, bool $isAccepted): void
	{
		$connection = Application::getConnection();
		$transactionOpen = false;
		try
		{
			// IM Add and the delivery mark share the default connection. Neither may survive alone.
			$connection->startTransaction();
			$transactionOpen = true;
			if (!$this->notification->notifyRequester($requestId, $isAccepted)
				|| !$this->requests->markOutcomeNotified($requestId))
			{
				throw new \RuntimeException('Unable to deliver agent access outcome');
			}

			$transactionOpen = false;
			$connection->commitTransaction();
		}
		catch (\Throwable)
		{
			if ($transactionOpen)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (\Throwable)
				{
				}
			}
			$this->log('requesterNotificationFailed', ['requestId' => $requestId]);
		}
	}

	private function findDecisionError(int $templateId, int $deciderId): ?Error
	{
		$ownerId = $this->findLiveCopyOwner($templateId);
		if ($ownerId === null)
		{
			return ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->getCodedError();
		}

		return $ownerId === $deciderId ? null : ErrorMessage::ACCESS_DENIED->getCodedError();
	}

	private function findAdmissionError(int $ownerId): ?Error
	{
		if (!ServiceLocator::getInstance()->get(RegionAvailabilityServiceInterface::class)->isAvailable())
		{
			Loc::loadMessages(dirname(__DIR__, 4) . '/Infrastructure/Controller/Integration/AiAgent/BaseController.php');

			return new Error(
				Loc::getMessage('BIZPROC_AI_AGENT_REGION_AVAILABILITY_ERROR') ?? '',
				'AI_AGENTS_UNAVAILABLE_BY_REGION',
			);
		}

		if (!$this->accessFeature->isAvailable())
		{
			return $this->accessFeature->makeUnavailableByTariffError();
		}

		return $this->isAvailableEmployee($ownerId)
			? null
			: ErrorMessage::AI_AGENT_ACCESS_OWNER_INACTIVE->getCodedError()
		;
	}

	/**
	 * Owner of a copy that can be asked at all: a launched copy of an AI agent (TYPE=Nodes of the AI_AGENT
	 * section, SYSTEM_CODE IS NULL) that is started and switched on. A deleted and a stopped copy both
	 * answer null, and that is the whole meaning of the stale refusal.
	 *
	 * The section is asked for as well: a launched Nodes template outside it is no agent, and an acceptance
	 * would otherwise write the value of the requester into the constants of a template the feature never
	 * spoke about.
	 */
	private function findLiveCopyOwner(int $templateId): ?int
	{
		if ($templateId <= 0)
		{
			return null;
		}

		$query = WorkflowTemplateTable::query()
			->setSelect(['ACTIVATED_BY'])
			->where('ID', $templateId)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->setLimit(1)
		;
		LaunchedCopyQuery::applyActive($query);
		LaunchedCopyQuery::applyAiAgentSection($query);

		$row = $query->fetch();
		if (!is_array($row))
		{
			return null;
		}

		$ownerId = (int)($row['ACTIVATED_BY'] ?? 0);

		return $ownerId > 0 ? $ownerId : null;
	}

	/**
	 * An agent belongs to employees: an external participant, a bot and an account switched off take no part
	 * in a request, neither as the requester nor as the decider.
	 *
	 * Without the module of the intranet the answer is no and not yes: who is an employee is a question only
	 * that module answers, and a portal that cannot answer it has no feature either - the list of the agents
	 * refuses to render without the very same module. Letting everybody through instead would have made the
	 * check of the employee disappear exactly where it cannot be made.
	 */
	private function isAvailableEmployee(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if ($this->userState->filterActive([$userId]) !== [$userId])
		{
			return false;
		}

		return Loader::includeModule('intranet') && \Bitrix\Intranet\Util::isIntranetUser($userId);
	}
}
