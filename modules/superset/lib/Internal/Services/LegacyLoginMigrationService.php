<?php

namespace Bitrix\Superset\Internal\Services;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;
use Bitrix\Superset\Internal\Api\Security\Users;
use Bitrix\Superset\Internal\Connector\SupersetInstance;
use Bitrix\Superset\Internal\Entities\LegacyLoginMigrationOutcome;
use Bitrix\Superset\Internal\Entities\User;
use Bitrix\Superset\Internal\HttpStatus;
use Bitrix\Superset\Internal\Repositories\LocalUserRepository;
use Bitrix\Superset\Internal\Support\AbstractSupersetContext;

/**
 * Moves a Superset account that keeps a login of the old format to the login derived from the user ID.
 *
 * Accounts created before the logins were derived from the user ID keep their old login, while the portal
 * names the employee by the derived one, so the chart data export cannot be bound to such an account.
 * The account is renamed in Superset first and in the local user record then. Any refusal leaves the account
 * as it is, and the caller issues the guest token without the export.
 *
 * Every step brings the account to the same derived login, so parallel requests need no lock: they write
 * the same values. Superset is never put back to the old login. A local record left behind by a failed save
 * is completed by the next call, once Superset already holds the derived login, so the sign-in to the editor,
 * which is built from the local record, follows Superset again.
 */
class LegacyLoginMigrationService extends AbstractSupersetContext
{
	private const LOGIN_PATTERN = '/^[0-9a-f]{16}$/D';
	private const EMAIL_DOMAIN = '@bitrix.info';
	// A frozen instance must not hold the guest token or the sign-in for long
	private const TIME_LIMIT_SECONDS = 8.0;

	/**
	 * The login of the employee comes from the portal in the same request as the client of the account, both taken
	 * from the current user of the portal; the user does not set it. The proxy holds no portal user ID to check it
	 * against, so a login that is already taken is the only one refused.
	 *
	 * @param array $supersetUserData The account as Superset returns it: `id`, `username` and `email`.
	 * @param string $login The login the portal derives for the employee.
	 */
	public function migrate(array $supersetUserData, string $login): LegacyLoginMigrationOutcome
	{
		$userId = (int)($supersetUserData['id'] ?? 0);
		$supersetLogin = (string)($supersetUserData['username'] ?? '');
		if ($userId <= 0 || $supersetLogin === '' || !self::isDerivedLogin($login))
		{
			return $this->createOutcome(LegacyLoginMigrationOutcome::SKIPPED, $userId, $login);
		}

		if ($supersetLogin === $login)
		{
			return $this->completeLocalRecord($userId, $login);
		}

		// An account of the current format with another login is not a legacy one and is not touched
		if (self::isDerivedLogin($supersetLogin))
		{
			return $this->createOutcome(LegacyLoginMigrationOutcome::SKIPPED, $userId, $login);
		}

		return $this->moveAccount($userId, $supersetUserData, $login);
	}

	/**
	 * Whether the login has the format derived from the user ID.
	 */
	public static function isDerivedLogin(string $login): bool
	{
		return preg_match(self::LOGIN_PATTERN, $login) === 1;
	}

	private function moveAccount(int $userId, array $supersetUserData, string $login): LegacyLoginMigrationOutcome
	{
		$email = $login . self::EMAIL_DOMAIN;
		$movedAccount = ['username' => $login, 'email' => $email] + $supersetUserData;

		$localUser = $this->findLocalUser($userId);
		if (!$this->isEmployeeRecord($localUser))
		{
			return $this->createOutcome(LegacyLoginMigrationOutcome::SKIPPED, $userId, $login);
		}

		// A parallel request has moved the account since Superset was read
		if ($localUser->getLogin() === $login)
		{
			return $this->createOutcome(LegacyLoginMigrationOutcome::SKIPPED, $userId, $login, $movedAccount);
		}

		if ($localUser->getLogin() !== (string)$supersetUserData['username'])
		{
			return $this->createOutcome(
				LegacyLoginMigrationOutcome::REFUSED,
				$userId,
				$login,
				reason: 'The local record keeps another login than Superset',
			);
		}

		if ($this->findLocalUserByLogin($login) !== null)
		{
			return $this->createOutcome(
				LegacyLoginMigrationOutcome::REFUSED,
				$userId,
				$login,
				reason: 'The login is taken by another local record',
			);
		}

		$api = new Users($this->createLimitedConnector(self::TIME_LIMIT_SECONDS));
		if ($this->isLoginTaken($api, $login))
		{
			return $this->createOutcome(
				LegacyLoginMigrationOutcome::REFUSED,
				$userId,
				$login,
				reason: 'The login is taken in Superset, or the lookup is not read',
			);
		}

		// A rename without an answer may still have been applied: what Superset holds decides
		if (
			!$this->renameInSuperset($api, $userId, $login, $email)
			&& $this->readSupersetLogin($api, $userId) !== $login
		)
		{
			return $this->createOutcome(
				LegacyLoginMigrationOutcome::FAILED,
				$userId,
				$login,
				reason: 'Superset did not rename the account',
			);
		}

		// Superset holds the derived login from here on, whatever happens to the local record
		if (!$this->saveLocalLogin($localUser, $login))
		{
			return $this->createOutcome(
				LegacyLoginMigrationOutcome::FAILED,
				$userId,
				$login,
				$movedAccount,
				'The local record is not saved; the next call completes it',
			);
		}

		return $this->createOutcome(LegacyLoginMigrationOutcome::MOVED, $userId, $login, $movedAccount);
	}

	/**
	 * The local record of an account that Superset already holds under the derived login is brought to it.
	 */
	private function completeLocalRecord(int $userId, string $login): LegacyLoginMigrationOutcome
	{
		$localUser = $this->findLocalUser($userId);
		if (
			!$this->isEmployeeRecord($localUser)
			|| $localUser->getLogin() === $login
			|| self::isDerivedLogin($localUser->getLogin())
		)
		{
			return $this->createOutcome(LegacyLoginMigrationOutcome::SKIPPED, $userId, $login);
		}

		if (!$this->saveLocalLogin($localUser, $login))
		{
			return $this->createOutcome(
				LegacyLoginMigrationOutcome::FAILED,
				$userId,
				$login,
				reason: 'The local record is not saved',
			);
		}

		return $this->createOutcome(LegacyLoginMigrationOutcome::COMPLETED, $userId, $login);
	}

	/**
	 * The shared account of the instance has no client and never belongs to an employee.
	 */
	private function isEmployeeRecord(?User $localUser): bool
	{
		return $localUser !== null && $localUser->getClientId() !== '';
	}

	private function createOutcome(
		string $status,
		int $userId,
		string $login,
		?array $account = null,
		string $reason = '',
	): LegacyLoginMigrationOutcome
	{
		return new LegacyLoginMigrationOutcome($status, $userId, $login, $account, $reason);
	}

	protected function findLocalUser(int $externalId): ?User
	{
		return (new LocalUserRepository())->findByExternalId($this->server, $externalId);
	}

	protected function findLocalUserByLogin(string $login): ?User
	{
		return (new LocalUserRepository())->findByLogin($this->server, $login);
	}

	protected function saveLocalLogin(User $localUser, string $login): bool
	{
		try
		{
			return (new LocalUserRepository())->save($localUser->setLogin($login))->isSuccess();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * An answer that cannot be read counts as a taken login: the account is not renamed blindly.
	 */
	private function isLoginTaken(Users $api, string $login): bool
	{
		$requestResult = $api->getUserByName($login);
		if (!$requestResult->isSuccess() || $requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return true;
		}

		// Only a well-formed zero count frees the login
		return ($this->decodeObject($requestResult->getAnswer())['count'] ?? null) !== 0;
	}

	/**
	 * @return string|null The login Superset holds for the account, null when it cannot be read.
	 */
	private function readSupersetLogin(Users $api, int $userId): ?string
	{
		$requestResult = $api->getUserById($userId);
		if (!$requestResult->isSuccess() || $requestResult->getHttpStatus() !== HttpStatus::OK)
		{
			return null;
		}

		$login = $this->decodeObject($requestResult->getAnswer())['result']['username'] ?? null;

		return is_string($login) && $login !== '' ? $login : null;
	}

	/**
	 * Unlike decode(), an answer that is valid JSON but not an object comes back as null.
	 */
	private function decodeObject(string $answer): ?array
	{
		try
		{
			$decoded = Json::decode($answer);
		}
		catch (ArgumentException)
		{
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	private function renameInSuperset(Users $api, int $userId, string $login, string $email): bool
	{
		$requestResult = $api->updateUser($userId, ['username' => $login, 'email' => $email]);

		return $requestResult->isSuccess() && $requestResult->getHttpStatus() === HttpStatus::OK;
	}

	/**
	 * A copy of the connector: the limit must not reach the requests of the caller.
	 */
	protected function createLimitedConnector(float $timeLimit): SupersetInstance
	{
		return (clone $this->connector)->limitTotalTime($timeLimit);
	}
}
