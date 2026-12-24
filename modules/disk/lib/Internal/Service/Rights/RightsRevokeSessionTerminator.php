<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Rights;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\Infrastructure\Agent\RightsRevokeSessionTerminationAgent;
use Bitrix\Disk\Internal\Service\SessionTermination\SubtreeSessionTerminator;
use Bitrix\Main\Application;

/**
 * Ends the sessions of editing that a revoke of rights has left without a right behind them, the way the
 * popup "Access" does it after a save: a recipient whose right was taken back must not go on editing the
 * document in an editor opened before.
 *
 * Whether a session still has its right is read from the materialized rights, which RightsManager rebuilds
 * in background jobs of its own. The job below therefore runs after those - its priority is below every one
 * RightsManager hands out - and the boards inside a folder are looked for there as well, so that the request
 * that revoked the rights does not walk the subtree. For the same reason a session opened on a portion after its
 * sessions have been read is none of the pass's business: it is opened by someone with the right, since the pass
 * runs after the rights have been rebuilt.
 *
 * How the subtree is gone over - passes bounded in time, portions, the documents being edited first - is told by
 * {@see SubtreeSessionTerminator}.
 */
class RightsRevokeSessionTerminator extends SubtreeSessionTerminator
{
	/**
	 * Ends the sessions left without a right after the response has been sent.
	 *
	 * A round of the agent is put first, as a safeguard: should the process die in the middle of the pass, the
	 * agent goes over the subtree anyway. What the pass leaves open replaces it, and a pass with nothing left open
	 * takes it away. The agent is one per object and belongs to the revoke which put it last: a pass of an earlier
	 * revoke of the same object, ending later, leaves that agent as it is, since its cursor and its end tell nothing
	 * of the documents it went over before the later revoke took the right away.
	 */
	public function scheduleFor(BaseObject $object, int $operatorId): void
	{
		Application::getInstance()->addBackgroundJob(
			function () use ($object): void {
				$objectId = (int)$object->getId();
				$revoke = $this->createRevokeId();
				$this->scheduleRetry($objectId, new RightsRevokeTerminationCursor(), $revoke);

				$cursor = $this->terminateAll($object, null, self::FIRST_PASS_TIME_BUDGET);
				$this->settleRetry($objectId, $revoke, $cursor);
			},
			[],
			self::JOB_PRIORITY,
		);
	}

	protected function terminateBy(SessionTerminationService $service): void
	{
		$service->terminateSessionsWithInsufficientRights();
	}

	protected function scheduleRetry(int $objectId, RightsRevokeTerminationCursor $cursor, int $revoke): void
	{
		RightsRevokeSessionTerminationAgent::schedule($objectId, $cursor, $revoke);
	}

	/**
	 * @param RightsRevokeTerminationCursor|null $cursor what the pass of the revoke has left open, null for nothing
	 */
	protected function settleRetry(int $objectId, int $revoke, ?RightsRevokeTerminationCursor $cursor): void
	{
		RightsRevokeSessionTerminationAgent::settle($objectId, $revoke, $cursor);
	}

	/**
	 * Tells the revokes of one object apart; it is kept in the name of the agent, so it is a positive integer.
	 */
	protected function createRevokeId(): int
	{
		return random_int(1, 2147483647);
	}
}
