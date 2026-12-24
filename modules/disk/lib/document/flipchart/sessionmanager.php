<?php

namespace Bitrix\Disk\Document\Flipchart;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\SessionManager as BaseSessionManager;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Main\ArgumentException;

final class SessionManager extends BaseSessionManager
{
	protected DocumentService|null $service = DocumentService::FlipChart;

	protected function buildFields(): array
	{
		$filter = parent::buildFields();
		if (!is_null($this->sessionType))
		{
			$filter['TYPE'] = $this->getEffectiveSessionType();
		}

		return $filter;
	}

	/**
	 * @return DocumentSession[]
	 * @throws ArgumentException
	 */
	public function findAllSessions(): array
	{
		$filter = $this->buildFilter();
		unset($filter['USER_ID']);

		return DocumentSession::getModelList([
			'select' => ['*'],
			'filter' => $filter,
			'order' => ['ID' => 'DESC'],
		]);
	}

	/**
	 * The sessions of the board and of all its versions in the given statuses: the still active ones first, in the
	 * order they were started, then the ones waiting for a repeated kick, whatever the waiting status: those not tried
	 * yet first, then those tried longer ago, see DocumentSessionTable::markDropAttempted().
	 *
	 * @param int[] $statuses
	 * @return DocumentSession[]
	 * @throws ArgumentException
	 */
	public function findSessionsOfAllVersions(array $statuses): array
	{
		$filter = $this->buildFilter();
		unset($filter['USER_ID'], $filter['VERSION_ID'], $filter['STATUS']);
		$filter['@STATUS'] = $statuses;

		$sessions = DocumentSession::getModelList([
			'select' => ['*'],
			'filter' => $filter,
			'order' => ['CREATE_TIME' => 'ASC', 'ID' => 'ASC'],
		]);
		$active = array_filter(
			$sessions,
			static fn (DocumentSession $session): bool => $session->getStatus() === DocumentSession::STATUS_ACTIVE,
		);

		$waiting = array_values(array_diff_key($sessions, $active));
		// stable: the sessions tried at the same time, or never, keep the order they were started in
		$triedAt = static fn (DocumentSession $session): int => $session->getDropAttemptTime()?->getTimestamp() ?? 0;
		usort($waiting, static fn (DocumentSession $a, DocumentSession $b): int => $triedAt($a) <=> $triedAt($b));

		return [...array_values($active), ...$waiting];
	}

	/**
	 * The registered user editing under the hash: the preferred one when that user has an active editing
	 * session of the hash, otherwise the one with the latest such session; null when no registered user does.
	 *
	 * @throws ArgumentException
	 */
	public function findEditingParticipantId(int $preferredUserId = 0): ?int
	{
		$participantId = null;
		foreach ($this->findAllSessions() as $session)
		{
			$userId = $session->getUserId();
			if ($userId <= 0 || $session->getType() !== DocumentSession::TYPE_EDIT)
			{
				continue;
			}

			if ($userId === $preferredUserId)
			{
				return $userId;
			}

			$participantId ??= $userId;
		}

		return $participantId;
	}
}