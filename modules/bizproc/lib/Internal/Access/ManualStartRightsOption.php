<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Access;

use Bitrix\Bizproc\Internal\Container;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\UserTable;
use Throwable;

final class ManualStartRightsOption extends Option
{
	public const MODULE_ID = 'bizproc';
	public const NAME = 'manual_start_rights_enabled';
	public const VALUE_ENABLED = 'Y';
	public const VALUE_DISABLED = 'N';
	public const LOCK_NAME = 'bizproc_access_permissions';
	private const GENERATION_NAME = 'manual_start_rights_enabled_generation';
	private const MANUAL_START_NODE_FLAG_GENERATION_NAME = 'manual_start_node_flag_generation';
	private const FIXTURE_OWNER_NAME = 'manual_start_rights_fixture_owner';
	private const FIXTURE_LEASE_NAME = 'manual_start_rights_fixture_lease';
	private const FIXTURE_ROLES_NAME = 'manual_start_rights_fixture_roles';
	private const FIXTURE_SLOT_NAME = 'manual_start_rights_fixture_slot';
	private const FIXTURE_CLAIM_LOCK = 'bizproc_manual_start_fixture_claim';
	private const FIXTURE_LOGIN_PREFIXES = ['bpmsn_', 'bpdfs_', 'bpsff_'];
	private static int $primaryLockDepth = 0;

	public static function isEnabled(): bool
	{
		return Option::get(self::MODULE_ID, self::NAME, self::VALUE_DISABLED) === self::VALUE_ENABLED;
	}

	/** Read the committed option on the primary for write-path decisions. */
	public static function isEnabledFromMaster(): bool
	{
		return self::getValueFromMaster() === self::VALUE_ENABLED;
	}

	public static function getValueFromMaster(): ?string
	{
		return self::readRawValue(self::NAME);
	}

	/** Whether the current Y is still owned by the active E2E fixture. */
	public static function isFixtureOwnedEnable(): bool
	{
		$owner = self::getFixtureOwner();

		return self::isEnabledFromMaster()
			&& $owner !== null
			&& $owner['generation'] === self::getGeneration();
	}

	/** Promote a fixture-owned Y to a permanent enable after an administrator confirms a new grant. */
	public static function promoteFixtureOwnedEnableInTransaction(): void
	{
		if (!self::isFixtureOwnedEnable())
		{
			return;
		}

		self::recordPermissionChangeInTransaction();
		self::writeRawValue(self::FIXTURE_OWNER_NAME, null);
	}

	public static function enable(): void
	{
		self::setExplicitValue(self::VALUE_ENABLED);
	}

	public static function setValue(?string $value): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			self::setValueInTransaction($value);
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
		self::invalidateOptionCache();
	}

	/** Persist an administrator's explicit feature-flag choice and relinquish temporary fixture ownership. */
	public static function setExplicitValue(?string $value): void
	{
		self::withAccessPermissionsLock(static function () use ($value): void
		{
			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$owner = self::readRawValue(self::FIXTURE_OWNER_NAME);
				$generation = self::getGeneration();
				self::setValueInTransaction($value);
				if ($owner !== null)
				{
					if (self::getGeneration() === $generation)
					{
						self::recordPermissionChangeInTransaction();
					}
					self::writeRawValue(self::FIXTURE_OWNER_NAME, null);
				}
				elseif (self::readRawValue(self::FIXTURE_SLOT_NAME) !== null)
				{
					// Even an explicit same-value choice invalidates a fixture's preparation snapshot.
					self::recordPermissionChangeInTransaction();
				}
				$connection->commitTransaction();
			}
			catch (Throwable $exception)
			{
				$connection->rollbackTransaction();
				throw $exception;
			}
		});

		self::invalidateOptionCache();
	}

	/** Run a callback while holding the shared permissions lock on its primary DB connection. */
	public static function withAccessPermissionsLock(callable $callback): mixed
	{
		$connection = self::acquireAccessPermissionsLock();
		try
		{
			return $callback();
		}
		finally
		{
			self::releaseAccessPermissionsLock($connection);
		}
	}

	/** Run tag-scoped fixture cleanup only while no newer owner has reused the same tag. */
	public static function withFixtureOwnershipGuard(string $tag, string $ownerToken, callable $callback): bool
	{
		return self::withAccessPermissionsLock(static function () use ($tag, $ownerToken, $callback): bool {
			$stored = self::readRawValue(self::FIXTURE_SLOT_NAME);
			$slot = is_string($stored) ? json_decode($stored, true) : null;
			if (
				is_array($slot)
				&& ($slot['tag'] ?? null) === $tag
				&& is_string($slot['ownerToken'] ?? null)
				&& !hash_equals($slot['ownerToken'], $ownerToken)
			)
			{
				return false;
			}

			$callback();

			return true;
		});
	}

	public static function acquireAccessPermissionsLock(): object
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			if (!$connection->lock(self::LOCK_NAME, 10))
			{
				throw new \RuntimeException('Manual-start permissions lock could not be acquired');
			}
			self::$primaryLockDepth++;

			return $connection;
		}
		catch (Throwable $exception)
		{
			$pool->useMasterOnly(false);
			throw $exception;
		}
	}

	public static function releaseAccessPermissionsLock(object $connection): void
	{
		$pool = Application::getInstance()->getConnectionPool();
		try
		{
			if (!$connection->unlock(self::LOCK_NAME))
			{
				throw new \RuntimeException('Manual-start permissions lock could not be released');
			}
		}
		finally
		{
			self::$primaryLockDepth--;
			$pool->useMasterOnly(false);
		}
	}

	/** Claim the portal-wide fixture slot; the persisted expiry recovers from a worker that disappears. */
	public static function claimFixtureSlot(
		string $tag,
		string $scope,
		int $ttl,
		?string $resumeToken,
		?callable $createRecovery = null,
		?array &$claimedRecovery = null,
	): ?string
	{
		$pool = Application::getInstance()->getConnectionPool();
		// MySQL 5.6 releases the previous named lock when the same connection acquires another.
		$claimConnection = $pool->getConnection(self::FIXTURE_CLAIM_LOCK)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::FIXTURE_CLAIM_LOCK);
		$pool->useMasterOnly(true);
		$claimLockAcquired = false;
		$expiredFixtureRolesDeleted = false;
		try
		{
			$claimLockAcquired = $claimConnection->lock(self::FIXTURE_CLAIM_LOCK, 10);
			if (!$claimLockAcquired)
			{
				throw new \RuntimeException('Manual-start fixture claim lock could not be acquired');
			}

			$expiredSlot = null;
			$ownerToken = self::withAccessPermissionsLock(
				static function () use (
					$tag,
					$scope,
					$ttl,
					$resumeToken,
					$createRecovery,
					&$claimedRecovery,
					&$expiredSlot,
					&$expiredFixtureRolesDeleted,
				): ?string {
					return self::claimFixtureSlotInLock(
						$tag,
						$scope,
						$ttl,
						$resumeToken,
						$createRecovery,
						$claimedRecovery,
						$expiredSlot,
						$expiredFixtureRolesDeleted,
					);
				},
			);

			if ($expiredSlot === null)
			{
				if ($expiredFixtureRolesDeleted)
				{
					PermissionCache::getInstance()->clearGlobal();
				}

				return $ownerToken;
			}

			self::deleteExpiredFixtureUsers($expiredSlot);
			if ($expiredFixtureRolesDeleted)
			{
				PermissionCache::getInstance()->clearGlobal();
			}

			return self::withAccessPermissionsLock(
				static function () use ($tag, $scope, $ttl, $resumeToken, $createRecovery, &$claimedRecovery): ?string {
					if ($resumeToken !== null)
					{
						// Takeover was already started. Finish cleanup without reopening the old lease.
						self::writeRawValue(self::FIXTURE_SLOT_NAME, null);

						return null;
					}

					$claimedRecovery = $createRecovery !== null ? $createRecovery() : null;
					$ownerToken = bin2hex(random_bytes(16));
					self::writeFixtureSlot($tag, $scope, $ownerToken, $ttl, $claimedRecovery);

					return $ownerToken;
				},
			);
		}
		finally
		{
			try
			{
				if ($claimLockAcquired)
				{
					$claimConnection->unlock(self::FIXTURE_CLAIM_LOCK);
				}
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
	}

	private static function claimFixtureSlotInLock(
		string $tag,
		string $scope,
		int $ttl,
		?string $resumeToken,
		?callable $createRecovery,
		?array &$claimedRecovery,
		?array &$expiredSlot,
		bool &$expiredFixtureRolesDeleted,
	): ?string
	{
		$stored = self::readRawValue(self::FIXTURE_SLOT_NAME);
		$slot = is_string($stored) ? json_decode($stored, true) : null;
		$previousLease = $resumeToken !== null ? self::readFixtureLease($tag) : null;
		$ownerToken = bin2hex(random_bytes(16));
		$recovery = null;
		if ($stored === null)
		{
			// A stale local snapshot must not reopen a slot after it was released.
			if ($resumeToken !== null)
			{
				return null;
			}
		}
		else
		{
			if (!is_array($slot) || !is_int($slot['expiresAt'] ?? null) || !is_string($slot['ownerToken'] ?? null))
			{
				return null;
			}

			if ($resumeToken !== null && (
				($slot['tag'] ?? null) !== $tag
				|| ($slot['scope'] ?? null) !== $scope
				|| !hash_equals($slot['ownerToken'], $resumeToken)
			))
			{
				return null;
			}

			$slotIsActive = $slot['expiresAt'] > time();
			if (($slot['cleanupPending'] ?? false) || (!$slotIsActive && $resumeToken === null))
			{
				// Keep the expired receipt until user deletion succeeds, including across worker failures.
				$slot['cleanupPending'] = true;
				self::writeRawValue(self::FIXTURE_SLOT_NAME, json_encode($slot, JSON_THROW_ON_ERROR));
				self::restoreExpiredFixtureSlotInLock($slot);
				$expiredFixtureRolesDeleted = self::deleteExpiredFixtureRolesInLock((string)($slot['tag'] ?? ''));
				$expiredSlot = $slot;

				return null;
			}
			if ($resumeToken === null)
			{
				return null;
			}

			// A matching resume token keeps the same run identity through expiry. Only a genuinely new
			// owner receives a new token; cleanup retries from the original client can then still resume.
			$ownerToken = $slot['ownerToken'];
			$recovery = is_array($slot['recovery'] ?? null) ? $slot['recovery'] : null;
		}

		$claimedRecovery = $recovery ?? ($createRecovery !== null ? $createRecovery() : null);
		self::writeFixtureSlot($tag, $scope, $ownerToken, $ttl, $claimedRecovery);
		if (
			$previousLease !== null
			&& $previousLease['scope'] === $scope
			&& hash_equals($previousLease['ownerToken'], (string)$resumeToken)
			&& $previousLease['expectedGeneration'] === self::getGeneration()
		)
		{
			// Resuming an expired slot rotates its fencing token; carry the per-tag lease forward
			// atomically under the same lock so legitimate fixture saves do not keep the old token.
			self::writeFixtureLease($tag, $previousLease['expectedGeneration'], $scope, $ownerToken);
		}

		return $ownerToken;
	}

	private static function writeFixtureSlot(
		string $tag,
		string $scope,
		string $ownerToken,
		int $ttl,
		?array $recovery,
	): void
	{
		self::writeRawValue(self::FIXTURE_SLOT_NAME, json_encode([
			'tag' => $tag,
			'scope' => $scope,
			'ownerToken' => $ownerToken,
			'expiresAt' => time() + $ttl,
			'recovery' => $recovery,
		], JSON_THROW_ON_ERROR));
	}

	/** Replace recovery metadata only while the persisted slot still belongs to this fixture owner. */
	public static function updateFixtureSlotRecoveryInLock(
		string $tag,
		string $scope,
		string $ownerToken,
		array $recovery,
	): bool
	{
		$slot = self::getOwnedFixtureSlot($tag, $scope, $ownerToken);
		if ($slot === null)
		{
			return false;
		}

		$existingRecovery = is_array($slot['recovery'] ?? null) ? $slot['recovery'] : [];
		if (isset($recovery['userLogins']) && is_array($recovery['userLogins']))
		{
			$recovery['userLogins'] = array_values(array_unique([
				...(is_array($existingRecovery['userLogins'] ?? null) ? $existingRecovery['userLogins'] : []),
				...$recovery['userLogins'],
			]));
		}
		$slot['recovery'] = array_merge($existingRecovery, $recovery);
		self::writeRawValue(self::FIXTURE_SLOT_NAME, json_encode($slot, JSON_THROW_ON_ERROR));

		return true;
	}

	/** Restore unchanged portal settings from the database snapshot left with an expired slot. */
	private static function restoreExpiredFixtureSlotInLock(array $slot): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			self::restoreFixtureOptionInTransaction($slot);
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
		self::invalidateOptionCache();

		$recovery = $slot['recovery'] ?? null;
		if (!is_array($recovery))
		{
			return;
		}

		$flagExpected = $recovery['flagExpected'] ?? null;
		$flagBefore = $recovery['flagBefore'] ?? null;
		$flagClass = $recovery['flagClass'] ?? null;
		$flagGenerationExpected = $recovery['flagGenerationExpected'] ?? null;
		if (
			!is_string($flagClass)
			|| !is_string($flagExpected)
			|| !is_string($flagBefore)
			|| $flagClass === ''
			// Legacy recovery records cannot prove that an administrator has not made
			// an explicit same-value choice since the fixture captured its snapshot.
			|| !is_int($flagGenerationExpected)
			|| self::getManualStartNodeFlagGeneration() !== $flagGenerationExpected
		)
		{
			return;
		}

		$flagRow = \Bitrix\Main\Config\Feature\FeatureFlagTable::getByPrimary(
			$flagClass,
			['select' => ['ENABLED']],
		)->fetch();
		$currentFlag = !$flagRow
			? 'default'
			: (in_array($flagRow['ENABLED'], [true, 'Y', 1, '1'], true) ? 'Y' : 'N');
		if ($currentFlag !== $flagExpected)
		{
			return;
		}

		match ($flagBefore)
		{
			'default' => Feature::resetToDefault($flagClass),
			'Y' => Feature::enable($flagClass),
			'N' => Feature::disable($flagClass),
		};
		Feature::clearCache();
	}

	private static function restoreFixtureOptionInTransaction(array $slot): bool
	{
		$recovery = $slot['recovery'] ?? null;
		$restored = is_array($recovery) && self::matchesFixtureOptionSnapshot($recovery);
		if ($restored)
		{
			self::setValueInTransaction($recovery['optionBefore']);
		}

		$tag = $slot['tag'] ?? null;
		if (is_string($tag) && $tag !== '')
		{
			$owner = self::getFixtureOwner();
			if (($owner['tag'] ?? null) === $tag)
			{
				self::writeRawValue(self::FIXTURE_OWNER_NAME, null);
			}
			self::clearFixtureLease($tag);
		}

		return $restored;
	}

	private static function matchesFixtureOptionSnapshot(array $recovery): bool
	{
		if (!array_key_exists('optionBefore', $recovery))
		{
			return false;
		}

		$optionBefore = $recovery['optionBefore'];
		$optionExpected = array_key_exists('optionExpected', $recovery) ? $recovery['optionExpected'] : $optionBefore;
		$generationExpected = $recovery['optionGenerationExpected'] ?? $recovery['optionGenerationBefore'] ?? null;

		return ($optionBefore === null || is_string($optionBefore))
			&& self::getValueFromMaster() === $optionExpected
			&& self::getGeneration() === $generationExpected;
	}

	private static function deleteExpiredFixtureRolesInLock(string $tag): bool
	{
		if ($tag === '')
		{
			return false;
		}

		$roleIds = self::getFixtureRoles($tag);
		$repository = Container::getAccessRepository();
		if ($roleIds !== [] && $repository === null)
		{
			throw new \RuntimeException('Access repository is unavailable for expired fixture role cleanup');
		}
		foreach ($roleIds as $roleId)
		{
			$repository->deleteRole($roleId);
		}
		self::clearFixtureRoles($tag);

		return $roleIds !== [];
	}

	private static function deleteExpiredFixtureUsers(array $slot): void
	{
		$tag = $slot['tag'] ?? null;
		$logins = $slot['recovery']['userLogins'] ?? null;
		if (!is_string($tag) || $tag === '' || !is_array($logins))
		{
			return;
		}

		$loginPrefixes = array_map(
			static fn (string $prefix): string => $prefix . $tag . '_',
			self::FIXTURE_LOGIN_PREFIXES,
		);
		foreach (array_unique(array_filter($logins, 'is_string')) as $login)
		{
			if (!array_filter($loginPrefixes, static fn (string $prefix): bool => str_starts_with($login, $prefix)))
			{
				continue;
			}

			$user = UserTable::query()->setSelect(['ID', 'LOGIN', 'EMAIL'])->where('LOGIN', $login)->fetch();
			if (!$user || $user['LOGIN'] !== $login || $user['EMAIL'] !== $login . '@example.invalid')
			{
				continue;
			}

			$userId = (int)$user['ID'];
			if (!\CUser::Delete($userId) && UserTable::query()->setSelect(['ID'])->where('ID', $userId)->fetch())
			{
				throw new \RuntimeException('Expired fixture user cleanup failed');
			}
		}
	}

	public static function refreshFixtureSlot(string $tag, string $scope, string $ownerToken, int $ttl): bool
	{
		return self::withAccessPermissionsLock(
			static fn (): bool => self::refreshFixtureSlotInLock($tag, $scope, $ownerToken, $ttl),
		);
	}

	/** Whether this run still names the persisted slot, ignoring expiry so cleanup can be idempotent. */
	public static function isFixtureSlotOwnedBy(string $tag, string $scope, string $ownerToken): bool
	{
		return self::withAccessPermissionsLock(static function () use ($tag, $scope, $ownerToken): bool {
			$stored = self::readRawValue(self::FIXTURE_SLOT_NAME);
			$slot = is_string($stored) ? json_decode($stored, true) : null;

			return is_array($slot)
				&& !($slot['cleanupPending'] ?? false)
				&& ($slot['tag'] ?? null) === $tag
				&& ($slot['scope'] ?? null) === $scope
				&& is_string($slot['ownerToken'] ?? null)
				&& hash_equals($slot['ownerToken'], $ownerToken);
		});
	}

	/** Enable the option and persist its crash-recovery snapshot as one locked transaction. */
	public static function enableFixtureSlot(string $tag, string $scope, string $ownerToken, int $ttl): bool
	{
		$enabled = self::withAccessPermissionsLock(static function () use ($tag, $scope, $ownerToken, $ttl): bool {
			$slot = self::getOwnedFixtureSlot($tag, $scope, $ownerToken);
			$recovery = $slot['recovery'] ?? null;
			if (!is_array($recovery) || !self::matchesFixtureOptionSnapshot($recovery))
			{
				return false;
			}

			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				$wasEnabled = self::isEnabledFromMaster();
				self::setValueInTransaction(self::VALUE_ENABLED);
				$generation = self::getGeneration();
				$recovery['optionExpected'] = self::VALUE_ENABLED;
				$recovery['optionGenerationExpected'] = $generation;
				self::writeFixtureSlot($tag, $scope, $ownerToken, $ttl, $recovery);
				self::writeFixtureLease($tag, $generation, $scope, $ownerToken);
				if (!$wasEnabled)
				{
					self::recordFixtureOwnerInTransaction($tag);
				}

				$connection->commitTransaction();
			}
			catch (Throwable $exception)
			{
				$connection->rollbackTransaction();
				throw $exception;
			}

			return true;
		});

		if ($enabled)
		{
			self::invalidateOptionCache();
		}

		return $enabled;
	}

	public static function refreshFixtureSlotInLock(string $tag, string $scope, string $ownerToken, int $ttl): bool
	{
		$slot = self::getOwnedFixtureSlot($tag, $scope, $ownerToken);
		if ($slot === null)
		{
			return false;
		}

		$recovery = is_array($slot['recovery'] ?? null) ? $slot['recovery'] : null;
		self::writeFixtureSlot($tag, $scope, $ownerToken, $ttl, $recovery);

		return true;
	}

	private static function getOwnedFixtureSlot(string $tag, string $scope, string $ownerToken): ?array
	{
		$stored = self::readRawValue(self::FIXTURE_SLOT_NAME);
		$slot = is_string($stored) ? json_decode($stored, true) : null;

		return is_array($slot)
			&& !($slot['cleanupPending'] ?? false)
			&& ($slot['tag'] ?? null) === $tag
			&& ($slot['scope'] ?? null) === $scope
			&& is_string($slot['ownerToken'] ?? null)
			&& hash_equals($slot['ownerToken'], $ownerToken)
			&& is_int($slot['expiresAt'] ?? null)
			&& $slot['expiresAt'] > time()
			? $slot
			: null;
	}

	public static function restoreAndReleaseFixtureSlot(
		string $tag,
		string $scope,
		string $ownerToken,
		?bool &$optionRestored = null,
	): bool
	{
		$optionRestored = false;
		$rolesDeleted = false;
		$released = self::withAccessPermissionsLock(static function () use ($tag, $scope, $ownerToken, &$rolesDeleted, &$optionRestored): bool {
			$slot = self::getOwnedFixtureSlot($tag, $scope, $ownerToken);
			if ($slot === null)
			{
				return false;
			}

			$fixtureRoleIds = self::getFixtureRoles($tag);
			$repository = Container::getAccessRepository();
			if ($fixtureRoleIds !== [] && $repository === null)
			{
				throw new \RuntimeException('Access repository is unavailable for fixture role cleanup');
			}

			$connection = Application::getConnection();
			$connection->startTransaction();
			try
			{
				foreach ($fixtureRoleIds as $roleId)
				{
					$repository->deleteRole($roleId);
				}
				$optionRestored = self::restoreFixtureOptionInTransaction($slot);
				self::clearFixtureRoles($tag);
				self::writeRawValue(self::FIXTURE_SLOT_NAME, null);
				$connection->commitTransaction();
				$rolesDeleted = $fixtureRoleIds !== [];
			}
			catch (Throwable $exception)
			{
				$connection->rollbackTransaction();
				throw $exception;
			}

			return true;
		});
		if ($released)
		{
			if ($rolesDeleted)
			{
				PermissionCache::getInstance()->clearGlobal();
			}
			self::invalidateOptionCache();
		}

		return $released;
	}

	public static function releaseFixtureSlot(string $tag, string $scope, string $ownerToken): void
	{
		self::withAccessPermissionsLock(static function () use ($tag, $scope, $ownerToken): void {
			self::releaseFixtureSlotInLock($tag, $scope, $ownerToken);
		});
	}

	public static function releaseFixtureSlotInLock(string $tag, string $scope, string $ownerToken): void
	{
		$stored = self::readRawValue(self::FIXTURE_SLOT_NAME);
		$slot = is_string($stored) ? json_decode($stored, true) : null;
		if (
			is_array($slot)
			&& !($slot['cleanupPending'] ?? false)
			&& ($slot['tag'] ?? null) === $tag
			&& ($slot['scope'] ?? null) === $scope
			&& is_string($slot['ownerToken'] ?? null)
			&& hash_equals($slot['ownerToken'], $ownerToken)
		)
		{
			self::writeRawValue(self::FIXTURE_SLOT_NAME, null);
		}
	}

	public static function setValueInTransaction(?string $value): void
	{
		if (self::readRawValue(self::NAME) === $value)
		{
			return;
		}

		self::writeRawValue(self::NAME, $value);
		self::writeRawValue(self::GENERATION_NAME, (string)(self::getGeneration() + 1));
	}

	public static function getGeneration(): int
	{
		return (int)(self::readRawValue(self::GENERATION_NAME) ?? '0');
	}

	/** Generation of explicit administrator changes to the manual-start node rollout flag. */
	public static function getManualStartNodeFlagGeneration(): int
	{
		return (int)(self::readRawValue(self::MANUAL_START_NODE_FLAG_GENERATION_NAME) ?? '0');
	}

	/** Record an explicit rollout-flag choice inside the caller's transaction and shared lock. */
	public static function recordManualStartNodeFlagChangeInTransaction(): void
	{
		if (self::$primaryLockDepth <= 0)
		{
			throw new \RuntimeException('Manual-start permissions lock is required');
		}

		self::writeRawValue(
			self::MANUAL_START_NODE_FLAG_GENERATION_NAME,
			(string)(self::getManualStartNodeFlagGeneration() + 1),
		);
	}

	public static function recordPermissionChange(): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			self::recordPermissionChangeInTransaction();
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
		self::invalidateOptionCache();
	}

	public static function recordPermissionChangeInTransaction(): void
	{
		self::writeRawValue(self::GENERATION_NAME, (string)(self::getGeneration() + 1));
	}

	public static function recordFixtureOwner(string $tag): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			self::recordFixtureOwnerInTransaction($tag);
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}
		self::invalidateOptionCache();
	}

	public static function recordFixtureOwnerInTransaction(string $tag): void
	{
		self::writeRawValue(self::FIXTURE_OWNER_NAME, json_encode([
			'tag' => $tag,
			'generation' => self::getGeneration(),
		], JSON_THROW_ON_ERROR));
		$lease = self::readFixtureLease($tag);
		self::writeFixtureLease(
			$tag,
			self::getGeneration(),
			$lease['scope'] ?? 'slider',
			$lease['ownerToken'] ?? '',
		);

		// Keep the DB-owned crash-recovery snapshot in step with a fixture-owned enable. The local
		// worker snapshot may be unavailable when the slot expires on another web node.
		$slotValue = self::readRawValue(self::FIXTURE_SLOT_NAME);
		$slot = is_string($slotValue) ? json_decode($slotValue, true) : null;
		if (
			is_array($slot)
			&& ($slot['tag'] ?? null) === $tag
			&& is_string($slot['ownerToken'] ?? null)
			&& is_string($lease['ownerToken'] ?? null)
			&& hash_equals($slot['ownerToken'], $lease['ownerToken'])
			&& is_array($slot['recovery'] ?? null)
		)
		{
			$slot['recovery']['optionExpected'] = self::readRawValue(self::NAME);
			$slot['recovery']['optionGenerationExpected'] = self::getGeneration();
			self::writeRawValue(self::FIXTURE_SLOT_NAME, json_encode($slot, JSON_THROW_ON_ERROR));
		}
	}

	/** @return array{tag: string, generation: int}|null */
	public static function getFixtureOwner(): ?array
	{
		$value = self::readRawValue(self::FIXTURE_OWNER_NAME);
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		$owner = json_decode($value, true);
		if (!is_array($owner) || !is_string($owner['tag'] ?? null) || !is_int($owner['generation'] ?? null))
		{
			return null;
		}

		return ['tag' => $owner['tag'], 'generation' => $owner['generation']];
	}

	public static function clearFixtureOwner(string $tag, int $generation): void
	{
		$owner = self::getFixtureOwner();
		if ($owner !== null && $owner['tag'] === $tag && $owner['generation'] === $generation)
		{
			Option::delete(self::MODULE_ID, ['name' => self::FIXTURE_OWNER_NAME, 'site_id' => '']);
		}
	}

	public static function restoreFixtureOwnedOption(
		string $tag,
		int $generation,
		string $expectedValue,
		?string $restoreValue,
	): bool
	{
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$owner = self::readRawValue(self::FIXTURE_OWNER_NAME);
			$ownerData = is_string($owner) ? json_decode($owner, true) : null;
			$currentValue = self::readRawValue(self::NAME);
			$currentGeneration = (int)(self::readRawValue(self::GENERATION_NAME) ?? '0');
			$restoredGeneration = $generation + ($expectedValue === $restoreValue ? 0 : 1);
			$alreadyRestored = (
				$currentValue === $restoreValue
				&& $currentGeneration === $restoredGeneration
				&& ($owner === null || (is_array($ownerData) && ($ownerData['tag'] ?? null) === $tag))
			);

			if (!$alreadyRestored && (
				($owner !== null && (
					!is_array($ownerData)
					|| ($ownerData['tag'] ?? null) !== $tag
					|| ($ownerData['generation'] ?? null) !== $generation
				))
				|| $currentValue !== $expectedValue
				|| $currentGeneration !== $generation
			))
			{
				$connection->rollbackTransaction();

				return false;
			}

			if (!$alreadyRestored && $currentValue !== $restoreValue)
			{
				self::writeRawValue(self::NAME, $restoreValue);
				self::writeRawValue(self::GENERATION_NAME, (string)($currentGeneration + 1));
			}
			self::writeRawValue(self::FIXTURE_OWNER_NAME, null);
			self::writeRawValue(self::fixtureLeaseOptionName($tag), null);
			$connection->commitTransaction();
		}
		catch (Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}

		self::invalidateOptionCache();

		return true;
	}

	public static function registerFixtureLease(
		string $tag,
		?int $expectedGeneration = null,
		string $scope = 'slider',
		string $ownerToken = '',
	): void
	{
		self::writeFixtureLease($tag, $expectedGeneration ?? self::getGeneration(), $scope, $ownerToken);
	}

	public static function clearFixtureLease(string $tag): void
	{
		$name = self::fixtureLeaseOptionName($tag);
		$value = self::readRawValue($name);
		if (self::readFixtureLease($tag) !== null || $value === $tag)
		{
			self::writeRawValue($name, null);
		}
	}

	public static function isFixtureLeaseActive(string $tag, string $ownerToken): bool
	{
		if ($tag === '' || $ownerToken === '')
		{
			return false;
		}

		$lease = self::readFixtureLease($tag);
		$slotValue = self::readRawValue(self::FIXTURE_SLOT_NAME);
		$slot = is_string($slotValue) ? json_decode($slotValue, true) : null;

		return $lease !== null
			&& hash_equals($lease['ownerToken'], $ownerToken)
			&& $lease['expectedGeneration'] === self::getGeneration()
			&& is_array($slot)
			&& !($slot['cleanupPending'] ?? false)
			&& ($slot['tag'] ?? null) === $tag
			&& ($slot['scope'] ?? null) === $lease['scope']
			&& is_string($slot['ownerToken'] ?? null)
			&& hash_equals($slot['ownerToken'], $lease['ownerToken'])
			&& is_int($slot['expiresAt'] ?? null)
			&& $slot['expiresAt'] > time();
	}

	/** @return array{expectedGeneration: int, scope: string, ownerToken: string}|null */
	private static function readFixtureLease(string $tag): ?array
	{
		$value = self::readRawValue(self::fixtureLeaseOptionName($tag));
		$lease = is_string($value) ? json_decode($value, true) : null;

		return is_array($lease)
			&& ($lease['tag'] ?? null) === $tag
			&& is_int($lease['expectedGeneration'] ?? null)
			&& is_string($lease['scope'] ?? null)
			&& is_string($lease['ownerToken'] ?? null)
			? [
				'expectedGeneration' => $lease['expectedGeneration'],
				'scope' => $lease['scope'],
				'ownerToken' => $lease['ownerToken'],
			]
			: null;
	}

	private static function writeFixtureLease(
		string $tag,
		int $expectedGeneration,
		string $scope = 'slider',
		string $ownerToken = '',
	): void
	{
		self::writeRawValue(self::fixtureLeaseOptionName($tag), json_encode([
			'tag' => $tag,
			'expectedGeneration' => $expectedGeneration,
			'scope' => $scope,
			'ownerToken' => $ownerToken,
		], JSON_THROW_ON_ERROR));
	}

	/** @param int[] $roleIds */
	public static function recordFixtureRoles(string $tag, array $roleIds): void
	{
		$name = self::fixtureRolesOptionName($tag);
		$stored = self::readRawValue($name);
		$existing = is_string($stored) ? json_decode($stored, true) : [];
		$existing = is_array($existing) ? $existing : [];
		$roleIds = array_values(array_unique(array_filter(
			[...$existing, ...$roleIds],
			static fn($roleId): bool => is_int($roleId) && $roleId > 0,
		)));
		self::writeRawValue($name, json_encode($roleIds, JSON_THROW_ON_ERROR));
	}

	/** @return int[] */
	public static function getFixtureRoles(string $tag): array
	{
		$value = self::readRawValue(self::fixtureRolesOptionName($tag));
		$roleIds = is_string($value) ? json_decode($value, true) : [];
		if (!is_array($roleIds))
		{
			return [];
		}

		return array_values(array_unique(array_filter(
			$roleIds,
			static fn($roleId): bool => is_int($roleId) && $roleId > 0,
		)));
	}

	public static function clearFixtureRoles(string $tag): void
	{
		Option::delete(self::MODULE_ID, ['name' => self::fixtureRolesOptionName($tag), 'site_id' => '']);
	}

	private static function fixtureLeaseOptionName(string $tag): string
	{
		return self::FIXTURE_LEASE_NAME . '_' . hash('sha256', $tag);
	}

	private static function fixtureRolesOptionName(string $tag): string
	{
		return self::FIXTURE_ROLES_NAME . '_' . hash('sha256', $tag);
	}

	private static function readRawValue(string $name): ?string
	{
		$pool = Application::getInstance()->getConnectionPool();
		if (self::$primaryLockDepth === 0)
		{
			$pool->useMasterOnly(true);
		}
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$escapedModule = $helper->forSql(self::MODULE_ID);
		$escapedName = $helper->forSql($name);
		$query = sprintf(
			"SELECT VALUE FROM b_option WHERE MODULE_ID = '%s' AND NAME = '%s' AND (SITE_ID IS NULL OR SITE_ID = '')",
			$escapedModule,
			$escapedName,
		);
		try
		{
			$row = $connection->query($query)->fetch();
		}
		finally
		{
			if (self::$primaryLockDepth === 0)
			{
				$pool->useMasterOnly(false);
			}
		}

		return $row ? (string)$row['VALUE'] : null;
	}

	private static function writeRawValue(string $name, ?string $value): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$moduleId = $helper->forSql(self::MODULE_ID);
		$optionName = $helper->forSql($name);
		$filter = "MODULE_ID = '{$moduleId}' AND NAME = '{$optionName}' AND (SITE_ID IS NULL OR SITE_ID = '')";
		if ($value === null)
		{
			$connection->queryExecute("DELETE FROM b_option WHERE {$filter}");

			return;
		}

		$escapedValue = $helper->forSql($value);
		if (self::readRawValue($name) === null)
		{
			$query = sprintf(
				"INSERT INTO b_option (MODULE_ID, NAME, VALUE, SITE_ID) VALUES ('%s', '%s', '%s', '')",
				$moduleId,
				$optionName,
				$escapedValue,
			);
			$connection->queryExecute($query);

			return;
		}

		$connection->queryExecute("UPDATE b_option SET VALUE = '{$escapedValue}' WHERE {$filter}");
	}

	public static function invalidateOptionCache(): void
	{
		self::clearCache(self::MODULE_ID);
	}
}
