<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Async\Message;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

/**
 * Carries the generation of the rules seen at arrival. Jobs queued before it keep their own boundary:
 * rule identities with condition versions, rule identities, the highest rule identifier or none.
 */
class ApplyLabelRulesMessage extends AbstractMessage
{
	/**
	 * @param int[]|null $ruleIds Null identifies a job produced before exact arrival snapshots.
	 * @param array<int, int>|null $ruleVersions Null retains the conditions behavior of older jobs.
	 * @param int|null $ruleGeneration Null identifies a job produced before rule generations; when set,
	 *        the other boundaries are not applied.
	 */
	public function __construct(
		public readonly int $mailboxId,
		public readonly int $messageId,
		public readonly ?int $maxRuleId = null,
		public readonly ?array $ruleIds = null,
		public readonly ?array $ruleVersions = null,
		public readonly ?int $ruleGeneration = null,
	)
	{
	}
}
