<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Mail\Helper\OAuth;
use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Features\OAuthRecoveryNotificationsFeature;
use Bitrix\Main;

class OAuthNotificationService
{
	private OAuthNotificationProvider $provider;
	private OAuthRecoveryAnalytics $analytics;
	private \Closure $enabled;

	public function __construct(
		?OAuthNotificationProvider $provider = null,
		?callable $enabled = null,
		?OAuthRecoveryAnalytics $analytics = null,
	)
	{
		$this->provider = $provider ?? new OAuthNotificationProvider();
		$this->analytics = $analytics ?? new OAuthRecoveryAnalytics();
		$this->enabled = \Closure::fromCallable($enabled ?? static fn(): bool =>
			Main\Config\Feature::isEnabled(OAuthRecoveryNotificationsFeature::class));
	}

	public function claimImpression(int $userId, string $sessionScope, string $snapshotToken, int $now): array
	{
		return $this->claim($userId, $sessionScope, $snapshotToken, null, $now, 'impression');
	}

	public function recordClick(
		int $userId, string $sessionScope, string $snapshotToken, ?int $mailboxId, int $now,
	): Main\Result
	{
		$result = new Main\Result();
		try
		{
			$claim = $this->claim($userId, $sessionScope, $snapshotToken, $mailboxId, $now, 'click');
			$result->setData(['refreshRequired' => $claim['refreshRequired']]);
			if ($claim['refreshRequired'])
			{
				$result->addError(new Main\Error('OAuth snapshot must be refreshed.', 'OAUTH_SNAPSHOT_INVALID'));
			}
		}
		catch (\UnexpectedValueException)
		{
			$result->addError(new Main\Error('OAuth snapshot is invalid.', 'OAUTH_SNAPSHOT_INVALID'));
		}

		return $result;
	}

	private function claim(
		int $userId, string $sessionScope, string $snapshotToken, ?int $mailboxId, int $now, string $event,
	): array
	{
		$empty = ['shouldAnnounce' => false, 'claimedEpisodeKeys' => [], 'refreshRequired' => false];
		if (!($this->enabled)() || $userId <= 0)
		{
			return $empty;
		}
		$members = $this->provider->getSnapshotMembership($userId, $sessionScope, $snapshotToken, $now);
		if ($members === null)
		{
			return array_replace($empty, ['refreshRequired' => true]);
		}
		if ($mailboxId !== null && !isset($members[$mailboxId]))
		{
			return $empty;
		}
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Main\Application::getConnection();
			$transactionActive = OAuthTransactionState::isActive($connection);
			if ($transactionActive === null)
			{
				return $empty;
			}
			if ($transactionActive)
			{
				return array_replace($empty, ['refreshRequired' => true]);
			}
			$connection->startTransaction();
			try
			{
				$ids = array_keys($members);
				sort($ids, SORT_NUMERIC);
				foreach (array_chunk($ids, 256) as $chunk)
				{
					$connection->query('SELECT ID FROM b_mail_mailbox WHERE ID IN (' . implode(',', $chunk)
						. ') ORDER BY ID FOR UPDATE')->fetchAll();
				}
				$projections = $this->provider->getSnapshotProjections(
					$userId,
					$sessionScope,
					$snapshotToken,
					$now,
					$mailboxId,
				);
				$claims = $this->writeReceipts($userId, $projections ?? [], $event, $mailboxId);
				$connection->commitTransaction();
			}
			catch (\Throwable $exception)
			{
				$connection->rollbackTransaction();

				return array_replace($empty, ['refreshRequired' => true]);
			}
			foreach ($claims as $claim)
			{
				$this->analytics->send($claim['key'], $claim['data']);
			}

			return [
				'shouldAnnounce' => $event === 'impression' && $claims !== [],
				'claimedEpisodeKeys' => array_column(array_column($claims, 'data'), 'episodeKey'),
				'refreshRequired' => $projections === null,
			];
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function writeReceipts(
		int $userId, array $projections, string $event, ?int $mailboxId,
	): array
	{
		$claims = [];
		$providers = $this->providers(array_column(array_column($projections, 'item'), 'mailboxId'));
		foreach ($projections as $projection)
		{
			$item = $projection['item'];
			$id = $item['mailboxId'];
			$action = $projection['allowedAction']
				?? ($projection['role'] === 'admin' ? 'manage' : $item['allowedAction']);
			if ($action === 'manage' && $event === 'click' && $mailboxId !== null)
			{
				continue;
			}
			if (($mailboxId !== null && $mailboxId !== $id) || ($event === 'click' && $action === 'none'))
			{
				continue;
			}
			$primary = [
				'MAILBOX_ID' => $id,
				'ENTITY_TYPE' => 'USER',
				'ENTITY_ID' => substr(hash('sha256', $userId . ':' . $item['episodeKey']), 0, 32),
				'PROPERTY_NAME' => ($event === 'impression' ? 'OAUTH_SEEN_' : 'OAUTH_CLICK_')
					. strtoupper($projection['category']),
			];
			if (MailEntityOptionsTable::getByPrimary($primary, ['select' => ['VALUE']])->fetch())
			{
				continue;
			}
			$result = MailEntityOptionsTable::add($primary + [
				'VALUE' => $item['episodeKey'],
				'DATE_INSERT' => new Main\Type\DateTime(),
			]);
			if ($result === null || !$result->isSuccess())
			{
				throw new \RuntimeException('OAuth receipt persistence failed.');
			}
			$claims[] = [
				'key' => hash('sha256', $item['episodeKey'] . ':' . $event . ':' . $projection['category']
					. ':' . hash('sha256', (string)$userId)),
				'data' => [
					'episodeKey' => $item['episodeKey'],
					'category' => $projection['category'],
					'provider' => $providers[$id] ?? 'unknown',
					'role' => $projection['role'],
					'action' => $action,
					'event' => $event,
				],
			];
		}

		return $claims;
	}

	private function providers(array $ids): array
	{
		$providers = [];
		foreach (array_chunk($ids, 256) as $chunk)
		{
			$rows = MailboxTable::query()->setSelect(['ID', 'PASSWORD'])->whereIn('ID', $chunk)->exec();
			while ($row = $rows->fetch())
			{
				$meta = OAuth::parseMeta((string)$row['PASSWORD']);
				$providers[(int)$row['ID']] = $meta['service'] ?? 'unknown';
			}
		}

		return $providers;
	}
}
