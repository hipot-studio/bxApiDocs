<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Agent\Duplicate\Search\SearchRunnerAgent;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunIterationState;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunPhase;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Main\Type\DateTime;

/**
 * Assembles the single visible `state` value (API-02) out of the STATUS+PHASE pair a run row
 * stores. That pair is a storage detail (Errata backend, accepted by cross-review): it never
 * leaves this class. `startRun` and `stopRun` reuse the very same envelope, trimmed by the
 * controller, so the word "state" is computed by one code path everywhere it appears on the
 * wire.
 */
final class RunStateView
{
	public const STALLED_HINT_TIMEOUT = 300;

	public function __construct(
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
	)
	{
	}

	/**
	 * @return array{runId: int, state: string, processedItems: int, totalItems: int, processedEntities: ?int,
	 *     totalEntities: ?int, resultIncomplete: bool, incompleteBuckets: int, foundGroups: int,
	 *     skippedBuckets: int, updatedAt: string, isStalled: bool, isAgentAlive: bool,
	 *     errorCode: ?string}|null
	 *     null means the run does not exist — the caller decides what that means (not found,
	 *     someone else's run, or a result the cleaner already removed are all the same to a reader).
	 */
	public function forRun(int $runId): ?array
	{
		$run = $this->runs->getById($runId);

		return $run === null || !$this->runs->isResultReadable($run) ? null : $this->build($run);
	}

	/**
	 * Active run wins; with none, falls back to the user's last run of the type in whatever state
	 * it finished. Without the fallback, a user returning to the list after a search finishes
	 * would get `runId: null` and never learn the search is done — the first notification layer
	 * is unreachable without this.
	 *
	 * @return array{runId: int, state: string, processedItems: int, totalItems: int, processedEntities: ?int,
	 *     totalEntities: ?int, resultIncomplete: bool, incompleteBuckets: int, foundGroups: int,
	 *     skippedBuckets: int, updatedAt: string, isStalled: bool, isAgentAlive: bool,
	 *     errorCode: ?string}|array{runId: null}
	 */
	public function forCurrentRunOfType(int $userId, int $entityTypeId): array
	{
		$run = $this->runs->findActiveByUserAndType($userId, $entityTypeId)
			?? $this->runs->findLastByUserAndType($userId, $entityTypeId)
		;

		return $run === null ? ['runId' => null] : $this->build($run);
	}

	/** One place that turns the storage pair into a wire state. */
	public static function visibleState(RunStatus $status, RunPhase $phase): string
	{
		return match (true)
		{
			$status === RunStatus::Waiting || $status === RunStatus::Running => match ($phase)
			{
				RunPhase::Preparing => 'preparing',
				RunPhase::Counting => 'waiting',
				RunPhase::Keys => 'collecting_keys',
				RunPhase::Groups => 'grouping',
				RunPhase::AutoMerge => 'auto_merging',
			},
			$status === RunStatus::Deferred => 'deferred',
			$status === RunStatus::Stopping => 'stopping',
			$status === RunStatus::Stopped => 'stopped',
			$status === RunStatus::Done => 'done',
			$status === RunStatus::Failed => 'failed',
			$status === RunStatus::Cancelled => 'cancelled',
		};
	}

	private function build(array $run): array
	{
		$status = RunStatus::from($run['STATUS']);
		$phase = RunPhase::from($run['PHASE']);
		$processedEntities = EntityProgress::processedEntities($run);
		$iteration = RunIterationState::fromJson($run['AUTO_MERGE_PICK_STATE'] ?? null);
		$incompleteBuckets = (int)$run['SKIPPED_BUCKETS'] + $iteration->priorSkippedBuckets;

		/** @var DateTime $updatedAt */
		$updatedAt = $run['UPDATED_AT'];

		$view = [
			'runId' => (int)$run['ID'],
			'state' => self::visibleState($status, $phase),
			'processedItems' => (int)$run['PROCESSED_ITEMS'],
			'totalItems' => (int)$run['TOTAL_ITEMS'],
			'processedEntities' => $processedEntities,
			'totalEntities' => $run['TOTAL_ENTITIES'] !== null ? (int)$run['TOTAL_ENTITIES'] : null,
			'resultIncomplete' => $incompleteBuckets > 0,
			'incompleteBuckets' => $incompleteBuckets,
			'foundGroups' => (int)$run['FOUND_GROUPS'],
			'skippedBuckets' => $incompleteBuckets,
			'updatedAt' => (clone $updatedAt)->toUserTime()->format(\DATE_ATOM),
			// A run that is not active any more is done, not stalled — a finished run only
			// "looks old" because nothing touches UPDATED_AT after it.
			'isStalled' => $status->isActive() && (time() - $updatedAt->getTimestamp()) > self::STALLED_HINT_TIMEOUT,
			'isAgentAlive' => SearchRunnerAgent::isRegistered(),
			'errorCode' => $run['ERROR_CODE'] !== null ? (string)$run['ERROR_CODE'] : null,
		];
		return $view;
	}
}
