<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Model\MartaSessionTable;
use Bitrix\AiAssistant\Core\Regeneration\Repository\AnswerVersionChatStateRepository;
use Bitrix\AiAssistant\Core\Regeneration\Repository\AnswerVersionRepository;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\Im\Model\MessageTable;
use RuntimeException;
use Throwable;

class AnswerVersionService
{
	public const CLIENT_CAPABILITY = 'answer_versions_v1';
	private const RESERVATION_SECONDS = 120;
	private const ACTIVE_STATES = ['reserved', 'submitting', 'accepted', 'unknown', 'delivering'];
	private const ATTEMPT_STATES = [...self::ACTIVE_STATES, 'success', 'failed', 'stopped'];
	private const ANALYTICS_EVENTS = [
		'start', 'accepted', 'refused', 'failed', 'stopped', 'successfulV2', 'activeDuplicate',
	];

	public function __construct(
		private readonly AnswerVersionRepository $repository,
		private readonly AnswerVersionChatStateRepository $chatState,
		private readonly MessageParamsRepository $params,
		private readonly Feature $feature,
		private readonly AnalyticsService $analytics,
	)
	{
	}

	public function isEnabled(): bool
	{
		return $this->feature->isAnswerVersionsEnabled();
	}

	public function getChain(int $triggerId): ?array
	{
		$chain = $this->repository->getChain($triggerId);
		if ($chain !== null)
		{
			$this->validateChain($chain);
		}

		return $chain;
	}

	/** Presence, including an orphaned reference, prevents destructive legacy fallback. */
	public function isVersionedMessage(int $messageId): bool
	{
		return $this->params->hasAnswerVersionState($messageId);
	}

	public function getPermissions(array $chain, int $userId): array
	{
		return $this->getPermissionsForChains([$chain], $userId)[$chain['triggerMessageId']];
	}

	public function getPermissionsForChains(array $chains, int $userId): array
	{
		$states = [];
		$result = [];
		foreach ($chains as $chain)
		{
			$this->validateChain($chain);
			$chatId = $chain['chatId'];
			$states[$chatId] ??= $this->getChatState($chatId);
			$result[$chain['triggerMessageId']] = $this->permissions($chain, $userId, $states[$chatId]);
		}

		return $result;
	}

	private function permissions(array $chain, int $userId, array $state): array
	{
		$eligible = $chain['authorId'] === $userId && $chain['frozenByTurn'] === null
			&& $state['pendingContinuation'] === null
			&& in_array($chain['triggerMessageId'], $state['openTriggerIds'], true)
			&& ($state['lastAcceptedTurnId'] ?? 0) <= $chain['triggerMessageId'];

		return [
			'canSelect' => $eligible && $chain['successful2'],
			'canRegenerate' => $eligible && $this->feature->isAnswerVersionsEnabled()
				&& !$chain['successful2'] && !$this->isActive($chain)
				&& ($chain['currentAttempt']['state'] ?? null) !== 'stopped',
		];
	}

	public function select(int $userId, int $triggerId, int $version, int $expectedRevision): array
	{
		$chain = $this->getChain($triggerId);
		if ($chain === null || $chain['authorId'] !== $userId)
		{
			throw new RuntimeException('ACCESS_DENIED');
		}
		$this->recoverUnboundReservations($chain['chatId']);
		$changed = false;
		$result = $this->chatState->transaction($chain['chatId'], [$triggerId], function () use (
			$triggerId, $userId, $version, $expectedRevision, &$changed,
		): array {
			$chain = $this->getChain($triggerId);
			if ($chain === null || $chain['authorId'] !== $userId || $this->isTriggerDeleted($triggerId))
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
			if (!in_array($version, [1, 2], true) || ($chain['v' . $version]['status'] ?? null) !== 'success')
			{
				throw new RuntimeException('INVALID_VERSION');
			}
			if ($chain['revision'] !== $expectedRevision)
			{
				throw new RuntimeException('REVISION_CONFLICT');
			}
			$state = $this->getChatState($chain['chatId']);
			if ($chain['frozenByTurn'] !== null || ($state['lastAcceptedTurnId'] ?? 0) > $triggerId)
			{
				throw new RuntimeException('SELECTION_FROZEN');
			}
			if ($state['pendingContinuation'] !== null)
			{
				throw new RuntimeException('CONTINUATION_RESERVED');
			}
			if (!$this->permissions($chain, $userId, $state)['canSelect'])
			{
				throw new RuntimeException('NOT_ELIGIBLE');
			}
			if ($chain['selectedVersion'] !== $version)
			{
				$chain['selectedVersion'] = $version;
				$chain['revision']++;
				$this->repository->saveChain($triggerId, $chain['chatId'], $chain);
				$changed = true;
			}

			return $chain;
		});
		if ($changed)
		{
			$this->notifyChanged($result, 'selection');
		}

		return $result;
	}

	public function getContinuation(int $turnId): ?array
	{
		$snapshot = $this->repository->getContinuation($turnId);
		if ($snapshot === null)
		{
			return null;
		}
		if (($snapshot['schemaVersion'] ?? null) !== 1 || !is_string($snapshot['id'] ?? null)
			|| $snapshot['id'] === ''
			|| !in_array($snapshot['state'] ?? null, ['reserved', 'accepted', 'rejected', 'unknown'], true)
			|| !is_array($snapshot['choices'] ?? null) || !is_array($snapshot['promptChoices'] ?? null)
			|| !is_array($snapshot['member'] ?? null) || ($snapshot['member']['turnId'] ?? null) !== $turnId)
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		$this->validateMember($snapshot['member']);
		$this->validateChoices($snapshot['choices']);
		$this->validateChoices($snapshot['promptChoices']);

		return $snapshot;
	}

	public function needsContinuation(int $chatId): bool
	{
		return $this->isEnabled();
	}

	public function needsContinuationPromptReferences(int $chatId): bool
	{
		$state = $this->chatState->get($chatId);

		return $state !== null && ($this->hasRecordedChains($state) !== false || $state['openTriggerIds'] !== []
			|| $state['lastFrozenTriggerId'] !== null || ($state['pendingContinuation']['choices'] ?? []) !== []);
	}

	public function rejectUnsubmittedContinuation(int $chatId, int $turnId, ?string $contextId = null): void
	{
		if (!$this->isEnabled())
		{
			return;
		}
		$snapshot = $this->getContinuation($turnId);
		if ($snapshot !== null && !$snapshot['member']['submissionStarted']
			&& $snapshot['member']['contextId'] === $contextId)
		{
			$this->rejectContinuation($chatId, $turnId, $snapshot['id'], $contextId);
		}
	}

	public function prepareContinuation(
		int $chatId, int $userId, int $turnId, array $relevantMessageIds, ?int $now = null,
	): ?array
	{
		if (!$this->isEnabled())
		{
			return null;
		}
		$this->validateIds($relevantMessageIds);
		$now ??= time();
		$this->recoverUnboundReservations($chatId, $now);

		$changed = [];
		$result = $this->continuationTransaction($chatId, $turnId, function () use (
			$chatId, $userId, $turnId, $relevantMessageIds, $now, &$changed,
		): array {
			$source = MessageTable::getRowById($turnId);
			if (!$source || (int)$source['CHAT_ID'] !== $chatId || (int)$source['AUTHOR_ID'] !== $userId
				|| $this->isTriggerDeleted($turnId))
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
			$existing = $this->getContinuation($turnId);
			if ($existing !== null)
			{
				return $existing;
			}
			$state = $this->getChatState($chatId);
			$pending = $state['pendingContinuation'];
			if ($pending === null)
			{
				$choices = [];
				$chains = $this->repository->getByMessageIds($state['openTriggerIds']);
				foreach ($state['openTriggerIds'] as $triggerId)
				{
					$chain = $chains[$triggerId] ?? null;
					if ($chain !== null)
					{
						$this->validateChain($chain);
					}
					if ($chain !== null && $triggerId < $turnId && $chain['frozenByTurn'] === null
						&& !$this->isTriggerDeleted($triggerId))
					{
						$chain['revision']++;
						$this->repository->saveChain($triggerId, $chatId, $chain);
						$changed[] = $chain;
						$choices[] = $this->choice($chain);
					}
				}
				$pending = ['id' => bin2hex(random_bytes(16)), 'choices' => $choices, 'members' => []];
			}
			$prompt = [];
			foreach ($pending['choices'] as $choice)
			{
				$prompt[$choice['triggerMessageId']] = $choice;
			}
			$ids = $relevantMessageIds;
			if ($state['lastFrozenTriggerId'] !== null)
			{
				$ids[] = $state['lastFrozenTriggerId'];
			}
			foreach ($this->repository->getByMessageIds(array_values(array_unique($ids))) as $chain)
			{
				$this->validateChain($chain);
				if ($chain['chatId'] === $chatId && $chain['frozenByTurn'] !== null
					&& !$this->isTriggerDeleted($chain['triggerMessageId']))
				{
					$prompt[$chain['triggerMessageId']] ??= $this->choice($chain);
				}
			}
			$member = ['turnId' => $turnId, 'reservedAt' => $now, 'expiresAt' => $now + self::RESERVATION_SECONDS,
				'contextId' => null, 'submissionStarted' => false];
			$snapshot = ['schemaVersion' => 1, 'id' => $pending['id'], 'state' => 'reserved',
				'choices' => $pending['choices'], 'promptChoices' => array_values($prompt), 'member' => $member];
			$pending['members'][] = $member;
			$state['pendingContinuation'] = $pending;
			$this->repository->saveContinuation($turnId, $chatId, $snapshot);
			$this->chatState->save($chatId, $state);

			return $snapshot;
		});
		foreach ($changed as $chain)
		{
			$this->notifyChanged($chain, 'availability');
		}

		return $result;
	}

	public function bindContinuationSession(
		int $chatId, int $turnId, string $token, string $contextId, ?int $now = null, bool $chatLockHeld = false,
	): bool
	{
		$now ??= time();

		return $this->changeContinuation($chatId, $turnId, $token,
			function (array &$snapshot) use ($chatId, $turnId, $contextId, $now): bool {
				$member = &$snapshot['member'];
				if ($snapshot['state'] !== 'reserved' || !$this->matchesContinuationSession($chatId, $turnId, $contextId)
					|| $this->isTriggerDeleted($turnId))
				{
					return false;
				}
				if ($member['contextId'] !== null)
				{
					return $member['contextId'] === $contextId;
				}
				if ($member['submissionStarted'] || $member['expiresAt'] <= $now)
				{
					return false;
				}
				$member['contextId'] = $contextId;

				return true;
			}, $chatLockHeld);
	}

	public function markContinuationSubmissionStarted(int $chatId, int $turnId, string $token, string $contextId): bool
	{
		return $this->changeContinuation($chatId, $turnId, $token,
			function (array &$snapshot) use ($chatId, $turnId, $contextId): bool {
				if ($snapshot['state'] !== 'reserved' || $snapshot['member']['contextId'] !== $contextId
					|| $snapshot['member']['submissionStarted'] || $this->isTriggerDeleted($turnId)
					|| !$this->matchesContinuationSession($chatId, $turnId, $contextId))
				{
					return false;
				}
				$snapshot['member']['submissionStarted'] = true;

				return true;
			});
	}

	public function confirmContinuation(int $chatId, int $turnId, string $token, string $contextId): bool
	{
		return $this->changeContinuation($chatId, $turnId, $token,
			function (array &$snapshot, array &$state, array &$changed) use ($chatId, $turnId, $contextId): bool {
				if ($snapshot['state'] === 'rejected' || $snapshot['member']['contextId'] !== $contextId
					|| !$snapshot['member']['submissionStarted']
					|| !$this->matchesContinuationSession($chatId, $turnId, $contextId))
				{
					return false;
				}
				$snapshot['state'] = 'accepted';
				$state['lastAcceptedTurnId'] = max($state['lastAcceptedTurnId'] ?? 0, $turnId);
				if (($state['pendingContinuation']['id'] ?? null) !== $snapshot['id'])
				{
					return true;
				}
				foreach ($snapshot['choices'] as $choice)
				{
					$chain = $this->getChain($choice['triggerMessageId']);
					if ($chain === null || $chain['frozenByTurn'] !== null || $this->isTriggerDeleted($chain['triggerMessageId']))
					{
						continue;
					}
					$chain['selectedVersion'] = $choice['version'];
					$chain['frozenByTurn'] = $turnId;
					$chain['autoSelect2Pending'] = false;
					$chain['revision']++;
					$this->repository->saveChain($chain['triggerMessageId'], $chatId, $chain);
					$changed[] = $chain;
					$state['lastFrozenTriggerId'] = max($state['lastFrozenTriggerId'] ?? 0, $chain['triggerMessageId']);
				}
				$state['openTriggerIds'] = array_values(array_diff($state['openTriggerIds'],
					array_column($snapshot['choices'], 'triggerMessageId')));
				$state['pendingContinuation'] = null;

				return true;
			});
	}

	public function confirmContinuationForContext(
		int $chatId, int $turnId, string $contextId, ?array $turnParams = null,
	): bool
	{
		if (!$this->isEnabled())
		{
			return true;
		}
		$turnParams ??= $this->params->getMessagesParams([$turnId])[$turnId] ?? [];
		if ($this->hasVersionMarker($turnParams))
		{
			$chain = $this->getChain($turnId);

			return $chain === null || ($chain['currentAttempt']['contextId'] ?? null) === $contextId;
		}

		if (!array_key_exists(MessageParamsRepository::ANSWER_VERSION_CONTINUATION, $turnParams))
		{
			return true;
		}
		$snapshot = $this->getContinuation($turnId);
		if ($snapshot !== null && $snapshot['state'] === 'accepted'
			&& $snapshot['member']['contextId'] !== $contextId)
		{
			// A legacy repeat reuses the question, but its native session is a new turn context.
			return $this->matchesContinuationSession($chatId, $turnId, $contextId)
				&& !$this->isTriggerDeleted($turnId);
		}

		return $snapshot === null || $this->confirmContinuation($chatId, $turnId, $snapshot['id'], $contextId);
	}

	public function markContinuationUnknown(int $chatId, int $turnId, string $token, string $contextId): bool
	{
		return $this->changeContinuation($chatId, $turnId, $token,
			static function (array &$snapshot) use ($contextId): bool {
				if (!in_array($snapshot['state'], ['reserved', 'unknown'], true)
					|| $snapshot['member']['contextId'] !== $contextId || !$snapshot['member']['submissionStarted'])
				{
					return false;
				}
				$snapshot['state'] = 'unknown';

				return true;
			});
	}

	public function rejectContinuation(int $chatId, int $turnId, string $token, ?string $contextId = null): bool
	{
		return $this->changeContinuation($chatId, $turnId, $token,
			function (array &$snapshot, array &$state, array &$changed) use ($contextId): bool {
				if ($snapshot['state'] === 'accepted' || $snapshot['member']['contextId'] !== $contextId)
				{
					return false;
				}
				$snapshot['state'] = 'rejected';
				$this->detachContinuation($snapshot, $state, $changed);

				return true;
			});
	}

	public function expireContinuation(int $chatId, int $turnId, string $contextId, ?int $now = null): bool
	{
		if (!$this->isEnabled())
		{
			return true;
		}
		$session = MartaSessionTable::getRowById($contextId);
		if (!$session || (int)$session['CHAT_ID'] !== $chatId || (int)$session['MESSAGE_ID'] !== $turnId
			|| $session['EXPIRES_AT']->getTimestamp() > ($now ?? time()))
		{
			return false;
		}
		$snapshot = $this->getContinuation($turnId);
		if ($snapshot !== null)
		{
			return $snapshot['state'] === 'accepted'
				|| $this->rejectContinuation($chatId, $turnId, $snapshot['id'], $contextId);
		}

		$changed = [];
		$this->continuationTransaction($chatId, $turnId, function () use ($chatId, $turnId, $contextId, &$changed): void {
			$state = $this->getChatState($chatId);
			foreach ($state['pendingContinuation']['members'] ?? [] as $member)
			{
				if ($member['turnId'] === $turnId && $member['contextId'] === $contextId)
				{
					$this->detachContinuation(['id' => $state['pendingContinuation']['id'], 'member' => $member], $state, $changed);
					$this->chatState->save($chatId, $state);

					break;
				}
			}
		});
		foreach ($changed as $chain)
		{
			$this->notifyChanged($chain, 'availability');
		}

		return true;
	}

	private function changeContinuation(
		int $chatId, int $turnId, string $token, callable $change, bool $chatLockHeld = false,
	): bool
	{
		$changed = [];
		$result = $this->continuationTransaction($chatId, $turnId, function () use (
			$chatId, $turnId, $token, $change, &$changed,
		): bool {
			$snapshot = $this->getContinuation($turnId);
			$source = MessageTable::getRowById($turnId);
			if ($snapshot === null || $snapshot['id'] !== $token || (int)($source['CHAT_ID'] ?? 0) !== $chatId)
			{
				return false;
			}
			$state = $this->getChatState($chatId);
			$before = $snapshot;
			$beforeState = $state;
			if (!$change($snapshot, $state, $changed))
			{
				return false;
			}
			if (($state['pendingContinuation']['id'] ?? null) === $snapshot['id'])
			{
				foreach ($state['pendingContinuation']['members'] as &$member)
				{
					if ($member['turnId'] === $turnId)
					{
						$member = $snapshot['member'];
					}
				}
				unset($member);
			}
			if ($snapshot !== $before)
			{
				$this->repository->saveContinuation($turnId, $chatId, $snapshot);
			}
			if ($state !== $beforeState)
			{
				$this->chatState->save($chatId, $state);
			}

			return true;
		}, $chatLockHeld);
		foreach ($changed as $chain)
		{
			$this->notifyChanged($chain, $chain['frozenByTurn'] !== null ? 'frozen' : 'availability');
		}

		return $result;
	}

	private function continuationTransaction(
		int $chatId, int $turnId, callable $callback, bool $chatLockHeld = false,
	): mixed
	{
		return $this->chatState->transactionWithMessageIds($chatId, function () use ($chatId, $turnId): array {
			$state = $this->getChatState($chatId);

			return array_values(array_unique(array_filter([
				$turnId, ...$state['openTriggerIds'],
				...array_column($state['pendingContinuation']['choices'] ?? [], 'triggerMessageId'),
				...array_column($state['pendingContinuation']['members'] ?? [], 'turnId'),
				...array_column($turnId > 0 ? ($this->getContinuation($turnId)['choices'] ?? []) : [], 'triggerMessageId'),
			])));
		}, $callback, $chatLockHeld);
	}

	private function detachContinuation(array $snapshot, array &$state, array &$changed): void
	{
		if (($state['pendingContinuation']['id'] ?? null) !== $snapshot['id'])
		{
			return;
		}
		$state['pendingContinuation']['members'] = array_values(array_filter($state['pendingContinuation']['members'],
			static fn($member) => $member['turnId'] !== $snapshot['member']['turnId']));
		if ($state['pendingContinuation']['members'] !== [])
		{
			return;
		}
		foreach ($state['pendingContinuation']['choices'] as $choice)
		{
			$chain = $this->getChain($choice['triggerMessageId']);
			if ($chain !== null && $chain['frozenByTurn'] === null)
			{
				if ($chain['autoSelect2Pending'] && $chain['successful2'])
				{
					$chain['selectedVersion'] = 2;
				}
				$chain['autoSelect2Pending'] = false;
				$chain['revision']++;
				$this->repository->saveChain($chain['triggerMessageId'], $chain['chatId'], $chain);
				$changed[] = $chain;
			}
		}
		$state['pendingContinuation'] = null;
	}

	private function matchesContinuationSession(int $chatId, int $turnId, string $contextId): bool
	{
		$session = MartaSessionTable::getRowById($contextId);
		$source = MessageTable::getRowById($turnId);

		return $session && $source && (int)$source['CHAT_ID'] === $chatId
			&& (int)$session['CHAT_ID'] === $chatId && (int)$session['MESSAGE_ID'] === $turnId
			&& (int)$session['USER_ID'] === (int)$source['AUTHOR_ID']
			&& $session['EXPIRES_AT']->getTimestamp() > time();
	}

	private function choice(array $chain): array
	{
		if (($chain['v' . $chain['selectedVersion']]['status'] ?? null) !== 'success')
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}

		return ['triggerMessageId' => $chain['triggerMessageId'], 'version' => $chain['selectedVersion'],
			'revision' => $chain['revision']];
	}

	private function validateChoices(array $choices): void
	{
		if (!array_is_list($choices))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		foreach ($choices as $choice)
		{
			if (!is_array($choice) || !is_int($choice['triggerMessageId'] ?? null) || $choice['triggerMessageId'] <= 0
				|| !in_array($choice['version'] ?? null, [1, 2], true) || !is_int($choice['revision'] ?? null)
				|| $choice['revision'] <= 0)
			{
				throw new RuntimeException('STATE_UNAVAILABLE');
			}
		}
	}

	private function validateMember(array $member): void
	{
		if (!is_int($member['turnId'] ?? null) || $member['turnId'] <= 0
			|| !is_int($member['reservedAt'] ?? null) || !is_int($member['expiresAt'] ?? null)
			|| !is_bool($member['submissionStarted'] ?? null) || !array_key_exists('contextId', $member)
			|| ($member['contextId'] !== null && (!is_string($member['contextId']) || $member['contextId'] === '')))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
	}

	/** Candidate facts have been checked against bounded history by the launcher. */
	public function reserveAttempt(
		int $chatId,
		int $triggerId,
		int $userId,
		array $candidate,
		?int $expectedRevision,
		?int $now = null,
	): array
	{
		if (!$this->feature->isAnswerVersionsEnabled())
		{
			throw new RuntimeException('FEATURE_DISABLED');
		}
		$now ??= time();
		$this->recoverUnboundReservations($chatId, $now);
		$outputIds = array_values(array_unique([$candidate['answerId'], ...$candidate['fileMessageIds']]));

		$result = $this->chatState->transaction($chatId, [$triggerId, ...$outputIds], function () use (
			$chatId, $triggerId, $userId, $candidate, $outputIds, $expectedRevision, $now,
		): array {
			$source = MessageTable::getRowById($triggerId);
			if (!$source || (int)$source['CHAT_ID'] !== $chatId || (int)$source['AUTHOR_ID'] !== $userId)
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
			$chain = $this->getChain($triggerId);
			$state = $this->getChatState($chatId);
			if ($chain !== null && ($chain['authorId'] !== $userId || $chain['chatId'] !== $chatId))
			{
				throw new RuntimeException('ACCESS_DENIED');
			}
			if ($chain !== null && $this->isActive($chain))
			{
				return ['item' => $chain, 'alreadyRunning' => true];
			}
			if (($chain !== null && $expectedRevision === null)
				|| ($expectedRevision !== null && $expectedRevision !== ($chain['revision'] ?? 0)))
			{
				throw new RuntimeException('REVISION_CONFLICT');
			}
			if (
				$state['pendingContinuation'] !== null
				|| ($state['lastAcceptedTurnId'] ?? 0) > $triggerId
				|| ($chain !== null && !$this->getPermissions($chain, $userId)['canRegenerate'])
			)
			{
				throw new RuntimeException('NOT_ELIGIBLE');
			}
			if ($chain === null)
			{
				if ($this->params->isAnswerVersionDeliveryReady($candidate['answerId']) === false)
				{
					throw new RuntimeException('NOT_ELIGIBLE');
				}
				$legacyQuota = $this->params->getMessagesParams([$triggerId])[$triggerId][GroupRegenerationQuota::PARAM_NAME] ?? null;
				if (is_array($legacyQuota) && ($legacyQuota['reservation'] ?? null) !== null)
				{
					throw new RuntimeException('NOT_ELIGIBLE');
				}
				$chain = [
					'schemaVersion' => 1, 'revision' => 0, 'authorId' => $userId,
					'selectedVersion' => 1, 'frozenByTurn' => null, 'successful2' => false,
					'autoSelect2Pending' => false, 'attemptSeq' => 0, 'currentAttempt' => null,
					'v1' => [
						'status' => 'success', 'mainMessageId' => $candidate['answerId'],
						'outputMessageIds' => $outputIds, 'attemptId' => null,
					],
					'v2' => null, 'triggerMessageId' => $triggerId, 'chatId' => $chatId,
				];
				$this->repository->saveChain($triggerId, $chatId, $chain);
				foreach ($outputIds as $outputId)
				{
					$this->repository->saveOutputRef($outputId, $chatId, [
						'triggerMessageId' => $triggerId, 'version' => 1, 'attemptId' => null,
						'contextId' => null, 'kind' => $outputId === $candidate['answerId'] ? 'main' : 'file',
					]);
				}
			}
			$chain['attemptSeq']++;
			$chain['revision']++;
			$chain['v2'] = null;
			$chain['currentAttempt'] = [
				'id' => bin2hex(random_bytes(16)), 'number' => $chain['attemptSeq'],
				'reservedAt' => $now, 'expiresAt' => $now + self::RESERVATION_SECONDS,
				'contextId' => null, 'state' => 'reserved', 'submissionStarted' => false,
				'outputMessageIds' => [], 'pendingFileIds' => [], 'analyticsClaims' => [],
			];
			$state['hasRecordedChains'] = true;
			$state['openTriggerIds'] = array_values(array_unique([...$state['openTriggerIds'], $triggerId]));
			$this->repository->saveChain($triggerId, $chatId, $chain);
			$this->chatState->save($chatId, $state);

			return ['item' => $chain, 'alreadyRunning' => false];
		});
		if (!$result['alreadyRunning'])
		{
			$this->notifyChanged($result['item'], 'attempt');
		}

		return $result;

	}

	public function bindAttempt(
		int $triggerId, string $attemptId, string $contextId, ?int $now = null, bool $chatLockHeld = false,
	): bool
	{
		$now ??= time();

		return $contextId !== '' && $this->changeAttempt($triggerId, $attemptId, static function (array &$attempt) use (
			$contextId, $now,
		): bool {
			if ($attempt['state'] !== 'reserved')
			{
				return false;
			}
			if ($attempt['contextId'] !== null)
			{
				return $attempt['contextId'] === $contextId;
			}
			if ($attempt['expiresAt'] <= $now || $attempt['submissionStarted'])
			{
				return false;
			}
			$attempt['contextId'] = $contextId;

			return true;
		}, $chatLockHeld);
	}

	public function markAttemptSubmissionStarted(int $triggerId, string $attemptId, string $contextId): bool
	{
		return $this->changeAttempt($triggerId, $attemptId, static function (array &$attempt) use ($contextId): bool {
			if ($contextId === '' || $attempt['contextId'] !== $contextId || $attempt['state'] !== 'reserved')
			{
				return false;
			}
			$attempt['submissionStarted'] = true;
			$attempt['state'] = 'submitting';

			return true;
		});
	}

	public function confirmAttempt(int $triggerId, string $attemptId, string $contextId): bool
	{
		return $this->changeAttempt($triggerId, $attemptId, static function (array &$attempt) use ($contextId): bool {
			if ($contextId === '' || $attempt['contextId'] !== $contextId || !$attempt['submissionStarted'])
			{
				return false;
			}
			if (in_array($attempt['state'], ['submitting', 'unknown'], true))
			{
				$attempt['state'] = 'accepted';
			}

			return in_array($attempt['state'], ['accepted', 'delivering', 'success', 'failed', 'stopped'], true);
		});
	}

	public function markAttemptUnknown(int $triggerId, string $attemptId, string $contextId): bool
	{
		return $this->changeAttempt($triggerId, $attemptId, static function (array &$attempt) use ($contextId): bool {
			if ($attempt['contextId'] !== $contextId || !$attempt['submissionStarted']
				|| $attempt['state'] !== 'submitting')
			{
				return false;
			}
			$attempt['state'] = 'unknown';

			return true;
		});
	}

	public function markAttemptRefused(int $triggerId, string $attemptId): bool
	{
		return $this->changeAttempt($triggerId, $attemptId, static function (array &$attempt): bool {
			if (!in_array($attempt['state'], ['reserved', 'submitting'], true))
			{
				return false;
			}
			$attempt['state'] = 'failed';

			return true;
		});
	}

	public function releaseAttemptIfNotSubmitted(int $triggerId, string $attemptId): bool
	{
		return $this->changeAttempt($triggerId, $attemptId, static function (array &$attempt): bool {
			if ($attempt['submissionStarted'] || $attempt['state'] !== 'reserved')
			{
				return false;
			}
			$attempt['state'] = 'failed';

			return true;
		});
	}

	public function recoverUnboundReservations(int $chatId, ?int $now = null): void
	{
		$now ??= time();
		$changedChains = [];
		$this->continuationTransaction($chatId, 0, function () use ($chatId, $now, &$changedChains): void {
			$state = $this->getChatState($chatId);
			$chains = $this->repository->getByMessageIds($state['openTriggerIds']);
			foreach ($state['openTriggerIds'] as $triggerId)
			{
				$chain = $chains[$triggerId] ?? null;
				if ($chain !== null)
				{
					$this->validateChain($chain);
				}
				if ($chain === null)
				{
					// Keep deletion evidence until an existing callback or expiry cleanup consumes its session.
					if (MartaSessionTable::query()->setSelect(['CONTEXT_ID'])->where('CHAT_ID', $chatId)
						->where('MESSAGE_ID', $triggerId)->setLimit(1)->fetch())
					{
						continue;
					}
					$state['openTriggerIds'] = array_values(array_diff($state['openTriggerIds'], [$triggerId]));

					continue;
				}
				$attempt = $chain['currentAttempt'];
				if ($attempt !== null && $attempt['state'] === 'reserved' && $attempt['contextId'] === null
					&& !$attempt['submissionStarted'] && $attempt['expiresAt'] <= $now)
				{
					$chain['currentAttempt']['state'] = 'failed';
					$chain['revision']++;
					$this->repository->saveChain($triggerId, $chatId, $chain);
					$changedChains[] = $chain;
				}
			}
			foreach ($state['pendingContinuation']['members'] ?? [] as $member)
			{
				if ($member['contextId'] === null && !$member['submissionStarted'] && $member['expiresAt'] <= $now)
				{
					$snapshot = $this->getContinuation($member['turnId']);
					if ($snapshot !== null)
					{
						$snapshot['state'] = 'rejected';
						$this->repository->saveContinuation($member['turnId'], $chatId, $snapshot);
					}
					$this->detachContinuation(['id' => $state['pendingContinuation']['id'], 'member' => $member],
						$state, $changedChains);
				}
			}
			if ($state['lastFrozenTriggerId'] !== null
				&& ($this->getChain($state['lastFrozenTriggerId']) === null
					|| $this->isTriggerDeleted($state['lastFrozenTriggerId'])))
			{
				$state['lastFrozenTriggerId'] = null;
			}
			if ($state !== $this->getChatState($chatId))
			{
				$this->chatState->save($chatId, $state);
			}
		});
		foreach ($changedChains as $chain)
		{
			$this->notifyChanged($chain, 'attempt');
		}

	}

	public function claimAttemptAnalytics(int $triggerId, string $attemptId, string $event): ?array
	{
		if (!in_array($event, self::ANALYTICS_EVENTS, true))
		{
			return null;
		}
		$context = null;
		$this->changeAttempt($triggerId, $attemptId, static function (array &$attempt) use (
			$triggerId, $event, &$context,
		): bool {
			if (in_array($event, $attempt['analyticsClaims'], true) && $event !== 'activeDuplicate')
			{
				return false;
			}
			$context = [
				'triggerMessageId' => $triggerId, 'attemptId' => $attempt['id'],
				'attemptNumber' => $attempt['number'], 'attemptStatus' => $attempt['state'],
				'hasVisibleResult' => $attempt['outputMessageIds'] !== [],
			];
			if ($event !== 'activeDuplicate')
			{
				$attempt['analyticsClaims'][] = $event;
			}

			return true;
		});

		return $context;
	}

	public function emitAttemptAnalytics(int $triggerId, string $attemptId, string $event): void
	{
		try
		{
			$chatAnalytics = $this->analytics->getChatAnalytics($triggerId);
			$chain = $this->getChain($triggerId);
			if ($chain === null || ($chatAnalytics['chatId'] ?? null) !== $chain['chatId']
				|| ($chatAnalytics['userId'] ?? null) !== $chain['authorId'])
			{
				return;
			}
			$context = $this->claimAttemptAnalytics($triggerId, $attemptId, $event);
			if ($context !== null)
			{
				$this->analytics->sendAnswerVersionEvent($chatAnalytics, $event, $context);
			}
		}
		catch (Throwable)
		{
			// Analytics must not change the persisted generation result.
		}
	}

	/** Caller must first verify the signature and load this session through the existing callback boundary. */
	public function inspectCallback(
		int $chatId, int $triggerId, string $contextId, ?int $agentMessageId = null,
		?array $messageParamsById = null,
	): array
	{
		if (!$this->isEnabled())
		{
			return ['kind' => 'unversioned'];
		}
		$session = null;
		if ($agentMessageId === null)
		{
			$session = MartaSessionTable::getRowById($contextId);
			$agentMessageId = (int)($session['AGENT_MESSAGE_ID'] ?? 0);
		}
		$messageParamsById ??= $this->params->getMessagesParams(
			array_values(array_filter([$triggerId, $agentMessageId], static fn(int $id): bool => $id > 0)),
		);
		$hasMarker = $this->hasVersionMarker($messageParamsById[$triggerId] ?? [])
			|| ($agentMessageId > 0 && $this->hasVersionMarker($messageParamsById[$agentMessageId] ?? []))
			|| in_array($triggerId, $this->getChatState($chatId)['openTriggerIds'], true);
		if (!$hasMarker)
		{
			return ['kind' => 'unversioned'];
		}
		$session ??= MartaSessionTable::getRowById($contextId);
		if (!$session || (int)$session['CHAT_ID'] !== $chatId || (int)$session['MESSAGE_ID'] !== $triggerId)
		{
			return ['kind' => 'stale'];
		}
		$chain = $this->getChain($triggerId);
		if ($chain === null || $this->isTriggerDeleted($triggerId))
		{
			return ['kind' => 'deleted'];
		}
		if ($chain['chatId'] !== $chatId || $chain['authorId'] !== (int)$session['USER_ID']
			|| ($chain['currentAttempt']['contextId'] ?? null) !== $contextId)
		{
			return ['kind' => 'stale'];
		}

		return [
			'kind' => $this->isActive($chain) ? 'current' : 'terminal',
			'chain' => $chain, 'attempt' => $chain['currentAttempt'],
		];
	}

	private function hasVersionMarker(array $params): bool
	{
		return array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $params)
			|| array_key_exists(MessageParamsRepository::ANSWER_VERSION_REF, $params);
	}

	/** A retry uses the first terminal payload's delivery plan, without re-adding delivered files. */
	public function beginDelivery(int $triggerId, string $attemptId, string $contextId, array $pendingFileIds): ?array
	{
		$this->validateIds($pendingFileIds);
		$result = $this->changeForContext($triggerId, $attemptId, $contextId, [],
			static function (array &$chain) use ($pendingFileIds): bool {
				$attempt = &$chain['currentAttempt'];
				if (!in_array($attempt['state'], ['submitting', 'accepted', 'unknown', 'delivering'], true)
					|| !$attempt['submissionStarted'])
				{
					return false;
				}
				if ($attempt['state'] !== 'delivering')
				{
					$attempt['pendingFileIds'] = array_values(array_unique($pendingFileIds));
					$attempt['state'] = 'delivering';
				}

				return true;
			});
		$this->notifyTransition($result, 'attempt');

		return $result['chain']['currentAttempt'] ?? null;
	}

	/** The caller passes delivered file IDs only from the actual saved main/block/file delivery report. */
	public function recordOutput(
		int $triggerId, string $attemptId, string $contextId, int $messageId, string $kind, array $deliveredFileIds = [],
		bool $chatLockHeld = false,
	): bool
	{
		if (!in_array($kind, ['main', 'file', 'status'], true))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		$this->validateIds($deliveredFileIds);
		$result = $this->changeForContext($triggerId, $attemptId, $contextId, [$messageId],
			function (array &$chain) use ($triggerId, $attemptId, $contextId, $messageId, $kind, $deliveredFileIds): bool {
				if (!$this->isActive($chain) || $messageId === $triggerId
					|| in_array($messageId, $chain['v1']['outputMessageIds'], true))
				{
					return false;
				}
				$row = MessageTable::getRowById($messageId);
				if (!$row || (int)$row['CHAT_ID'] !== $chain['chatId'])
				{
					return false;
				}
				$params = $this->params->getMessagesParams([$messageId])[$messageId] ?? [];
				$ref = [
					'triggerMessageId' => $triggerId, 'version' => 2, 'attemptId' => $attemptId,
					'contextId' => $contextId, 'kind' => $kind,
				];
				$existing = $params[MessageParamsRepository::ANSWER_VERSION_REF] ?? null;
				if (array_key_exists(MessageParamsRepository::ANSWER_VERSION_REF, $params)
					&& (!is_array($existing) || array_diff_assoc($ref, $existing) !== []
						&& !($existing === array_replace($ref, ['kind' => 'status']) && $kind !== 'status')))
				{
					return false;
				}
				if (array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $params))
				{
					return false;
				}
				if ($existing !== $ref)
				{
					$this->repository->saveOutputRef($messageId, $chain['chatId'], $ref);
				}
				if ($kind !== 'status')
				{
					$chain['currentAttempt']['outputMessageIds'] = array_values(array_unique([
						...$chain['currentAttempt']['outputMessageIds'], $messageId,
					]));
					$chain['currentAttempt']['pendingFileIds'] = array_values(array_diff(
						$chain['currentAttempt']['pendingFileIds'], $deliveredFileIds,
					));
				}

				return true;
			}, $chatLockHeld);
		$this->notifyTransition($result, 'attempt');

		return $result !== null;
	}

	/** Success requires a complete visible result; failure/stop may retain a partially delivered result. */
	public function finishAttempt(
		int $triggerId, string $attemptId, string $contextId, string $status, ?int $mainMessageId = null,
		bool $completeWithoutVisibleResult = false,
	): bool
	{
		if (!in_array($status, ['success', 'failed', 'stopped'], true))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		$analyticsContext = null;
		$event = $status === 'success' ? 'successfulV2' : $status;
		$result = $this->changeForContext($triggerId, $attemptId, $contextId, [], function (array &$chain) use (
			$triggerId, $attemptId, $status, $mainMessageId, $event, $completeWithoutVisibleResult, &$analyticsContext,
		): bool {
			$attempt = &$chain['currentAttempt'];
			if (!$this->isActive($chain))
			{
				return $attempt['state'] === $status;
			}
			$outputIds = $attempt['outputMessageIds'];
			if ($status === 'success' && ($attempt['pendingFileIds'] !== [] || $outputIds === []))
			{
				return false;
			}
			if ($mainMessageId !== null && !in_array($mainMessageId, $outputIds, true))
			{
				return false;
			}
			if ($status === 'success')
			{
				$rows = MessageTable::query()->setSelect(['ID'])->where('CHAT_ID', $chain['chatId'])
					->whereIn('ID', $outputIds)->fetchAll()
				;
				if (count($rows) !== count($outputIds))
				{
					return false;
				}
			}
			$mainMessageId ??= $this->resolveMainMessageId($outputIds);
			if ($completeWithoutVisibleResult)
			{
				if ($status !== 'failed' || $outputIds !== [] || $attempt['pendingFileIds'] !== [])
				{
					return false;
				}
				$attempt['postProcessingCompleted'] = false;
			}
			$attempt['state'] = $status;
			$chain['v2'] = $outputIds === [] ? null : [
				'status' => $status, 'mainMessageId' => $mainMessageId,
				'outputMessageIds' => $outputIds, 'attemptId' => $attemptId,
			];
			if ($status === 'success')
			{
				$chain['successful2'] = true;
				$chain['autoSelect2Pending'] = false;
				if ($chain['frozenByTurn'] === null)
				{
					$choices = $this->getChatState($chain['chatId'])['pendingContinuation']['choices'] ?? [];
					$reserved = in_array($triggerId, array_column($choices, 'triggerMessageId'), true);
					$chain['autoSelect2Pending'] = $reserved;
					if (!$reserved)
					{
						$chain['selectedVersion'] = 2;
					}
				}
			}
			if (!in_array($event, $attempt['analyticsClaims'], true))
			{
				$attempt['analyticsClaims'][] = $event;
				$analyticsContext = [
					'triggerMessageId' => $triggerId, 'attemptId' => $attemptId,
					'attemptNumber' => $attempt['number'], 'attemptStatus' => $status,
					'hasVisibleResult' => $outputIds !== [],
				];
			}

			return true;
		});
		$this->notifyTransition($result, 'terminal');
		if ($result !== null && $analyticsContext !== null)
		{
			$this->dispatchAnalytics($result['chain'], $event, $analyticsContext);
		}

		return $result !== null;
	}

	public function bindAttemptPostProcessing(
		int $triggerId, string $attemptId, string $contextId, string $fingerprint, int $total,
	): ?array
	{
		if (preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1 || $total < 0)
		{
			return null;
		}
		$result = $this->changeForContext($triggerId, $attemptId, $contextId, [],
			function (array &$chain) use ($fingerprint, $total): bool {
				$attempt = &$chain['currentAttempt'];
				if (!$this->canPostProcessAttempt($attempt))
				{
					return false;
				}
				$progress = $attempt['postProcessingProgress'] ?? null;
				if ($progress !== null)
				{
					return $progress['fingerprint'] === $fingerprint && $progress['total'] === $total;
				}
				$attempt['postProcessingProgress'] = [
					'fingerprint' => $fingerprint, 'total' => $total, 'completed' => 0,
				];

				return true;
			}, advanceRevision: false);

		return $result['chain']['currentAttempt']['postProcessingProgress'] ?? null;
	}

	public function recordAttemptPostProcessingStep(
		int $triggerId, string $attemptId, string $contextId, string $fingerprint, int $step,
	): bool
	{
		return $this->changeForContext($triggerId, $attemptId, $contextId, [],
			function (array &$chain) use ($fingerprint, $step): bool {
				$attempt = &$chain['currentAttempt'];
				$progress = &$attempt['postProcessingProgress'];
				if (!$this->canPostProcessAttempt($attempt) || !is_array($progress)
					|| $progress['fingerprint'] !== $fingerprint || $step <= 0 || $step > $progress['total']
					|| ($step !== $progress['completed'] && $step !== $progress['completed'] + 1))
				{
					return false;
				}
				$progress['completed'] = $step;

				return true;
			}, advanceRevision: false) !== null;
	}

	private function canPostProcessAttempt(array $attempt): bool
	{
		return $attempt['state'] === 'success'
			|| ($attempt['state'] === 'failed' && array_key_exists('postProcessingCompleted', $attempt)
				&& $attempt['outputMessageIds'] === []);
	}

	public function completeAttemptPostProcessing(int $triggerId, string $attemptId, string $contextId): bool
	{
		return $this->changeForContext($triggerId, $attemptId, $contextId, [],
			function (array &$chain): bool {
				$attempt = $chain['currentAttempt'];
				$progress = $attempt['postProcessingProgress'] ?? null;
				if (!$this->canPostProcessAttempt($attempt)
					|| ($progress !== null && $progress['completed'] !== $progress['total']))
				{
					return false;
				}
				$chain['currentAttempt']['postProcessingCompleted'] = true;

				return true;
			}, advanceRevision: false) !== null;
	}

	/** Null is legacy. Existing access and bot-author checks remain the caller's responsibility. */
	public function isSuccessfulMain(int $messageId): ?bool
	{
		if (!$this->isVersionedMessage($messageId))
		{
			return null;
		}
		$chains = $this->repository->getByMessageIds([$messageId]);
		$chain = reset($chains);
		if (!$chain)
		{
			return false;
		}
		$this->validateChain($chain);
		foreach (['v1', 'v2'] as $key)
		{
			if (($chain[$key]['mainMessageId'] ?? null) === $messageId
				&& ($chain[$key]['status'] ?? null) === 'success')
			{
				return true;
			}
		}

		return false;
	}

	private function changeForContext(
		int $triggerId, string $attemptId, string $contextId, array $messageIds, callable $change,
		bool $chatLockHeld = false, bool $advanceRevision = true,
	): ?array
	{
		$chain = $this->getChain($triggerId);
		if ($chain === null || $contextId === '')
		{
			return null;
		}

		return $this->chatState->transaction($chain['chatId'], [$triggerId, ...$messageIds], function () use (
			$triggerId, $attemptId, $contextId, $change, $advanceRevision,
		): ?array {
			$chain = $this->getChain($triggerId);
			if ($chain === null || ($chain['currentAttempt']['id'] ?? null) !== $attemptId
				|| ($chain['currentAttempt']['contextId'] ?? null) !== $contextId || $this->isTriggerDeleted($triggerId))
			{
				return null;
			}
			$before = $chain;
			if (!$change($chain))
			{
				return null;
			}
			$changed = $chain !== $before;
			if ($changed)
			{
				if ($advanceRevision)
				{
					$chain['revision']++;
				}
				$this->repository->saveChain($triggerId, $chain['chatId'], $chain);
			}

			return ['chain' => $chain, 'changed' => $changed];
		}, $chatLockHeld);
	}

	private function resolveMainMessageId(array $outputIds): ?int
	{
		$params = $this->params->getMessagesParams($outputIds);
		foreach ($outputIds as $id)
		{
			if (($params[$id][MessageParamsRepository::ANSWER_VERSION_REF]['kind'] ?? null) === 'main')
			{
				return $id;
			}
		}

		return $outputIds[0] ?? null;
	}

	private function isTriggerDeleted(int $triggerId): bool
	{
		return (new \Bitrix\Im\V2\Message($triggerId))->getParams()
			->get(\Bitrix\Im\V2\Message\Params::IS_DELETED)->getValue() === true
		;
	}

	private function validateIds(array $ids): void
	{
		if (!array_is_list($ids) || array_filter($ids, static fn($id) => !is_int($id) || $id <= 0))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
	}

	private function notifyTransition(?array $result, string $reason): void
	{
		if (($result['changed'] ?? false) === true)
		{
			$this->notifyChanged($result['chain'], $reason);
		}
	}

	private function notifyChanged(array $chain, string $reason): void
	{
		try
		{
			(new \Bitrix\Main\Event('aiassistant', 'OnAnswerVersionsChanged', [
				'chatId' => $chain['chatId'], 'triggerMessageId' => $chain['triggerMessageId'],
				'revision' => $chain['revision'], 'reason' => $reason,
				'attemptId' => $chain['currentAttempt']['id'] ?? null,
				'attemptNumber' => $chain['currentAttempt']['number'] ?? null,
				'attemptStatus' => $chain['currentAttempt']['state'] ?? null,
			]))->send();
		}
		catch (Throwable)
		{
			// Consumers recover the committed revision through the batch API.
		}
	}

	private function dispatchAnalytics(array $chain, string $event, array $context): void
	{
		try
		{
			$source = $this->analytics->getChatAnalytics($chain['triggerMessageId']);
			if (($source['chatId'] ?? null) === $chain['chatId'] && ($source['userId'] ?? null) === $chain['authorId'])
			{
				$this->analytics->sendAnswerVersionEvent($source, $event, $context);
			}
		}
		catch (Throwable)
		{
			// Reporting must not roll back a persisted terminal result.
		}
	}

	public function removeSuggestions(int $triggerId): void
	{
		$chain = $this->getChain($triggerId);
		if ($chain === null || !in_array($chain['currentAttempt']['state'] ?? null,
			['accepted', 'delivering', 'success', 'failed', 'stopped'], true))
		{
			return;
		}
		$message = new \Bitrix\Im\V2\Message($chain['v1']['mainMessageId']);
		if ((int)$message->getChatId() !== $chain['chatId'])
		{
			return;
		}
		$buttons = $message->getParams()->get(\Bitrix\Im\V2\Message\Params::KEYBOARD)->getValue();
		if (is_array($buttons) && $buttons !== [])
		{
			$message->getParams()->get(\Bitrix\Im\V2\Message\Params::KEYBOARD)->setValue(null);
			$message->save();
		}
	}

	private function changeAttempt(int $triggerId, string $attemptId, callable $change, bool $chatLockHeld = false): bool
	{
		$chain = $this->getChain($triggerId);
		if ($chain === null)
		{
			return false;
		}

		$changedChain = null;
		$result = $this->chatState->transaction($chain['chatId'], [$triggerId], function () use (
			$triggerId, $attemptId, $change, &$changedChain,
		): bool {
			$chain = $this->getChain($triggerId);
			if ($chain === null || ($chain['currentAttempt']['id'] ?? null) !== $attemptId)
			{
				return false;
			}
			$before = $chain['currentAttempt'];
			if (!$change($chain['currentAttempt']))
			{
				return false;
			}
			if ($before !== $chain['currentAttempt'])
			{
				$chain['revision']++;
				$this->repository->saveChain($triggerId, $chain['chatId'], $chain);
				$changedChain = $chain;
			}

			return true;
		}, $chatLockHeld);
		if ($changedChain !== null)
		{
			$this->notifyChanged($changedChain, 'attempt');
		}

		return $result;

	}

	private function hasRecordedChains(array $state): ?bool
	{
		if (array_key_exists('hasRecordedChains', $state) && !is_bool($state['hasRecordedChains']))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}

		return $state['hasRecordedChains'] ?? null;
	}

	private function getChatState(int $chatId): array
	{
		$state = $this->chatState->get($chatId) ?? [
			'schemaVersion' => 1, 'lastAcceptedTurnId' => null, 'lastFrozenTriggerId' => null,
			'openTriggerIds' => [], 'pendingContinuation' => null, 'hasRecordedChains' => false,
		];
		$this->hasRecordedChains($state);
		if (!is_array($state['openTriggerIds'] ?? null) || !array_is_list($state['openTriggerIds'])
			|| array_filter($state['openTriggerIds'], static fn($id) => !is_int($id) || $id <= 0)
			|| !array_key_exists('pendingContinuation', $state)
			|| !array_key_exists('lastAcceptedTurnId', $state)
			|| (!is_null($state['lastAcceptedTurnId'])
				&& (!is_int($state['lastAcceptedTurnId']) || $state['lastAcceptedTurnId'] <= 0))
			|| ($state['pendingContinuation'] !== null && !is_array($state['pendingContinuation'])))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}

		if (!array_key_exists('lastFrozenTriggerId', $state)
			|| ($state['lastFrozenTriggerId'] !== null
				&& (!is_int($state['lastFrozenTriggerId']) || $state['lastFrozenTriggerId'] <= 0)))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		if ($state['pendingContinuation'] !== null)
		{
			$pending = $state['pendingContinuation'];
			if (!is_string($pending['id'] ?? null) || $pending['id'] === '' || !is_array($pending['choices'] ?? null)
				|| !is_array($pending['members'] ?? null) || !array_is_list($pending['members']))
			{
				throw new RuntimeException('STATE_UNAVAILABLE');
			}
			$this->validateChoices($pending['choices']);
			foreach ($pending['members'] as $member)
			{
				if (!is_array($member))
				{
					throw new RuntimeException('STATE_UNAVAILABLE');
				}
				$this->validateMember($member);
			}
		}

		return $state;
	}

	private function isActive(array $chain): bool
	{
		return in_array($chain['currentAttempt']['state'] ?? null, self::ACTIVE_STATES, true);
	}

	private function validateChain(array $chain): void
	{
		if (!is_int($chain['revision'] ?? null) || $chain['revision'] < 1
			|| !is_int($chain['authorId'] ?? null) || $chain['authorId'] <= 0
			|| !in_array($chain['selectedVersion'] ?? null, [1, 2], true)
			|| !array_key_exists('frozenByTurn', $chain) || !is_bool($chain['successful2'] ?? null)
			|| !is_int($chain['attemptSeq'] ?? null) || $chain['attemptSeq'] < 0
			|| ($chain['frozenByTurn'] !== null && (!is_int($chain['frozenByTurn']) || $chain['frozenByTurn'] <= 0))
			|| !array_key_exists('currentAttempt', $chain)
			|| ($chain['v1']['status'] ?? null) !== 'success' || !is_array($chain['v1']['outputMessageIds'] ?? null))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		$attempt = $chain['currentAttempt'];
		$progress = $attempt['postProcessingProgress'] ?? null;
		if ($progress !== null && (!is_array($progress)
			|| !is_string($progress['fingerprint'] ?? null)
			|| preg_match('/^[a-f0-9]{64}$/D', $progress['fingerprint']) !== 1
			|| !is_int($progress['total'] ?? null) || $progress['total'] < 0
			|| !is_int($progress['completed'] ?? null) || $progress['completed'] < 0
			|| $progress['completed'] > $progress['total']))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
		if ($attempt !== null && (!is_array($attempt) || !is_string($attempt['id'] ?? null)
			|| !is_int($attempt['number'] ?? null) || !is_int($attempt['expiresAt'] ?? null)
			|| !is_bool($attempt['submissionStarted'] ?? null) || !array_key_exists('contextId', $attempt)
			|| !in_array($attempt['state'] ?? null, self::ATTEMPT_STATES, true)
			|| !is_array($attempt['outputMessageIds'] ?? null) || !is_array($attempt['analyticsClaims'] ?? null)
			|| (array_key_exists('postProcessingCompleted', $attempt) && !is_bool($attempt['postProcessingCompleted']))
			|| ($attempt['contextId'] !== null && (!is_string($attempt['contextId']) || $attempt['contextId'] === ''))))
		{
			throw new RuntimeException('STATE_UNAVAILABLE');
		}
	}
}
