<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\EventHandler;

use Bitrix\Bizproc\Infrastructure\Agent\AgentAccessCleanupAgent;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\AccessRequestService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipMutationLock;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Intranet\Entity\User;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Event;
use Bitrix\Main\Result;

/**
 * What becomes of the composition and of the requests when the agent or one of the sides goes away.
 *
 * The removal of the agent clears both tables of it physically: there is nothing left to take part in and
 * nothing left to decide, and the row of the template is gone as well. A dismissal and a deletion of an
 * account are the same event for the feature - the person is gone from the portal - and they work in both
 * directions: his memberships go, his requests and the undecided requests to the copies he owned are closed,
 * because a request without a decider waits forever. Those rows stay where they are: the agent is alive, and
 * the history of the requests to it is worth something.
 *
 * A stopped copy is not touched by any of this: it can be started again, and until then its composition and
 * its requests stay as they are.
 */
class AccessLifecycleEventHandler
{
	/** How often the set of the copies of a dismissal is taken anew before the cause is called a failure. */
	private const LOCK_ATTEMPTS = 3;

	private readonly AccessRequestService $requests;
	private readonly MembershipService $membership;
	private readonly AgentMembershipRepositoryInterface $members;

	public function __construct(
		?AccessRequestService $requests = null,
		?MembershipService $membership = null,
		?AgentMembershipRepositoryInterface $members = null,
	)
	{
		$this->members = $members ?? Container::getAgentMembershipRepository() ?? new AgentMembershipRepository();
		$this->membership = $membership ?? new MembershipService($this->members);
		$this->requests = $requests ?? new AccessRequestService(null, $this->members, $this->membership);
	}

	public static function onAfterWorkflowTemplateDelete(Event $event): void
	{
		$templateId = (int)$event->getParameter('ID');
		if ($templateId <= 0)
		{
			return;
		}

		(new self())->dropTemplate($templateId, onlyIfDeleted: true);
	}

	public static function onAfterUserFire(Event $event): void
	{
		$user = $event->getParameter('user');
		if (!$user instanceof User)
		{
			return;
		}

		$userId = (int)$user->getId();
		if ($userId <= 0)
		{
			return;
		}

		(new self())->retireUser($userId);
	}

	/**
	 * Legacy event of the kernel: an account deleted leaves the same traces a dismissed one does.
	 */
	public static function onUserDelete(int $userId): void
	{
		if ($userId <= 0)
		{
			return;
		}

		(new self())->retireUser($userId);
	}

	/**
	 * Clears the composition and the requests of a removed agent. Both go physically: the row of the template
	 * is deleted the same way, so a request kept by a status would hang on a template id that is gone. The
	 * rows of the composition are not handed to the delayed removal either - the audience the delay waits for
	 * is gone with the copy.
	 *
	 * Both tables are cleared in one transaction: the agent is gone, so no next call over it would ever
	 * finish a clearing that broke off in the middle, and the rows left behind would hang for good.
	 */
	public function dropTemplate(int $templateId, bool $onlyIfDeleted = false): void
	{
		if (!$this->tryDropTemplate($templateId, $onlyIfDeleted))
		{
			AgentAccessCleanupAgent::schedule($templateId);
		}
	}

	public function tryDropTemplate(int $templateId, bool $onlyIfDeleted = false): bool
	{
		return MembershipMutationLock::run($templateId, function () use ($templateId, $onlyIfDeleted): Result {
			$this->dropTemplateUnderLock($templateId, $onlyIfDeleted);

			return new Result();
		})->isSuccess();
	}

	private function dropTemplateUnderLock(int $templateId, bool $onlyIfDeleted): void
	{
		// Every template of the portal passes here, and an ordinary one carries nothing of the feature: two
		// reads by the leading column of the key of the pair spare it the transaction and both clearings.
		// Asked under the lock and not before it: a write that began earlier runs to its end before the lock
		// is granted here, and one that begins later finds the copy gone and refuses - so a template both
		// reads call empty stays empty, and no orphan row is left behind.
		if (!$this->requests->hasAnyByTemplate($templateId) && !$this->members->hasAnyByTemplate($templateId))
		{
			return;
		}

		$connection = Application::getConnection();
		$transactionOpen = false;
		$revoked = [];

		try
		{
			$connection->startTransaction();
			$transactionOpen = true;

			// A current locking read waits for an uncommitted insert of a reused ID, even under MySQL's
			// repeatable-read snapshot. Creation purges the old rows in that same insert transaction.
			if ($onlyIfDeleted && WorkflowTemplateTable::lockRow($templateId))
			{
				$transactionOpen = false;
				$connection->commitTransaction();

				return;
			}

			$revoked = $this->requests->deleteByTemplate($templateId, revokeNotifications: false);

			$this->members->deleteByTemplate($templateId);

			$transactionOpen = false;
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			if ($transactionOpen)
			{
				self::rollbackQuietly($connection);
			}

			throw $exception;
		}

		$this->requests->revokeNotifications($revoked);
	}

	/**
	 * Takes the person out of the feature: his memberships end, his undecided requests are closed and the
	 * undecided requests to the copies he owns are closed too.
	 *
	 * All of it in one transaction: a write that broke off on the third copy used to leave the person a
	 * member of the rest while his requests to the first ones were already closed, and nothing would have
	 * brought that to an end - the person is gone from the portal and the event does not come twice.
	 *
	 * The buttons of the closed requests and the audience of the agents are left to the commit: a
	 * notification is not brought back by a rollback, and the write of the constants opens a transaction of
	 * its own (ADR §3).
	 *
	 * They are left to the release of the locks as well. A person of many copies holds the lock of every one
	 * of them at once, and the messenger and the write of the constants are the slowest part of the whole
	 * dismissal: every operation over those copies would wait for it. The copies are named back out of the
	 * callback and the work is done afterwards - {@see MembershipService::syncAudience()} takes the lock of
	 * its own copy again and reads the composition the base holds by then, so an addition that got in
	 * between is taken into the audience instead of being written over.
	 */
	public function retireUser(int $userId): void
	{
		for ($attempt = 1; ; $attempt++)
		{
			$locked = $this->associatedTemplateIds($userId);
			if ($locked === [])
			{
				// Nothing of the person is tied to the feature, so there is nothing to lock, to write back
				// or to take back either: the dismissal opens no transaction at all.
				return;
			}

			$outcome = MembershipMutationLock::runManyOrFail(
				$locked,
				fn (): ?array => $this->retireUserUnderLock($userId, $locked),
			);
			if ($outcome !== null)
			{
				break;
			}

			if ($attempt >= self::LOCK_ATTEMPTS)
			{
				throw new \RuntimeException('Unable to lock every agent of the retired user');
			}
		}

		[$templateIds, $revoked] = $outcome;

		$this->requests->revokeNotifications($revoked);

		foreach ($templateIds as $templateId)
		{
			$this->logFailedAudienceSync($templateId, $this->membership->syncAudience($templateId));
		}
	}

	/**
	 * The translation of a composition into an audience is best effort here - the dismissal is written and
	 * committed, and a copy whose audience was not reached is brought up to date by the next operation over
	 * it - but its refusal is a fact worth a record. A refused lock of the composition reports itself this
	 * way and no other, so an ignored result would leave the reason nowhere.
	 */
	private function logFailedAudienceSync(int $templateId, Result $result): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		(new LoggerFactory(alwaysReturnLogger: false))
			->createById(MembershipService::LOGGER_ID)
			?->error('bizproc ai agent membership: {operation}', [
				'operation' => 'audienceSyncAfterRetire',
				'templateId' => $templateId,
				'errors' => $result->getErrorMessages(),
			])
		;
	}

	/**
	 * Every copy the dismissal touches: the ones the person takes part in, the ones he owns and the ones he
	 * has asked. The set the locks are taken over, and the set the work under them is checked against.
	 *
	 * @return list<int>
	 */
	private function associatedTemplateIds(int $userId): array
	{
		return array_values(array_unique([
			...array_map(
				static fn (array $member): int => (int)$member['TEMPLATE_ID'],
				$this->members->listByUser($userId),
			),
			...$this->requests->getAffectedTemplateIdsByUser($userId),
		]));
	}

	/**
	 * @param list<int> $lockedTemplateIds the copies the locks are really held over
	 * @return array{0: list<int>, 1: list<int>}|null the copies whose audience is to be brought up to date
	 *   and the requests whose buttons are to be taken away; both empty for a dismissal that was taken back,
	 *   and null for one to be taken again over a set that grew while the locks were being acquired
	 */
	private function retireUserUnderLock(int $userId, array $lockedTemplateIds): ?array
	{
		$members = $this->members->listByUser($userId);

		// The set is read again now that the locks are held: a copy that joined it in between carries no
		// lock of ours, and writing it here would go past the very barrier the dismissal stands on. The
		// whole set is taken anew instead, in the one order that never deadlocks.
		if (array_diff($this->associatedTemplateIds($userId), $lockedTemplateIds) !== [])
		{
			return null;
		}

		$templateIds = [];
		foreach ($members as $member)
		{
			$templateId = (int)$member['TEMPLATE_ID'];
			if ($templateId > 0)
			{
				$templateIds[$templateId] = $templateId;
			}
		}

		$connection = Application::getConnection();
		$transactionOpen = false;
		$revoked = [];

		try
		{
			$connection->startTransaction();
			$transactionOpen = true;

			// The whole composition of the person is written at once and not copy by copy: the dismissal
			// holds the lock of every one of those copies until it commits, so the work under them is
			// counted in queries and not in copies. The actor of the removal is nobody - the person is gone
			// from the portal, and the journal of the composition says so instead of naming whoever
			// happened to run the event.
			$retired = $this->membership->removeManyOfUser($userId, $members, 0);
			if (!$retired->isSuccess())
			{
				self::rollbackQuietly($connection);

				return [[], []];
			}

			$revoked = [
				...$this->requests->cancelByUser($userId, revokeNotifications: false),
				...$this->requests->cancelByOwner($userId, revokeNotifications: false),
			];

			$transactionOpen = false;
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			if ($transactionOpen)
			{
				self::rollbackQuietly($connection);
			}

			throw $exception;
		}

		return [array_values($templateIds), $revoked];
	}

	/**
	 * Takes the writes of a refused clearing back and lets nothing of the rollback itself leave.
	 *
	 * A caller is free to run the event inside a transaction of its own, and a rollback of a nested
	 * transaction returns the rows to its savepoint and throws afterwards. That throw is swallowed on
	 * purpose: answering it with a second rollback would close the transaction of the caller instead of
	 * this one.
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
}
