<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\OnlyOffice\Save;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Models\GuestUser;

/**
 * Takes away the ended sessions of a key nothing is to be bound to any more (Bitrix24 task 798628).
 *
 * A terminated session is kept for the final callback of the editor server to find it after the drop; nothing else
 * comes for the key after that callback, and nothing at all for a key the server does not hold. The session of a
 * person who has lost the right stays: it is what refuses him the key, see {@see RevokedOnKeyCheck}. The sessions of
 * the people who may still edit - those the trash ended, a file restored since included - refuse nothing and go, or
 * they would be kept until the file leaves the trash.
 */
final class TerminatedSessionCleaner
{
	/** @var array<string, bool> whether a person is revoked on a key, by the key and the user */
	private array $revokedByPerson = [];

	public function __construct(
		private readonly RevokedOnKeyCheck $revokedOnKeyCheck,
	)
	{
	}

	/**
	 * The sessions of the key are read at once and judged by person, a guest by his own session; those read terminated
	 * of the people who may edit go by their ids with one statement, a session terminated since the read stays.
	 */
	public function removeAfterFinalCallback(string $documentKey): void
	{
		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::OnlyOffice->value,
				'=EXTERNAL_HASH' => $documentKey,
			],
		]);

		$terminatedByUser = [];
		$endedByUser = [];
		$liveByUser = [];
		foreach ($sessions as $session)
		{
			$userId = (int)$session->getUserId();
			if ($session->isTerminated())
			{
				$terminatedByUser[$userId][] = $session;
			}
			if ($session->isTerminal())
			{
				$endedByUser[$userId][] = $session;
			}
			else
			{
				$liveByUser[$userId][] = $session;
			}
		}

		$idsToRemove = [];
		// a check which breaks on a person leaves his records, while those of the people judged before him go
		try
		{
			foreach ($terminatedByUser as $userId => $terminatedSessions)
			{
				if (GuestUser::isGuestUserId($userId))
				{
					foreach ($terminatedSessions as $session)
					{
						if (!$this->revokedOnKeyCheck->isRevoked([$session]))
						{
							$idsToRemove[] = (int)$session->getId();
						}
					}

					continue;
				}

				$isRevoked = $this->revokedByPerson[$documentKey . '|' . $userId]
					??= $this->revokedOnKeyCheck->isRevokedAmong($endedByUser[$userId], $liveByUser[$userId] ?? [])
				;
				if (!$isRevoked)
				{
					foreach ($terminatedSessions as $session)
					{
						$idsToRemove[] = (int)$session->getId();
					}
				}
			}
		}
		finally
		{
			DocumentSessionTable::deleteTerminatedOnlyOfficeByIds($idsToRemove);
		}
	}

	/**
	 * @return bool true when the session went
	 */
	public function removeUnlessRevoked(DocumentSession $session): bool
	{
		if ($this->isRevoked($session))
		{
			return false;
		}
		$session->delete();

		return true;
	}

	private function isRevoked(DocumentSession $session): bool
	{
		$userId = (int)$session->getUserId();
		// a guest shares the user id with every other guest and is judged by his session alone
		if (GuestUser::isGuestUserId($userId))
		{
			return $this->revokedOnKeyCheck->isRevoked([$session]);
		}

		$documentKey = $session->getExternalHash();

		return $this->revokedByPerson[$documentKey . '|' . $userId]
			??= $this->revokedOnKeyCheck->isRevokedOnKey($documentKey, $userId)
		;
	}
}
