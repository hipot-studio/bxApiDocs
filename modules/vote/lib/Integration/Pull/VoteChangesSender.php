<?php

namespace Bitrix\Vote\Integration\Pull;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Pull\Event;
use Bitrix\Vote\Attach;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Integration\Im\PollStateService;
use Bitrix\Vote\VoteTable;
use Bitrix\Vote\Integration\Mobile\MobileUserProvider;

class VoteChangesSender
{
	private const MAX_ACTION_UUID_LENGTH = 1000;

	public function isAvailable(): bool
	{
		return \Bitrix\Main\Loader::includeModule("pull");
	}

	public function sendStop(
		int $voteId,
		int $entityId = 0,
		string $actionUuid = '',
	): void
	{
		if ($this->needsPollLock($voteId) && PollStateService::isEnrolled($voteId))
		{
			PollStateService::withLock($voteId, fn() => $this->sendStopLocked($voteId, $entityId, $actionUuid));

			return;
		}
		$this->sendStopLocked($voteId, $entityId, $actionUuid);
	}

	private function sendStopLocked(int $voteId, int $entityId, string $actionUuid): void
	{
		$versions = $this->getVersions($voteId);
		if ($versions)
		{
			$poll = VoteTable::getByPrimary($voteId)->fetch();
			$finished = $poll && $poll['DATE_END']->getTimestamp() <= time();
			if (!$finished)
			{
				return;
			}
		}

		if (!$this->isAvailable())
		{
			return;
		}

		\CPullWatch::AddToStack($this->getTag($voteId),
			[
				"module_id" => "vote",
				"command" => "stop",
				"params" => [
					"voteId" => $voteId,
					"entityId" => $entityId,
					"actionUuid" => $this->truncateActionUid($actionUuid),
				] + $versions,
			],
		);
	}

	public function sendResume(
		int $voteId,
		int $entityId = 0,
		string $actionUuid = '',
	): void
	{
		if ($this->needsPollLock($voteId) && PollStateService::isEnrolled($voteId))
		{
			PollStateService::withLock($voteId, fn() => $this->sendResumeLocked($voteId, $entityId, $actionUuid));

			return;
		}
		$this->sendResumeLocked($voteId, $entityId, $actionUuid);
	}

	private function sendResumeLocked(int $voteId, int $entityId, string $actionUuid): void
	{
		$versions = $this->getVersions($voteId);
		if ($versions)
		{
			$poll = VoteTable::getByPrimary($voteId)->fetch();
			$finished = $poll && $poll['DATE_END']->getTimestamp() <= time();
			if ($finished)
			{
				return;
			}
		}

		if (!$this->isAvailable())
		{
			return;
		}

		\CPullWatch::AddToStack($this->getTag($voteId),
			[
				"module_id" => "vote",
				"command" => "resume",
				"params" => [
					"voteId" => $voteId,
					"entityId" => $entityId,
					"actionUuid" => $this->truncateActionUid($actionUuid),
				] + $versions,
			],
		);
	}

	public function sendVoting(Attach $attach, string $actionUuid = ''): void
	{
		$this->sendVotingForUser($attach, $actionUuid);
	}

	/** @internal Lifecycle-aware entry point; preserves the legacy method signature. */
	public function sendVotingForUser(Attach $attach, string $actionUuid = '', ?int $userId = null): void
	{
		$voteId = (int)$attach->getVoteId();
		if ($attach->getConnector() instanceof ImMessageConnector && PollStateService::isEnabled())
		{
			if (!PollStateService::isLocked($voteId))
			{
				PollStateService::withLock($voteId, fn() => $this->sendVotingForUser($attach, $actionUuid, $userId));

				return;
			}
			PollStateService::synchronizeMode($voteId);
			$attach = PollStateService::freshAttach((int)$attach->getAttachId());
		}
		if (!$this->isAvailable())
		{
			return;
		}

		$userId ??= CurrentUser::get()?->getId();
		// With the flag off, the card of the caller has been read before any version: it goes without versions,
		// as before the lifecycle, and the client reconciles it as an unversioned event.
		$versions = PollStateService::isEnabled() || PollStateService::isLocked($voteId)
			? $this->getVersions($voteId)
			: [];
		$this->collectVoting($attach, $actionUuid, $userId, $versions)();
	}

	/**
	 * Collects the voting events of a ballot written under the poll lock from the attachment reread there and
	 * the state of the write. The returned closure sends them once the lock is released.
	 *
	 * @internal
	 * @return \Closure(): void
	 */
	public function prepareVotingForUser(Attach $fresh, string $actionUuid, int $userId, ?array $state): \Closure
	{
		if (!$this->isAvailable())
		{
			return static function (): void {};
		}

		return $this->collectVoting($fresh, $actionUuid, $userId, $state === null ? [] : [
			'cycleVersion' => (int)$state['CYCLE_VERSION'],
			'stateVersion' => (int)$state['STATE_VERSION'],
		]);
	}

	/**
	 * @param int|string|null $userId The voter as the current user gives it.
	 * @return \Closure(): void
	 */
	private function collectVoting(Attach $attach, string $actionUuid, mixed $userId, array $versions): \Closure
	{
		$voteId = $attach->getVoteId();
		$isPublicVote = $attach->isPublicVote();
		$userAnswerMap = $userId ? $attach->getUserEventsAnswersStatByUserId($userId) : [];
		$questionsUpdateData = $this->getUpdatePullData($attach);

		$params = [
			'VOTE_ID' => $voteId,
			'AUTHOR_ID' => $isPublicVote ? $userId : null,
			'COUNTER' => (int)($attach['COUNTER'] ?? 0),
			'QUESTIONS' => $questionsUpdateData,
			'entityId' => (int)$attach->getEntityId(),
		] + $versions;
		if ($isPublicVote && $userId)
		{
			$params['userAnswerMap'] = $this->getPublicUserAnswerMap($attach, $userAnswerMap);
		}
		$userParams = $userId ? $this->getUserVoteParams(
			authorId: $userId,
			attach: $attach,
			questionsUpdateData: $questionsUpdateData,
			userAnswerMap: $userAnswerMap,
			actionUuid: $actionUuid,
		) + $versions : null;

		return function () use ($voteId, $isPublicVote, $userId, $params, $userParams): void {
			if ($isPublicVote && $userId)
			{
				$provider = new MobileUserProvider();
				$params['user'] = $provider
					->getByUserIds([$userId])
					->get($userId)
				;
			}

			\CPullWatch::AddToStack($this->getTag($voteId),
				[
					'module_id' => 'vote',
					'command' => 'voting',
					'params' => $params,
				],
			);

			if ($userParams !== null)
			{
				$this->sendToUser($userId, $userParams);
			}
		};
	}

	public function addUserWatch(int $userId, int $voteId): bool
	{
		if (!$this->isAvailable())
		{
			return false;
		}

		return \CPullWatch::Add($userId, $this->getTag($voteId));
	}

	private function getUserVoteParams(
		int $authorId,
		Attach $attach,
		array $questionsUpdateData,
		array $userAnswerMap,
		string $actionUuid,
	): array
	{
		return [
			'VOTE_ID' => (int)$attach->getVoteId(),
			'AUTHOR_ID' => $authorId,
			'COUNTER' => (int)($attach['COUNTER'] ?? 0),
			'QUESTIONS' => $questionsUpdateData,
			'userAnswerMap' => $userAnswerMap,
			'entityId' => (int)$attach->getEntityId(),
			'actionUuid' => $this->truncateActionUid($actionUuid),
		];
	}

	private function sendToUser(int $authorId, array $params): void
	{
		if (!$this->isAvailable() || $authorId <= 0)
		{
			return;
		}

		Event::add($authorId, [
			'module_id' => 'vote',
			'command' => 'user_vote',
			'params' => $params,
		]);
	}

	/**
	 * Answers of the own answer poll may carry texts, which the common tag must not give away:
	 * the voter gets them in the personal event only.
	 */
	private function getPublicUserAnswerMap(Attach $attach, array $userAnswerMap): array
	{
		if ($attach->getOwnAnswerId() === null)
		{
			return $userAnswerMap;
		}

		foreach ($userAnswerMap as $questionId => $answers)
		{
			foreach (array_keys($answers) as $answerId)
			{
				$userAnswerMap[$questionId][$answerId]['MESSAGE'] = '';
			}
		}

		return $userAnswerMap;
	}

	/**
	 * With the flag on, a delivery outside of the poll lock observes the mode under it. With the flag off, the event
	 * is sent without the poll lock, as before the lifecycle: a busy lock never drops it after the committed write.
	 */
	private function needsPollLock(int $voteId): bool
	{
		return PollStateService::isEnabled() && !PollStateService::isLocked($voteId);
	}

	private function getVersions(int $voteId): array
	{
		if (!PollStateService::isEnabled() && !PollStateService::isLocked($voteId))
		{
			// The write in off has observed the mode itself: its versions are read as they are, without row locks.
			$state = PollStateService::readState($voteId);
		}
		elseif (!PollStateService::isEnrolled($voteId))
		{
			return [];
		}
		else
		{
			$state = PollStateService::synchronizeMode($voteId);
		}

		return $state === null ? [] : [
			'cycleVersion' => (int)$state['CYCLE_VERSION'],
			'stateVersion' => (int)$state['STATE_VERSION'],
		];
	}

	private function getTag(int $voteId): string
	{
		return "VOTE_{$voteId}";
	}

	private function getUpdatePullData(Attach $attach): array
	{
		$result = [];
		foreach ($attach['QUESTIONS'] as $question)
		{
			$result[$question['ID']] = [
				'ANSWERS' => [],
				'COUNTER' => (int)($question["COUNTER"] ?? 0),
			];
			foreach ($question['ANSWERS'] as $answer)
			{
				$result[$question['ID']]['ANSWERS'][$answer['ID']] = [
					'PERCENT' => $answer['PERCENT'],
					'USERS' => [], // for compatibility
					'COUNTER' => (int)($answer['COUNTER'] ?? 0),
				];
			}
		}

		return $result;
	}

	private function truncateActionUid(string $actionUuid): string
	{
		return mb_substr($actionUuid, 0, self::MAX_ACTION_UUID_LENGTH);
	}
}