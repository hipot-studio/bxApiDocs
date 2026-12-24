<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Rest;

use Bitrix\Main\UserTable;

/**
 * @see \Bitrix\Rest\Internal\Access\User\Rule\AuthorizeRule
 */
class SignedUserAccessGate
{
	public function canAuthorize(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$row = $this->loadUserRow($userId);
		if ($row === null)
		{
			return false;
		}

		return $this->canAuthorizeRow($row);
	}

	/** @param array<string, mixed> $row */
	public function canAuthorizeRow(array $row): bool
	{
		return $this->isActive($row)
			&& !$this->isBlocked($row)
			&& !$this->hasPendingConfirmation($row)
			&& !$this->isExternalAuthAccount($row)
			&& !$this->lacksLoginHistory($row);
	}

	private function isActive(array $row): bool
	{
		return ($row['ACTIVE'] ?? null) === 'Y';
	}

	private function isBlocked(array $row): bool
	{
		return ($row['BLOCKED'] ?? null) === 'Y';
	}

	private function hasPendingConfirmation(array $row): bool
	{
		return !empty($row['CONFIRM_CODE']);
	}

	/**
	 * Bots, IM-connector users, REST system user, e-commerce buyers, etc. —
	 * any account whose EXTERNAL_AUTH_ID is listed by Bitrix Main as a
	 * non-interactive type. Denied for signed-user proxy authorization
	 * regardless of other fields.
	 */
	private function isExternalAuthAccount(array $row): bool
	{
		$externalAuthId = (string)($row['EXTERNAL_AUTH_ID'] ?? '');

		return (
			$externalAuthId !== ''
			&& in_array($externalAuthId, UserTable::getExternalUserTypes(), true)
		);
	}

	private function lacksLoginHistory(array $row): bool
	{
		return empty($row['LAST_LOGIN']) || empty($row['LAST_ACTIVITY_DATE']);
	}

	/**
	 * Loads the user record needed for admission checks. Extracted as a
	 * protected method so tests can override via anonymous subclass without
	 * dragging callable dependency injection into the production API.
	 *
	 * @return array<string,mixed>|null
	 */
	protected function loadUserRow(int $userId): ?array
	{
		return UserTable::getList([
			'filter' => ['=ID' => $userId],
			'select' => ['ACTIVE', 'BLOCKED', 'CONFIRM_CODE', 'LAST_LOGIN', 'LAST_ACTIVITY_DATE', 'EXTERNAL_AUTH_ID'],
			'limit' => 1,
		])->fetch() ?: null;
	}
}
