<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Contract;

/**
 * A source of the run scanner: selects the candidates of a scanner node and decides each of them. Locking, quotas,
 * limits, marks, the matching of the candidates with the subscriptions, access and delivery belong to the scanner,
 * so a source knows nothing of them.
 *
 * The scanner creates a source by its class name ({@see RunScanTrigger::getRunScanSourceClass()}) with no arguments.
 */
interface RunScanSource
{
	/**
	 * Reads one batch of candidates for all the subscriptions of the query, by its mode ({@see RunScanQuery}), at
	 * most $query->limit of them and after $query->after: the candidates of the templates of every subscription,
	 * idle for the lowest threshold of them, whatever marks the scanner holds. A source whose queue is long reads it
	 * by windows: it tells in the batch how far it has read, and the scanner goes on from there even if the window
	 * held no candidate.
	 */
	public function fetch(RunScanQuery $query): RunScanBatch;

	/**
	 * Decides a candidate at the moment of the pass and builds the payload of its firing. A check that has to unpack
	 * the state of the run asks $budget first and answers {@see RunScanVerdict::exhausted()} when it is refused.
	 */
	public function check(
		RunScanCandidate $candidate,
		RunScanSubscription $subscription,
		RunScanBudget $budget,
	): RunScanVerdict;

	/**
	 * Whether the candidates come from outside of the run instances: then the scanner finds the excluded runs
	 * (the marker of the base, debugging, test runs) itself before the delivery.
	 */
	public function readsOutsideInstance(): bool;

	/**
	 * Picks the delivery marks of the source the cleanup may delete: those of episodes that are over.
	 *
	 * @param array<int, array{workflowId: string, episodeKey: string}> $marks mark id => mark
	 * @return list<int> ids of the obsolete marks
	 */
	public function filterObsoleteMarks(array $marks): array;
}
