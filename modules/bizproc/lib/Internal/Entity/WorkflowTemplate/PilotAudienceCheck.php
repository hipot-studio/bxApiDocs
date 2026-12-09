<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\WorkflowTemplate;

/**
 * The answer the audience of the pilot gave at one start, and nothing else. The absence of an answer is
 * not a case of this enum: it is the null of {@see VersionChoice::$audienceCheck}, and it means the
 * question was never asked - an automatic start, a child process, a debug run, a portal with the feature
 * switched off. Keeping "never asked" outside the values is what makes the coverage divergence countable:
 * the whole automatic traffic of a portal stays out of the denominator instead of landing in it as "did
 * not belong".
 *
 * Unavailable is the refusal of the audience service, and it is neither "belonged" nor "did not belong":
 * the start went on over the common version, but nobody knows which version it was entitled to.
 *
 * {@see AudienceMatch} stays the dictionary of the product paths and answers a different question -
 * which version acts for the employee. This one is the record kept for the diagnostics
 */
enum PilotAudienceCheck: string
{
	case Matched = 'matched';
	case NotMatched = 'not_matched';
	case Unavailable = 'unavailable';
}
