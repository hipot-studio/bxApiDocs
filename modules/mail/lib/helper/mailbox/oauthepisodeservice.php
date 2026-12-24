<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Mail\Public\Features\OAuthRecoveryNotificationsFeature;
use Bitrix\Main;

class OAuthEpisodeService
{
	private OAuthEpisodeStore $store;
	private OAuthFailureClassifier $classifier;
	private OAuthRecoveryAnalytics $analytics;
	private \Closure $enabled;

	public function __construct(
		?OAuthEpisodeStore $store = null,
		?callable $enabled = null,
		?OAuthFailureClassifier $classifier = null,
		?OAuthRecoveryAnalytics $analytics = null,
	)
	{
		$this->store = $store ?? new OAuthEpisodeStore();
		$this->classifier = $classifier ?? new OAuthFailureClassifier();
		$this->analytics = $analytics ?? new OAuthRecoveryAnalytics();
		$this->enabled = \Closure::fromCallable($enabled ?? static fn(): bool =>
			Main\Config\Feature::isEnabled(OAuthRecoveryNotificationsFeature::class));
	}

	public function beginAttempt(int $mailboxId, int $heldSyncLock, int $now): Main\Result
	{
		if (!(($this->enabled)()))
		{
			return $this->result(['token' => null]);
		}

		return $this->execute(function () use ($mailboxId, $heldSyncLock): Main\Result {
			$mailbox = $this->store->lockMailboxWithinTransaction($mailboxId);
			if (!$mailbox || $heldSyncLock <= 0 || (int)$mailbox['SYNC_LOCK'] !== $heldSyncLock)
			{
				return $this->conflict();
			}
			$state = $this->store->read($mailboxId);
			$state['attemptSequence']++;
			$state['revision']++;
			$state['recoveryPending'] = false;
			$this->store->saveWithinTransaction($mailboxId, $state);

			return $this->result(['token' => [
				'attemptSequence' => $state['attemptSequence'],
				'credentialEpoch' => $state['credentialEpoch'],
				'heldSyncLock' => $heldSyncLock,
			]]);
		});
	}

	public function finishAttempt(
		int $mailboxId,
		array $token,
		array $outcome,
		array $syncPatch,
		?int $releaseLock,
		int $now,
	): Main\Result
	{
		if (!(($this->enabled)()))
		{
			return $this->result(['applied' => false, 'episode' => null]);
		}

		$analyticsEvent = null;

		return $this->execute(function () use (
			$mailboxId, $token, $outcome, $syncPatch, $releaseLock, $now, &$analyticsEvent,
		) {
			$mailbox = $this->store->lockMailboxWithinTransaction($mailboxId);
			$state = $this->store->read($mailboxId);
			if (!$mailbox || !isset($token['heldSyncLock'], $token['attemptSequence'], $token['credentialEpoch'])
				|| (int)$token['heldSyncLock'] <= 0
				|| (int)$mailbox['SYNC_LOCK'] !== $token['heldSyncLock']
				|| $state['attemptSequence'] !== $token['attemptSequence']
				|| $state['credentialEpoch'] !== $token['credentialEpoch'])
			{
				return $this->result(['applied' => false, 'episode' => null]);
			}
			$status = $outcome['status'] ?? null;
			if (!in_array($status, ['failure', 'completeSuccess', 'incomplete', 'refused'], true))
			{
				return $this->conflict();
			}
			if ($status === 'failure')
			{
				if ($state['episodeKey'] === null)
				{
					$state['episodeKey'] = bin2hex(random_bytes(16));
					$state['firstFailureAt'] = $now;
					$state['deadlineAt'] = $now + 86400;
				}
				$failure = $outcome['failure'] ?? null;
				$decision = $failure instanceof OAuthFailureContext
					? $this->classifier->classify($failure)
					: ['category' => 'unknown', 'reasonCode' => 'unclassified'];
				$state = array_replace($state, $decision);
				$state['recovering'] = false;
			}
			elseif ($status === 'completeSuccess')
			{
				if ($state['episodeKey'] !== null)
				{
					$meta = \Bitrix\Mail\Helper\OAuth::parseMeta((string)$mailbox['PASSWORD']);
					$analyticsEvent = [
						'episodeKey' => $state['episodeKey'],
						'category' => $this->effectiveState($state, $now)['category'],
						'provider' => $meta['service'] ?? 'unknown',
						'role' => 'owner',
						'action' => 'none',
						'event' => 'success',
					];
					$this->store->deleteReceiptsWithinTransaction($mailboxId, $state['episodeKey']);
				}
				foreach (['episodeKey', 'category', 'reasonCode', 'firstFailureAt', 'deadlineAt'] as $key)
				{
					$state[$key] = null;
				}
				$state['recoveryPending'] = false;
				$state['recovering'] = false;
				$state['lastSuccessAt'] = $now;
			}
			// Consuming the sequence fences a duplicate completion even if the lease is retained.
			$state['attemptSequence']++;
			$state['revision']++;
			$this->store->saveWithinTransaction($mailboxId, $state);
			$fields = [];
			$patch = array_intersect_key($syncPatch, array_flip(['sync_errors', 'next_sync']));
			if ($patch)
			{
				$fields['OPTIONS'] = array_replace((array)$mailbox['OPTIONS'], $patch);
			}
			if ($releaseLock !== null)
			{
				$fields['SYNC_LOCK'] = $releaseLock;
			}
			$this->store->saveMailboxWithinTransaction($mailboxId, $fields);

			return $this->result(['applied' => true, 'episode' => $this->effectiveState($state, $now)]);
		}, function () use (&$analyticsEvent): void {
			if ($analyticsEvent !== null)
			{
				$this->analytics->send('success:' . $analyticsEvent['episodeKey'], $analyticsEvent);
			}
		});
	}

	public function markRecoveringWithinTransaction(
		int $mailboxId,
		string $episodeKey,
		int $expectedCredentialEpoch,
		int $now,
	): Main\Result
	{
		if (!(($this->enabled)()))
		{
			return $this->result(['changed' => false, 'duplicate' => false]);
		}
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (!$this->store->lockMailboxWithinTransaction($mailboxId))
			{
				return $this->conflict();
			}
			$state = $this->store->read($mailboxId);
			if ($state['episodeKey'] !== $episodeKey || $episodeKey === '')
			{
				return $this->conflict();
			}
			if ($state['recovering'] && $state['credentialEpoch'] === $expectedCredentialEpoch + 1)
			{
				return $this->result(['changed' => false, 'duplicate' => true]);
			}
			if ($state['credentialEpoch'] !== $expectedCredentialEpoch || $state['category'] !== 'reconnect')
			{
				return $this->conflict();
			}
			$state['credentialEpoch']++;
			$state['revision']++;
			$state['recoveryPending'] = true;
			$state['recovering'] = true;
			$this->store->saveWithinTransaction($mailboxId, $state);

			return $this->result(['changed' => true, 'duplicate' => false]);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function advanceCredentialEpochWithinTransaction(int $mailboxId): void
	{
		if (!(($this->enabled)()))
		{
			return;
		}
		if (!$this->store->lockMailboxWithinTransaction($mailboxId))
		{
			throw new \RuntimeException('OAuth mailbox no longer exists.');
		}
		$state = $this->store->read($mailboxId);
		$state['credentialEpoch']++;
		$state['revision']++;
		$this->store->saveWithinTransaction($mailboxId, $state);
	}

	public function effectiveState(array $state, int $now): array
	{
		if ($state['category'] === 'temporary' && $state['deadlineAt'] !== null && $now >= $state['deadlineAt'])
		{
			$state['category'] = 'unknown';
			$state['reasonCode'] = 'prolonged_failure';
		}

		return $state;
	}

	private function execute(callable $operation, ?callable $afterCommit = null): Main\Result
	{
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Main\Application::getConnection();
			$ownsRootTransaction = OAuthTransactionState::isActive($connection) === false;
			$connection->startTransaction();
			try
			{
				$result = $operation();
				$connection->commitTransaction();
				if ($ownsRootTransaction && $result->isSuccess() && $afterCommit !== null)
				{
					$afterCommit();
				}

				return $result;
			}
			catch (\Throwable $exception)
			{
				try
				{
					$connection->rollbackTransaction();
				}
				catch (Main\DB\TransactionException $rollbackException)
				{
					if ($rollbackException->getMessage() !== 'Nested rollbacks are unsupported.')
					{
						throw $rollbackException;
					}
				}

				return (new Main\Result())->addError(new Main\Error('OAuth episode persistence failed.', 'OAUTH_EPISODE_WRITE'));
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function result(array $data): Main\Result
	{
		return (new Main\Result())->setData($data);
	}

	private function conflict(): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error('OAuth episode changed.', 'OAUTH_RECOVERY_CONFLICT'));
	}
}
