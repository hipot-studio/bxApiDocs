<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document;

/**
 * A service of an engine whose termination a pass bounded in time can limit and repeat: it asks before every request
 * to the server of its engine whether there is still time for it, tells whether it stopped for the lack of time, and
 * keeps what the server did not take for a later round. See
 * {@see \Bitrix\Disk\Internal\Service\SessionTermination\SubtreeSessionTerminator}.
 */
interface BoundedSessionTerminationService extends SessionTerminationService
{
	/**
	 * Keeps the record of a session whose request the server did not take for a caller which repeats the
	 * termination later.
	 */
	public function keepSessionsOnFailedDrop(): void;

	/**
	 * Asks before every request to the server whether there is still time for it. A request whose waits the service
	 * can bound - a lock, a network call - is bounded by the deadline as well, so that a wait started in time does
	 * not carry the pass past it.
	 *
	 * @param \Closure $mayStartDrop `fn(): bool`
	 * @param float|null $deadline the end of the time of the pass, a timestamp of microtime(true); null for none
	 */
	public function limitDropsBy(\Closure $mayStartDrop, ?float $deadline = null): void;

	/**
	 * Tells whether the last termination stopped for the lack of time with sessions to end not gone over yet.
	 */
	public function wasInterrupted(): bool;

	/**
	 * Tells whether the last termination left sessions open because the server did not take a request.
	 */
	public function hasSessionsLeftOpen(): bool;
}
