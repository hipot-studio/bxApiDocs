<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Mailbox\Avatar;

use Bitrix\Mail\Helper\OAuth;
use Bitrix\Mail\Internal\Service\Mailbox\SettingsWriteCoordinator;
use Bitrix\Mail\Internals\MailboxAvatarResourceTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Checks the imported picture of a mailbox against the portrait of the account it came from, without anybody
 * behind the hit: the caller has answered the questions about rights, a background agent has none to ask.
 * Only a new picture and a removal the provider confirms change the mailbox; any other end keeps the image
 * and, the busy slot of another import aside, moves the check time of the provider resource to now.
 */
final class ProviderAvatarRefresher
{
	public const OUTCOME_UPDATED = 'updated';
	public const OUTCOME_UNCHANGED = 'unchanged';
	public const OUTCOME_REMOVED = 'removed';
	public const OUTCOME_SKIPPED = 'skipped';
	public const OUTCOME_FAILED = 'failed';
	public const OUTCOME_BUSY = 'busy';
	public const OUTCOME_SUPERSEDED = 'superseded';

	private \Closure $readSnapshot;

	public function __construct(
		private readonly AvatarResourceService $resources = new AvatarResourceService(),
		private readonly SettingsWriteCoordinator $coordinator = new SettingsWriteCoordinator(),
		?\Closure $readSnapshot = null,
	)
	{
		$this->readSnapshot = $readSnapshot ?? static fn(int $mailboxId): ?array => self::findSnapshot($mailboxId);
	}

	/**
	 * @param int|null $expectedRevision the revision the caller has shown; another one in the snapshot supersedes
	 * the check before the provider is asked
	 * @param ProviderRequestDeadline|null $deadline the moment every request of the check ends by: the renewal of
	 * the token, the profile and the download. Once it holds no request the provider is not asked, and the check
	 * ends as a temporary refusal
	 * @return Result data: array{outcome: string, revision: int, resourceId: int}; successful only for updated,
	 * unchanged and removed, any other outcome carries the code of its reason. resourceId is the provider resource
	 * the mailbox pointed to when the check either marked checked or replaced, 0 when the check left it as it was
	 */
	public function refresh(
		int $mailboxId,
		?int $expectedRevision = null,
		?ProviderRequestDeadline $deadline = null,
	): Result
	{
		$snapshot = null;
		try
		{
			$snapshot = ($this->readSnapshot)($mailboxId);
			$mailbox = is_array($snapshot) ? ($snapshot['mailbox'] ?? null) : null;
			if (!is_array($mailbox))
			{
				return $this->outcome(self::OUTCOME_SKIPPED, 0, 0, AvatarResourceService::ERROR_NOT_SUPPORTED);
			}
			if ($expectedRevision !== null && self::revisionOf($snapshot) !== $expectedRevision)
			{
				return $this->outcome(
					self::OUTCOME_SUPERSEDED,
					self::revisionOf($snapshot),
					0,
					AvatarService::ERROR_VERSION_CONFLICT,
				);
			}
			$resource = $snapshot['resource'] ?? null;
			if ($mailbox['ACTIVE'] !== 'Y' || $mailbox['SERVER_TYPE'] !== 'imap')
			{
				return $this->skip($snapshot, AvatarResourceService::ERROR_NOT_SUPPORTED);
			}
			if (
				!self::isProviderResource($resource)
				|| $resource['STATE'] !== MailboxAvatarResourceTable::STATE_ATTACHED
			)
			{
				return $this->skip($snapshot, AvatarChange::ERROR_INVALID_CHANGE);
			}
			$account = (string)($resource['SOURCE_ACCOUNT'] ?? '');
			if ($account === '' || self::connectionAccount($mailbox['PASSWORD'] ?? null) !== $account)
			{
				return $this->skip($snapshot, ProviderAvatarLocator::ERROR_ACCOUNT_CHANGED);
			}

			$ran = false;
			$result = $this->resources->withProviderImportSlot(
				$mailboxId,
				function () use (&$ran, $mailboxId, $snapshot, $account, $deadline): Result {
					$ran = true;

					return $this->reconcile($mailboxId, $snapshot, $account, $deadline);
				},
			);

			return $ran
				? $result
				: $this->outcome(self::OUTCOME_BUSY, self::revisionOf($snapshot), 0, ...$result->getErrors())
			;
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$touchedId = 0;
			try
			{
				$touchedId = $this->touch($snapshot);
			}
			catch (\Throwable $touchException)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($touchException);
			}

			return $this->outcome(
				self::OUTCOME_FAILED,
				self::revisionOf($snapshot),
				$touchedId,
				AvatarResourceService::ERROR_SAVE_FAILED,
			);
		}
	}

	/** Runs within the import slot of the mailbox: the portrait is asked for only here. */
	private function reconcile(
		int $mailboxId,
		array $snapshot,
		string $account,
		?ProviderRequestDeadline $deadline,
	): Result
	{
		$fetched = $this->resources->fetchProviderPortrait($mailboxId, $account, $deadline);
		if (!$fetched->isSuccess())
		{
			if (ProviderAvatarLocator::isConfirmedEmpty($fetched))
			{
				return $this->apply($mailboxId, $snapshot, $account, null);
			}

			return $this->outcome(
				self::OUTCOME_FAILED,
				self::revisionOf($snapshot),
				$this->touch($snapshot),
				...$fetched->getErrors(),
			);
		}

		$portrait = $fetched->getData();
		if (hash_equals((string)($snapshot['resource']['SOURCE_DIGEST'] ?? ''), (string)$portrait['digest']))
		{
			return $this->outcome(
				self::OUTCOME_UNCHANGED,
				self::revisionOf($snapshot),
				$this->touch($snapshot, (string)$portrait['url']),
			);
		}

		return $this->apply($mailboxId, $snapshot, $account, $portrait);
	}

	/**
	 * The resource of a new portrait is made before the transaction, so the provider is never waited for under
	 * the lock of the mailbox. The result is applied only to the mailbox as it was read: the same revision, the
	 * same resource and the same account; whatever changed it meanwhile wins, and the late result is discarded.
	 *
	 * @param array{file: array, account: string, url: string, digest: string}|null $portrait null for the removal
	 */
	private function apply(int $mailboxId, array $snapshot, string $account, ?array $portrait): Result
	{
		$revision = self::revisionOf($snapshot);
		$previousId = (int)$snapshot['resource']['ID'];
		$resourceId = null;
		if ($portrait !== null)
		{
			$created = $this->resources->createProviderResource($mailboxId, $portrait);
			if (!$created->isSuccess())
			{
				return $this->outcome(
					self::OUTCOME_FAILED,
					$revision,
					$this->touch($snapshot),
					...$created->getErrors(),
				);
			}
			$resourceId = (int)$created->getData()['resourceId'];
		}

		$change = AvatarChange::fromArray($portrait !== null
			? [
				'operation' => AvatarChange::OPERATION_PROVIDER,
				'expectedRevision' => $revision,
				'expectedAccount' => $account,
			]
			: ['operation' => AvatarChange::OPERATION_DELETE, 'expectedRevision' => $revision]
		)->getData()['change'];
		$superseded = false;
		$committed = false;
		try
		{
			$result = $this->coordinator->execute(
				$mailboxId,
				function (array $state, array &$afterCommit) use (
					&$superseded,
					$mailboxId,
					$revision,
					$previousId,
					$account,
					$change,
					$resourceId,
				): Result {
					$mailbox = $state['mailbox'];
					$meta = SettingsWriteCoordinator::decodeStoredField(
						MailboxTable::class,
						'PASSWORD',
						$mailbox['PASSWORD'] ?? null,
					);
					if (
						(int)$mailbox['AVATAR_REVISION'] !== $revision
						|| (int)$mailbox['AVATAR_RESOURCE_ID'] !== $previousId
						|| self::connectionAccount($meta) !== $account
					)
					{
						$superseded = true;

						return $this->outcome(
							self::OUTCOME_SUPERSEDED,
							$revision,
							0,
							AvatarService::ERROR_VERSION_CONFLICT,
						);
					}

					$applied = $this->resources->applyWithinTransaction($mailbox, $change, $resourceId);
					if (!$applied->isSuccess())
					{
						return $applied;
					}
					$afterCommit[] = static function () use ($mailboxId): void {
						MailboxTable::cleanRuntimeFullRowCachesByMailboxId($mailboxId);
						MailboxTable::getEntity()->cleanCache();
					};
					$releasedId = (int)$applied->getData()['previousResourceId'];
					if ($releasedId > 0)
					{
						$afterCommit[] = fn() => $this->resources->cleanup($releasedId);
					}

					return $applied;
				},
			);
			// Within a transaction of the caller the rollback of a nested one is reported as a failure of the
			// write, so the late result is recognised by the check itself and not by the code that comes back.
			if ($superseded)
			{
				return $this->outcome(self::OUTCOME_SUPERSEDED, $revision, 0, AvatarService::ERROR_VERSION_CONFLICT);
			}
			if (!$result->isSuccess())
			{
				return $this->outcome(
					self::OUTCOME_FAILED,
					$revision,
					$this->touch($snapshot),
					...$result->getErrors(),
				);
			}
			$committed = true;

			return $this->outcome(
				$portrait !== null ? self::OUTCOME_UPDATED : self::OUTCOME_REMOVED,
				(int)$result->getData()['revision'],
				$previousId,
			);
		}
		finally
		{
			if (!$committed && $resourceId !== null)
			{
				$this->discard($resourceId);
			}
		}
	}

	private function discard(int $resourceId): void
	{
		try
		{
			$this->resources->cleanup($resourceId, discardPending: true);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	/** A skip moves the check time as well: the mailbox comes back to the check in the next period only. */
	private function skip(array $snapshot, string $code): Result
	{
		return $this->outcome(self::OUTCOME_SKIPPED, self::revisionOf($snapshot), $this->touch($snapshot), $code);
	}

	/** @return int the provider resource marked checked, 0 for none */
	private function touch(?array $snapshot, ?string $url = null): int
	{
		$resource = is_array($snapshot) ? ($snapshot['resource'] ?? null) : null;
		if (!self::isProviderResource($resource))
		{
			return 0;
		}
		$this->resources->touchProviderCheck((int)$resource['ID'], $url);

		return (int)$resource['ID'];
	}

	private function outcome(string $outcome, int $revision, int $resourceId, Error|string ...$errors): Result
	{
		$result = (new Result())->setData([
			'outcome' => $outcome,
			'revision' => $revision,
			'resourceId' => $resourceId,
		]);
		foreach ($errors as $error)
		{
			$result->addError($error instanceof Error ? $error : new Error($error, $error));
		}

		return $result;
	}

	private static function revisionOf(?array $snapshot): int
	{
		return (int)($snapshot['mailbox']['AVATAR_REVISION'] ?? 0);
	}

	private static function isProviderResource(mixed $resource): bool
	{
		return is_array($resource) && ($resource['SOURCE'] ?? null) === MailboxAvatarResourceTable::SOURCE_PROVIDER;
	}

	private static function connectionAccount(mixed $meta): ?string
	{
		$connection = is_string($meta) ? OAuth::parseMeta($meta) : null;

		return is_array($connection) ? (string)($connection['key'] ?? '') : null;
	}

	/** @return array{mailbox: array, resource: ?array}|null */
	private static function findSnapshot(int $mailboxId): ?array
	{
		$mailbox = MailboxTable::query()
			->setSelect(['ID', 'ACTIVE', 'SERVER_TYPE', 'PASSWORD', 'AVATAR_RESOURCE_ID', 'AVATAR_REVISION'])
			->where('ID', $mailboxId)
			->fetch()
		;
		if (!is_array($mailbox))
		{
			return null;
		}

		$resourceId = (int)$mailbox['AVATAR_RESOURCE_ID'];
		$resource = $resourceId > 0
			? MailboxAvatarResourceTable::query()
				->setSelect(['ID', 'STATE', 'SOURCE', 'SOURCE_ACCOUNT', 'SOURCE_DIGEST'])
				->where('ID', $resourceId)
				->where('MAILBOX_ID', $mailboxId)
				->fetch()
			: false
		;

		return ['mailbox' => $mailbox, 'resource' => is_array($resource) ? $resource : null];
	}
}
