<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\OnlyOffice\Save;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Models\GuestUser;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Says whether a person of a key had the editing taken away and has not got it back.
 *
 * Only a person with an ended editing session on the key - terminated or waiting for its drop - is judged, and by
 * the same check the revoke chose the sessions to terminate with. A guest shares the user id with every other
 * guest, so a guest is judged by the public link of his ended session alone.
 */
final class RevokedOnKeyCheck
{
	public function isRevokedOnKey(string $documentKey, int $userId): bool
	{
		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=EXTERNAL_HASH' => $documentKey,
				'=USER_ID' => $userId,
				'=TYPE' => DocumentSession::TYPE_EDIT,
			],
		]);

		$terminatedSessions = [];
		$liveSessions = [];
		foreach ($sessions as $session)
		{
			if ($session->isTerminal())
			{
				$terminatedSessions[] = $session;
			}
			else
			{
				$liveSessions[] = $session;
			}
		}

		return $this->isRevokedAmong($terminatedSessions, $liveSessions);
	}

	/**
	 * Says whether one of the people has an editing session on the key not ended yet and has lost the right to edit
	 * by every session of his on it: a revoke whose pass has not reached the document yet.
	 *
	 * @param int[] $userIds
	 */
	public function hasLiveEditorWithoutTheRight(string $documentKey, array $userIds): bool
	{
		if ($userIds === [])
		{
			return false;
		}

		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=EXTERNAL_HASH' => $documentKey,
				'@USER_ID' => $userIds,
				'=TYPE' => DocumentSession::TYPE_EDIT,
				'!@STATUS' => DocumentSessionTable::TERMINAL_STATUSES,
			],
		]);

		$sessionsByUser = [];
		foreach ($sessions as $session)
		{
			$sessionsByUser[(int)$session->getUserId()][] = $session;
		}
		foreach ($sessionsByUser as $userSessions)
		{
			if ($this->isRevoked($userSessions))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A person with an ended editing session on the key is revoked unless one of his sessions on it - ended or
	 * not - lets him edit: a drop ends every editor of his on the key. A person without an ended session is not
	 * judged, and a guest, who shares the user id with every other guest, by his ended sessions alone.
	 *
	 * @param DocumentSession[] $terminatedSessions the ended sessions of one person on one key
	 * @param DocumentSession[] $liveSessions the sessions of his on the key not ended
	 */
	public function isRevokedAmong(array $terminatedSessions, array $liveSessions): bool
	{
		$terminatedEditSessions = array_filter(
			$terminatedSessions,
			static fn(DocumentSession $session): bool => $session->isEdit(),
		);
		if ($terminatedEditSessions === [])
		{
			return false;
		}

		$userId = reset($terminatedEditSessions)->getUserId();
		if (GuestUser::isGuestUserId($userId))
		{
			return $this->isRevoked($terminatedEditSessions);
		}

		return $this->isRevoked(array_merge($terminatedEditSessions, $liveSessions));
	}

	/**
	 * @param DocumentSession[] $terminatedSessions the ended sessions of one person on one key: terminated
	 *        or waiting for their drop; or his sessions not ended, when an inactive one is to become active again.
	 */
	public function isRevoked(array $terminatedSessions): bool
	{
		$terminatedSessions = array_filter(
			$terminatedSessions,
			static fn(DocumentSession $session): bool => $session->isEdit(),
		);
		if (empty($terminatedSessions))
		{
			return false;
		}

		foreach ($terminatedSessions as $session)
		{
			$canEdit = GuestUser::isGuestUserId($session->getUserId())
				? $this->linkLetsEdit($session)
				: $this->canEditNow($session)
			;
			if ($canEdit)
			{
				return false;
			}
		}

		return true;
	}

	private function linkLetsEdit(DocumentSession $session): bool
	{
		$externalLink = $session->getContext()?->getExternalLink();

		return $externalLink !== null && $externalLink->allowEdit() && !$externalLink->isExpired();
	}

	/**
	 * Whether the person of an editing session may edit its document now: by the rights on the object, the
	 * context the session was opened in or the unified link. A person the storage gives no security context
	 * to is never taken for one without the right.
	 */
	public function canEditNow(DocumentSession $session): bool
	{
		$file = $session->getFile();
		if (!$file instanceof File)
		{
			return false;
		}

		$userId = $session->getUserId();
		$securityContext = $file->getStorage()?->getSecurityContext($userId);
		if ($securityContext === null)
		{
			return true;
		}

		// A session of a link is judged by the link read once: it lets edit while it has not expired, and
		// otherwise the rights on the file alone tell.
		$externalLink = $session->getContext()?->getExternalLink();
		if ($externalLink !== null)
		{
			$canEdit = ($externalLink->allowEdit() && !$externalLink->isExpired())
				|| $securityContext->canUpdate((int)$file->getId())
			;
		}
		else
		{
			$canEdit = $session->canEdit($securityContext);
		}
		if ($canEdit)
		{
			return true;
		}

		if (!$file->supportsUnifiedLink())
		{
			return false;
		}

		$unifiedLinkAccessLevel = ServiceLocator::getInstance()
			->get(UnifiedLinkAccessService::class)
			->check($file, $session->getContext()?->getAttachedObject(), $userId)
		;

		return $unifiedLinkAccessLevel->value >= UnifiedLinkAccessLevel::Edit->value;
	}
}
