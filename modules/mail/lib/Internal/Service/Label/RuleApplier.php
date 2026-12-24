<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Mail\Helper\Label\LabelsFeature;
use Bitrix\Mail\Integration\HumanResources\NodeAccessCodeResolver;
use Bitrix\Mail\Integration\HumanResources\NodeMemberService;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internals\MailboxAccessTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\MailMessageUidTable;
use Bitrix\Main\Access\AccessCode;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserAccessTable;

/**
 * Applies the auto-label rules of a mailbox to one message. Runs outside the sync tick, on the
 * mail_label_rules queue, so the message is re-read here instead of travelling in the queue message:
 * by the time it is processed the message may be gone and the readers of the mailbox may have changed.
 *
 * Labels are attached only through LabelService; this service never writes bindings or counters itself.
 */
class RuleApplier
{
	protected const OWNER_PAGE_SIZE = 100;

	private RuleMatcher $matcher;
	private ?LabelService $labelService;
	private ?LabelRuleService $ruleService;

	public function __construct(
		?RuleMatcher $matcher = null,
		?LabelService $labelService = null,
		?LabelRuleService $ruleService = null,
	)
	{
		$this->matcher = $matcher ?? new RuleMatcher();
		$this->labelService = $labelService;
		$this->ruleService = $ruleService;
	}

	public function hasApplicableRules(int $mailboxId, int $ruleGeneration): bool
	{
		if ($mailboxId <= 0 || $ruleGeneration < 0)
		{
			return false;
		}

		$ownerId = MailboxTable::getOwnerId($mailboxId);
		$access = $this->parseAccessCodes($this->getMailboxAccessCodes($mailboxId));
		if ($this->getRuleService()->hasRuleForOwners(
			$mailboxId,
			$ruleGeneration,
			array_merge([$ownerId], $access['direct']),
		))
		{
			return true;
		}
		if (
			$access['departments'] === []
			&& $access['recursiveDepartments'] === []
			&& $access['other'] === []
		)
		{
			return false;
		}

		$ownerPages = $this->getRuleService()->iterateApplicableLabelOwners(
			$mailboxId,
			ruleGeneration: $ruleGeneration,
			pageSize: static::OWNER_PAGE_SIZE,
		);
		foreach ($ownerPages as $pageNumber => $labelOwners)
		{
			// A second page means the exact group/department check would be unbounded on the arrival path.
			// Queue conservatively; the asynchronous worker keeps the exact paged filtering.
			if ($pageNumber > 0)
			{
				return true;
			}

			if ($this->filterAllowedOwnerIds(array_values($labelOwners), $ownerId, $access) !== [])
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A job carrying the rule generation resolves the readers, their labels and their rules first and
	 * reads the message only for a rule to match: on a portal with rules every fresh arrival is queued,
	 * mailboxes whose readers have none included. Jobs queued before generations keep their order - the
	 * portal-wide rule gate, then the message, whose stored date bounds the rules when nothing else does.
	 *
	 * @param int[]|null $ruleIds
	 * @param array<int, int>|null $ruleVersions
	 * @param int|null $ruleGeneration When set, the other boundaries are not applied.
	 * @throws MessageNotLinkedException When no copy of the message can be found at all, see
	 *         loadMessageWithLiveUidLink(). The caller decides what a retry costs.
	 */
	public function apply(
		int $mailboxId,
		int $messageId,
		?int $maxRuleId = null,
		?array $ruleIds = null,
		?array $ruleVersions = null,
		?int $ruleGeneration = null,
	): void
	{
		if (!LabelsFeature::isEnabled() || $mailboxId <= 0 || $messageId <= 0)
		{
			return;
		}

		$message = null;
		$arrivedAt = null;
		if ($ruleGeneration === null)
		{
			// Exact empty snapshots need no reads; older jobs retain the cheap portal-wide rule gate.
			if ($ruleIds === [] || ($ruleIds === null && !$this->getRuleService()->hasAnyRule()))
			{
				return;
			}

			$message = $this->loadMessageWithLiveUidLink($mailboxId, $messageId);
			if ($message === null)
			{
				return;
			}
			$arrivedAt = $message['DATE_INSERT'];
		}

		$context = null;
		$matchedLabelIds = [];
		$ruleChunks = $this->readRuleChunks(
			$mailboxId,
			$maxRuleId,
			$arrivedAt,
			$ruleIds,
			$ruleVersions,
			$ruleGeneration,
		);
		foreach ($ruleChunks as $rules)
		{
			$message ??= $this->loadMessageWithLiveUidLink($mailboxId, $messageId);
			if ($message === null)
			{
				return;
			}

			// Built once per message and reused by every rule of every reader.
			$context ??= $this->buildContext($message);
			foreach ($rules as $rule)
			{
				if ($this->ruleHolds($rule, $context))
				{
					$matchedLabelIds[(int)$rule['LABEL_ID']] = true;
				}
			}
		}

		if ($matchedLabelIds !== [])
		{
			// One call for the labels of every reader: assignByRules takes a set of labels, drops those
			// outside the mailbox itself and recounts all of them in one aggregate, so the readers of a
			// shared mailbox cost the same write as its owner alone.
			$this->getLabelService()->assignByRules($mailboxId, $messageId, array_keys($matchedLabelIds));
		}
	}

	/**
	 * The rules of the current readers, never empty chunks. Applicable label owners are read first, so
	 * resolving a department sees only a bounded page of users who can contribute a rule.
	 *
	 * @param int[]|null $ruleIds
	 * @param array<int, int>|null $ruleVersions
	 * @return \Generator<array<int, array{ID: int, LABEL_ID: int, CONDITIONS: array<int, array<string, string>>}>>
	 */
	private function readRuleChunks(
		int $mailboxId,
		?int $maxRuleId,
		?DateTime $arrivedAt,
		?array $ruleIds,
		?array $ruleVersions,
		?int $ruleGeneration,
	): \Generator
	{
		foreach ($this->readApplicableLabelIdChunks(
			$mailboxId,
			$maxRuleId,
			$arrivedAt,
			$ruleIds,
			$ruleVersions,
			$ruleGeneration,
		) as $labelIds)
		{
			$rules = $this->getRuleService()->getRulesByLabelIds(
				$labelIds,
				$maxRuleId,
				$arrivedAt,
				$ruleIds,
				$ruleVersions,
				$ruleGeneration,
			);
			if ($rules !== [])
			{
				yield $rules;
			}
		}
	}

	/**
	 * Applicable labels, bounded by owner pages before any department membership is resolved.
	 *
	 * @param int[]|null $ruleIds
	 * @param array<int, int>|null $ruleVersions
	 * @return \Generator<int[]>
	 */
	private function readApplicableLabelIdChunks(
		int $mailboxId,
		?int $maxRuleId,
		?DateTime $arrivedAt,
		?array $ruleIds,
		?array $ruleVersions,
		?int $ruleGeneration,
	): \Generator
	{
		$ownerId = MailboxTable::getOwnerId($mailboxId);
		$accessCodes = $this->getMailboxAccessCodes($mailboxId);
		$access = $this->parseAccessCodes($accessCodes);
		$onlyDirectReaders = array_filter(
			$accessCodes,
			static fn (string $code): bool => preg_match('/^U[0-9]+$/D', $code) !== 1,
		) === [];
		$ownerIds = $onlyDirectReaders
			? array_values(array_unique(array_merge([$ownerId], $access['direct'])))
			: null;
		$ownerPages = $this->getRuleService()->iterateApplicableLabelOwners(
			$mailboxId,
			$maxRuleId,
			$arrivedAt,
			$ruleIds,
			$ruleVersions,
			$ruleGeneration,
			static::OWNER_PAGE_SIZE,
			$ownerIds,
		);

		foreach ($ownerPages as $labelOwners)
		{
			$allowedOwnerIds = $this->filterAllowedOwnerIds(array_values($labelOwners), $ownerId, $access);
			if ($allowedOwnerIds === [])
			{
				continue;
			}

			$allowedOwnerSet = array_fill_keys($allowedOwnerIds, true);
			$labelIds = [];
			foreach ($labelOwners as $labelId => $labelOwnerId)
			{
				if (isset($allowedOwnerSet[$labelOwnerId]))
				{
					$labelIds[] = (int)$labelId;
				}
			}

			if ($labelIds !== [])
			{
				yield $labelIds;
			}
		}
	}

	/**
	 * A rule that blew up narrows nothing down and must not take the rest of the rules with it.
	 *
	 * @param array{LABEL_ID: int, CONDITIONS: array<int, array{TYPE: string, VALUE: string}>} $rule
	 * @param array<string, mixed> $context
	 */
	private function ruleHolds(array $rule, array $context): bool
	{
		try
		{
			return $this->matcher->matches($rule['CONDITIONS'], $context);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return false;
		}
	}

	/**
	 * The message as the queue message names it, but only while it is still readable: a message whose
	 * every copy is deleted or hidden left the mailbox while the queue message was waiting. A message
	 * with no copy at all is a third case, and the caller is asked to come back for it.
	 *
	 * @throws MessageNotLinkedException When no copy of the message can be found at all.
	 * @return array<string, mixed>|null
	 */
	private function loadMessageWithLiveUidLink(int $mailboxId, int $messageId): ?array
	{
		if ($mailboxId <= 0 || $messageId <= 0)
		{
			return null;
		}

		$message = MailMessageTable::getRow([
			'select' => [
				'ID',
				'DATE_INSERT',
				'SUBJECT',
				'FIELD_FROM',
				'FIELD_TO',
				'FIELD_CC',
				'FIELD_BCC',
				'ATTACHMENTS',
				'OPTIONS',
			],
			'filter' => [
				'=ID' => $messageId,
				'=MAILBOX_ID' => $mailboxId,
			],
		]);
		if ($message === null)
		{
			return null;
		}

		if ($this->findUidRow($mailboxId, $messageId, liveOnly: true) !== null)
		{
			return $message;
		}

		// No copy at all covers two states for synced mail. Either the tick has not linked the message yet - it
		// publishes the queue message while storing the mail and writes MESSAGE_ID into the copy only
		// afterwards - or every copy was deleted outright, the way deleteList() and the mailbox
		// cascade delete them, as opposed to the soft delete that leaves DELETE_TIME behind. Coming
		// back is asked for the first; the second spends the attempts of the caller and ends up
		// unlabelled, which is the answer it would have got anyway.
		if ($this->findUidRow($mailboxId, $messageId, liveOnly: false) === null)
		{
			// SMTPD stores the message directly and has no UID copy to link.
			$mailbox = MailboxTable::query()
				->setSelect(['SERVER_TYPE'])
				->where('ID', $mailboxId)
				->setLimit(1)
				->fetch()
			;
			if (($mailbox['SERVER_TYPE'] ?? '') === 'smtp')
			{
				return $message;
			}

			throw new MessageNotLinkedException(
				sprintf('Message %u of mailbox %u has no copy of its own', $messageId, $mailboxId),
			);
		}

		return null;
	}

	/**
	 * The second read happens only when the first one found nothing, so a message that is where it
	 * belongs still costs one query.
	 *
	 * @param bool $liveOnly Whether to skip the copies deleted or hidden from the mailbox.
	 * @return array<string, mixed>|null
	 */
	private function findUidRow(int $mailboxId, int $messageId, bool $liveOnly): ?array
	{
		$filter = [
			'=MAILBOX_ID' => $mailboxId,
			'=MESSAGE_ID' => $messageId,
		];

		if ($liveOnly)
		{
			$filter['=DELETE_TIME'] = 0;
			$filter['!@IS_OLD'] = MailMessageUidTable::HIDDEN_STATUSES;
			// The worker can outlive a source switch performed in another process.
			GenerationScope::invalidateActivePointerCache($mailboxId);
			$filter = GenerationScope::forMailbox($mailboxId)->apply($filter);
		}

		return MailMessageUidTable::getRow([
			'select' => ['ID'],
			'filter' => $filter,
		]);
	}

	/**
	 * @param string[] $accessCodes
	 * @return array{direct: int[], departments: int[], recursiveDepartments: int[], other: string[]}
	 */
	private function parseAccessCodes(array $accessCodes): array
	{
		$directIds = [];
		$departmentCodes = [];
		$departmentWithSubCodes = [];
		$otherCodes = [];

		foreach ($accessCodes as $code)
		{
			if (preg_match('/' . AccessCode::AC_USER . '/', (string)$code, $matches))
			{
				$directIds[(int)$matches[2]] = true;
			}
			elseif (preg_match('/' . AccessCode::AC_ALL_DEPARTMENT . '/', (string)$code))
			{
				$departmentWithSubCodes[] = (string)$code;
			}
			elseif (preg_match('/' . AccessCode::AC_DEPARTMENT . '/', (string)$code))
			{
				$departmentCodes[] = (string)$code;
			}
			else
			{
				$otherCodes[] = (string)$code;
			}
		}

		return [
			'direct' => array_keys($directIds),
			'departments' => $this->resolveDepartmentNodeIds(array_values(array_unique($departmentCodes))),
			'recursiveDepartments' => $this->resolveDepartmentNodeIds(
				array_values(array_unique($departmentWithSubCodes)),
			),
			'other' => array_values(array_unique($otherCodes)),
		];
	}

	/**
	 * @param int[] $candidateOwnerIds
	 * @param array{direct: int[], departments: int[], recursiveDepartments: int[], other: string[]} $access
	 * @return int[]
	 */
	private function filterAllowedOwnerIds(array $candidateOwnerIds, int $ownerId, array $access): array
	{
		$candidates = [];
		foreach ($candidateOwnerIds as $candidateOwnerId)
		{
			$candidateOwnerId = (int)$candidateOwnerId;
			if ($candidateOwnerId > 0)
			{
				$candidates[$candidateOwnerId] = true;
			}
		}
		if ($candidates === [])
		{
			return [];
		}

		$allowed = [];
		if (isset($candidates[$ownerId]))
		{
			$allowed[$ownerId] = true;
		}
		foreach ($access['direct'] as $userId)
		{
			if (isset($candidates[$userId]))
			{
				$allowed[$userId] = true;
			}
		}

		$candidateIds = array_keys($candidates);
		foreach (array_chunk($access['other'], static::OWNER_PAGE_SIZE) as $codeChunk)
		{
			$rows = UserAccessTable::query()
				->setSelect(['USER_ID'])
				->whereIn('USER_ID', $candidateIds)
				->whereIn('ACCESS_CODE', $codeChunk)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$allowed[(int)$row['USER_ID']] = true;
			}
		}

		if ($access['departments'] !== [])
		{
			foreach ($this->filterUsersByDepartmentIds($candidateIds, $access['departments'], false) as $userId)
			{
				$allowed[(int)$userId] = true;
			}
		}

		if ($access['recursiveDepartments'] !== [])
		{
			$recursiveUsers = $this->filterUsersByDepartmentIds(
				$candidateIds,
				$access['recursiveDepartments'],
				true,
			);
			foreach ($recursiveUsers as $userId)
			{
				$allowed[(int)$userId] = true;
			}
		}

		return array_keys($allowed);
	}

	/**
	 * @param string[] $accessCodes
	 * @return int[]
	 */
	protected function resolveDepartmentNodeIds(array $accessCodes): array
	{
		return NodeAccessCodeResolver::resolveNodeIds($accessCodes);
	}

	/**
	 * @param int[] $userIds
	 * @param int[] $departmentIds
	 * @return int[]
	 */
	protected function filterUsersByDepartmentIds(
		array $userIds,
		array $departmentIds,
		bool $withSubDepartments,
	): array
	{
		return NodeMemberService::filterUsersByDepartmentIds(
			$userIds,
			$departmentIds,
			$withSubDepartments,
			false,
		);
	}

	/**
	 * @return string[]
	 */
	private function getMailboxAccessCodes(int $mailboxId): array
	{
		return array_column(
			MailboxAccessTable::getList([
				'select' => ['ACCESS_CODE'],
				'filter' => ['=MAILBOX_ID' => $mailboxId],
			])->fetchAll(),
			'ACCESS_CODE',
		);
	}

	/**
	 * The conditions rest on the message itself, not on who is matching it.
	 *
	 * @param array<string, mixed> $message
	 * @return array<string, mixed>
	 */
	private function buildContext(array $message): array
	{
		return [
			'senderEmail' => \CMailUtil::ExtractMailAddress((string)($message['FIELD_FROM'] ?? '')),
			'recipientEmails' => $this->extractRecipients($message),
			'subject' => (string)($message['SUBJECT'] ?? ''),
			'hasAttachments' => $this->hasAttachments($message),
		];
	}

	/**
	 * Attachments are downloaded lazily unless the mailbox says otherwise, and until they arrive
	 * ATTACHMENTS stays at zero: the parts counted when the message was stored are the other half of
	 * the answer. The whole module reads the pair, and a rule reading one half of it would both miss
	 * the messages that carry files and label them as carrying none.
	 *
	 * @param array<string, mixed> $message
	 */
	private function hasAttachments(array $message): bool
	{
		if ((int)($message['ATTACHMENTS'] ?? 0) > 0)
		{
			return true;
		}

		$options = $message['OPTIONS'] ?? [];

		return is_array($options) && (int)($options['attachments'] ?? 0) > 0;
	}

	/**
	 * The three address fields make one notion of recipients here, the same way the rest of the module
	 * reads them. FIELD_BCC matters most of the three: besides the blind copies it carries
	 * X-Original-Rcpt-to, the address the message was delivered to, and a shared alias reaches the
	 * mailbox in the envelope alone.
	 *
	 * @param array<string, mixed> $message
	 * @return string[]
	 */
	private function extractRecipients(array $message): array
	{
		$recipients = array_merge(
			\CMailUtil::extractAllMailAddresses((string)($message['FIELD_TO'] ?? '')),
			\CMailUtil::extractAllMailAddresses((string)($message['FIELD_CC'] ?? '')),
			\CMailUtil::extractAllMailAddresses((string)($message['FIELD_BCC'] ?? '')),
		);

		return array_values(array_unique(array_filter(
			$recipients,
			static fn (string $email): bool => $email !== '',
		)));
	}

	private function getLabelService(): LabelService
	{
		return $this->labelService ??= new LabelService();
	}

	private function getRuleService(): LabelRuleService
	{
		return $this->ruleService ??= new LabelRuleService();
	}
}
