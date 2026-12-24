<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * What the trace of a debug session tells about the nodes of the scheme: the rows they lead to, the activities
 * passed after their last start and the nodes whose last start is not passed yet, with the moment of that start.
 */
final class TraceReading
{
	/**
	 * @param array<string, array{start: ?int, outcome: ?int, skip: ?int, error: ?int}> $anchors node name => trace
	 *     row ids, {@see TraceAnchorReader::pick()}
	 * @param array<string, true> $closedActivities activity name => its newest start, outcome or skip is an outcome
	 *     or a skip
	 * @param array<string, int> $openStarts node name => id of the newest start among the activities of the node,
	 *     the activity of that start has no newer outcome or skip
	 * @param array<string, float> $openStartTimes node name => the moment the open start was traced at, unix time
	 *     with fractions; no entry - the row tells no moment
	 */
	public function __construct(
		public readonly array $anchors,
		public readonly array $closedActivities,
		public readonly array $openStarts,
		public readonly array $openStartTimes = [],
	)
	{
	}
}
