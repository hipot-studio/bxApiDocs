<?php

namespace Bitrix\Superset\Internal\Entities;

/**
 * What came of an attempt to move a Superset account to the login derived from the user ID.
 *
 * The callers put toArray() into their results under the key `legacyLoginMigration`, so the proxy can log it.
 * The old login is left out on purpose: it is often the email of the employee.
 */
final class LegacyLoginMigrationOutcome
{
	/** The account is moved in Superset and in the local record. */
	public const MOVED = 'moved';
	/** Superset already held the derived login; the local record is brought to it. */
	public const COMPLETED = 'completed';
	/** The account is left as it is: the login is taken, Superset did not answer the lookup, the records differ. */
	public const REFUSED = 'refused';
	/** Superset did not rename the account, or the local record was not saved after the rename. */
	public const FAILED = 'failed';
	/** Nothing to do: the account is of the current format, shared, or has no local record. */
	public const SKIPPED = 'skipped';

	/**
	 * @param array|null $account The account under the derived login when Superset holds it, otherwise null.
	 */
	public function __construct(
		public readonly string $status,
		public readonly int $supersetUserId,
		public readonly string $login,
		public readonly ?array $account = null,
		public readonly string $reason = '',
	)
	{
	}

	/**
	 * Only an attempt that changed or tried to change something is worth reporting.
	 */
	public function isReportable(): bool
	{
		return $this->status !== self::SKIPPED;
	}

	/**
	 * @return array{status: string, supersetUserId: int, login: string, reason: string}
	 */
	public function toArray(): array
	{
		return [
			'status' => $this->status,
			'supersetUserId' => $this->supersetUserId,
			'login' => $this->login,
			'reason' => $this->reason,
		];
	}
}
