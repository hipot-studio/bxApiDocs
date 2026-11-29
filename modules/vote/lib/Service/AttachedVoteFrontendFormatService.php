<?php

namespace Bitrix\Vote\Service;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vote\Attach;
use Bitrix\Vote\Attachment\ImMessageConnector;
use Bitrix\Vote\Config\Feature\PollsLifecycleFlag;
use Bitrix\Vote\Integration\Im\PollStateService;
use Bitrix\Vote\Model\ImPollStateTable;
use Bitrix\Vote\Vote\Option;

class AttachedVoteFrontendFormatService
{
	private AttachedVoteResultUrlService $urlService;

	public function __construct()
	{
		$this->urlService = new AttachedVoteResultUrlService();
	}

	public function format(Attach $attach, int $userId): array
	{
		if ($attach->getConnector() instanceof ImMessageConnector)
		{
			$voteId = (int)$attach->getVoteId();

			$read = function () use ($attach, $userId, $voteId): array {
				// The versions are read before the card, so they never mark data older than they are.
				$state = ImPollStateTable::getByPrimary($voteId, [
					'select' => ['CYCLE_VERSION', 'STATE_VERSION', 'PROTOCOL_ENABLED'],
				])->fetch() ?: null;
				if (!$this->isModeObserved($state, PollStateService::isEnabled()))
				{
					return $this->formatObservingMode($attach, $userId);
				}

				return $this->formatVersioned($attach, $userId, $state);
			};

			// The states written by the process are read on the master, and so is the card then.
			return PollStateService::isStateWritten() ? PollStateService::onMaster($read) : $read();
		}

		return $this->formatCard($attach, $userId);
	}

	/**
	 * Formats the attachments of a page as format does each of them: the versions of all the chat polls are read
	 * with one query, and the cards they mark are reread after them with one more.
	 *
	 * @param Attach[] $attaches
	 * @param int $userId
	 * @return array[] the cards in the order of the attachments
	 */
	public function formatMany(array $attaches, int $userId): array
	{
		$read = function () use ($attaches, $userId): array {
			$states = $this->readStates($attaches);
			$enabled = PollStateService::isEnabled();
			$versioned = [];
			foreach ($attaches as $key => $attach)
			{
				$state = $states[(int)$attach->getVoteId()] ?? null;
				if ($state !== null && $this->isModeObserved($state, $enabled) && $this->isChatPoll($attach))
				{
					$versioned[$key] = $attach;
				}
			}
			$fresh = PollStateService::readAttaches($versioned);
			$result = [];
			foreach ($attaches as $key => $attach)
			{
				$state = $states[(int)$attach->getVoteId()] ?? null;
				if (!$this->isChatPoll($attach))
				{
					$result[] = $this->formatCard($attach, $userId);
				}
				elseif (!$this->isModeObserved($state, $enabled))
				{
					$result[] = $this->formatObservingMode($attach, $userId);
				}
				else
				{
					// A card without versions is not reread: no version marks it as newer than it is.
					$card = isset($versioned[$key]) ? $fresh[(int)$attach->getAttachId()] : $attach;
					$result[] = $this->withVersions($this->formatCard($card, $userId), $state);
				}
			}

			return $result;
		};

		return PollStateService::isStateWritten() ? PollStateService::onMaster($read) : $read();
	}

	/**
	 * Formats the attachment reread under the poll lock with the state the lock has read, without reading
	 * them again: the snapshot of a write under that lock.
	 *
	 * @internal
	 */
	public function formatLocked(Attach $fresh, int $userId, ?array $state): array
	{
		return $this->withVersions($this->formatCard($fresh, $userId), $state);
	}

	private function formatVersioned(Attach $attach, int $userId, ?array $state): array
	{
		return $this->withVersions(
			$this->formatCard(PollStateService::readAttach((int)$attach->getAttachId()), $userId),
			$state,
		);
	}

	/**
	 * The mode is not observed yet: the poll is enrolled or switched once, under its lock.
	 */
	private function formatObservingMode(Attach $attach, int $userId): array
	{
		$voteId = (int)$attach->getVoteId();

		$state = PollStateService::synchronizeMode($voteId);

		return $this->formatVersioned($attach, $userId, $state);
	}

	private function isModeObserved(?array $state, bool $enabled): bool
	{
		return $state === null ? !$enabled : ($state['PROTOCOL_ENABLED'] === 'Y') === $enabled;
	}

	/**
	 * @param Attach[] $attaches
	 * @return array[] the states of the chat polls by the poll ID
	 */
	private function readStates(array $attaches): array
	{
		$voteIds = [];
		foreach ($attaches as $attach)
		{
			if ($this->isChatPoll($attach))
			{
				$voteIds[] = (int)$attach->getVoteId();
			}
		}
		if (empty($voteIds))
		{
			return [];
		}
		$rows = ImPollStateTable::getList([
			'select' => ['VOTE_ID', 'CYCLE_VERSION', 'STATE_VERSION', 'PROTOCOL_ENABLED'],
			'filter' => ['@VOTE_ID' => array_unique($voteIds)],
		]);
		$states = [];
		while ($row = $rows->fetch())
		{
			$states[(int)$row['VOTE_ID']] = $row;
		}

		return $states;
	}

	private function isChatPoll(Attach $attach): bool
	{
		return $attach->getConnector() instanceof ImMessageConnector;
	}

	private function withVersions(array $result, ?array $state): array
	{
		if ($state !== null)
		{
			$result['cycleVersion'] = (int)$state['CYCLE_VERSION'];
			$result['stateVersion'] = (int)$state['STATE_VERSION'];
			$result['lifecycleEnabled'] = $state['PROTOCOL_ENABLED'] === 'Y';
		}

		return $result;
	}

	private function formatCard(Attach $attach, int $userId): array
	{
		$signedAttachId = (new AttachedVoteSigner())->sign($attach->getAttachId());

		$result = [
			'ID' => (int)$attach['ID'],
			'VOTE_ID' => (int)$attach['VOTE_ID'],
			'COUNTER' => (int)$attach['COUNTER'],
			'QUESTIONS' => $attach['QUESTIONS'],
			'ANONYMITY' => (int)$attach['ANONYMITY'],
			'OPTIONS' => (int)$attach['OPTIONS'] & ~Option::ALLOW_OWN_ANSWER,
			'allowOwnAnswer' => $attach->getOwnAnswerId() !== null,
			'userAnswerMap' => $attach->getUserEventsAnswersStatByUserId($userId),
			'canEdit' => $attach->canEdit($userId),
			'canVote' => $attach->canParticipate($userId) && $attach->canVote($userId)->isSuccess(),
			'canRevote' => $attach->canParticipate($userId)
				&& $attach->canRevote($userId)->isSuccess()
				&& $attach['OPTIONS'] & Option::ALLOW_REVOTE
			,
			'isVoted' => (bool)$attach->isVotedFor($userId),
			'signedAttachId' => $signedAttachId,
			'resultUrl' => $this->urlService->getResultUrl($signedAttachId, $attach['UID'] ?? null),
			'downloadUrl' => $this->getDownloadUrl($signedAttachId),
			'entityId' => (int)$attach->getEntityId(),
			'isFinished' => $attach->isFinished(),
			'deadline' => $attach['DEADLINE'] instanceof DateTime ? $attach['DEADLINE']->format('c') : null,
		];

		if ($attach->getConnector() instanceof ImMessageConnector && Feature::isEnabled(PollsLifecycleFlag::class))
		{
			$authorId = (int)$attach['AUTHOR_ID'];
			$result['isAuthor'] = $userId > 0 && $authorId > 0 && $userId === $authorId;
		}

		return $result;
	}

	private function getDownloadUrl(string $signedAttachId): string
	{
		return UrlManager::getInstance()
			->create('vote.AttachedVote.download', ['signedAttachId' => $signedAttachId])
			->getUri()
		;
	}
}
