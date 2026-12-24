<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Mail\Access\MailAccessController;
use Bitrix\Mail\Access\MailActionDictionary;
use Bitrix\Mail\Access\MailboxAccessController;
use Bitrix\Mail\Access\Model\MailboxModel;
use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\OAuth;
use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Public\Features\OAuthRecoveryNotificationsFeature;
use Bitrix\Main;
use Bitrix\Main\Web\Json;

class OAuthNotificationProvider
{
	private const BATCH_SIZE = 256;
	private \Closure $enabled;
	private OAuthNotificationSnapshot $snapshots;

	public function __construct(?callable $enabled = null, ?OAuthNotificationSnapshot $snapshots = null)
	{
		$this->enabled = \Closure::fromCallable($enabled ?? static fn(): bool =>
			Main\Config\Feature::isEnabled(OAuthRecoveryNotificationsFeature::class));
		$this->snapshots = $snapshots ?? new OAuthNotificationSnapshot();
	}

	public function getDecision(
		int $userId,
		string $sessionScope,
		int $now,
		?int $selectedMailboxId = null,
	): array
	{
		$result = [
			'enabled' => false,
			'version' => '',
			'serverNow' => $now,
			'nextDeadlineAt' => null,
			'groups' => [],
		];
		if (!($this->enabled)() || $userId <= 0)
		{
			return $result;
		}
		$result['enabled'] = true;
		$result['selectedRecovery'] = null;
		$groups = [];
		$digest = hash_init('sha256');
		$ownerTotal = 0;
		$selectedProjection = null;
		$canManage = $this->canManageMailboxGrid($userId);
		foreach ($this->eligible($userId, $sessionScope, $now) as $projection)
		{
			$baseGroup = $this->group($projection);
			$key = $this->wireGroupKey(array_replace($baseGroup, ['allowedAction' => 'manage']));
			$ownerTotal += (int)($projection['role'] === 'owner');
			if ($projection['role'] === 'owner'
				&& $projection['item']['mailboxId'] === $selectedMailboxId
				&& $projection['category'] === 'reconnect'
				&& $projection['item']['allowedAction'] === 'reconnect'
				&& $projection['item']['recoveryContext'] !== null)
			{
				$selectedProjection = $projection;
			}
			if (!isset($groups[$key]))
			{
				$groups[$key] = $baseGroup + ['members' => [], 'items' => [], 'count' => 0];
			}
			$group = &$groups[$key];
			if ($group['presentation'] !== $baseGroup['presentation'])
			{
				$group['presentation'] = 'unknown';
			}
			$group['count']++;
			$group['members'][] = [
				'mailboxId' => $projection['item']['mailboxId'], 'episodeKey' => $projection['item']['episodeKey'],
			];
			if ($projection['role'] === 'owner' && $ownerTotal === 1)
			{
				$group['items'][] = $projection['item'];
			}
			unset($group);
			hash_update($digest, $this->versionRow($projection));
			$deadline = $projection['deadlineAt'];
			if ($deadline !== null && $deadline > $now)
			{
				$result['nextDeadlineAt'] = min($result['nextDeadlineAt'] ?? $deadline, $deadline);
			}
		}
		if ($ownerTotal === 1)
		{
			foreach ($groups as &$group)
			{
				if ($group['role'] === 'owner')
				{
					$group['items'][0]['label'] ??= $this->mailboxLabel($group['items'][0]['mailboxId']);
					hash_update($digest, $group['items'][0]['label']);
				}
			}
			unset($group);
		}
		hash_update($digest, Json::encode([$ownerTotal, $canManage, $selectedMailboxId]));
		$result['version'] = hash_final($digest);
		$current = $this->snapshots->current($userId, $sessionScope, $now);
		$reuse = $current !== null && $current['version'] === $result['version'];
		$references = [];
		foreach ($groups as $group)
		{
			if ($ownerTotal > 1)
			{
				$group['allowedAction'] = $canManage
					? 'manage'
					: ($group['role'] === 'owner' && $group['allowedAction'] === 'help' ? 'help' : 'none');
				$group['items'] = [];
			}
			elseif ($group['role'] === 'admin')
			{
				$group['allowedAction'] = $canManage ? 'manage' : 'none';
			}
			$group['groupKey'] = $this->wireGroupKey($group);
			$reference = $reuse ? ($current['groups'][$group['groupKey']] ?? null) : null;
			if ($reference !== null)
			{
				try
				{
					$payload = $this->snapshots->validate($userId, $sessionScope, $reference['token']);
					if ($payload['groupKey'] !== $group['groupKey'] || $this->snapshots->load($payload, $now) === null)
					{
						$reference = null;
					}
				}
				catch (\UnexpectedValueException)
				{
					$reference = null;
				}
			}
			$reference ??= $this->snapshots->create(
				$userId, $sessionScope, $group['groupKey'], $group['members'], $now,
			);
			if ($reference === null)
			{
				continue;
			}
			$references[$group['groupKey']] = [
				'token' => $reference['token'],
				'expiresAt' => $reference['expiresAt'],
				'selectedMailboxId' => !$canManage && $ownerTotal > 1
					&& $selectedProjection !== null
					&& $this->wireGroupKey(array_replace($this->group($selectedProjection), ['allowedAction' => 'none']))
						=== $group['groupKey']
					? $selectedProjection['item']['mailboxId']
					: null,
			];
			$group['snapshotToken'] = $reference['token'];
			$group['nextCursor'] = null;
			unset($group['members']);
			unset($group['reasonCode']);
			$result['groups'][] = $group;
		}
		if (!$canManage && $ownerTotal > 1 && $selectedProjection !== null)
		{
			$selectedGroup = $this->group($selectedProjection);
			$selectedGroup['allowedAction'] = 'none';
			$result['selectedRecovery'] = [
				'groupKey' => $this->wireGroupKey($selectedGroup),
				'target' => $selectedProjection['item'],
			];
		}
		if ($references !== [])
		{
			$this->snapshots->saveCurrent($userId, $sessionScope, [
				'version' => $result['version'], 'groups' => $references,
				'expiresAt' => min(array_column($references, 'expiresAt')),
			], $now);
		}

		return $result;
	}

	public function getSnapshot(
		int $userId, string $sessionScope, string $snapshotToken, ?int $afterId, int $now,
	): array
	{
		if (($this->enabled)())
		{
			$this->snapshots->validate($userId, $sessionScope, $snapshotToken);
		}

		return [
			'items' => [], 'count' => 0, 'nextCursor' => null,
			'refreshRequired' => true, 'actionUnavailable' => true,
		];
	}

	public function getSnapshotMembership(
		int $userId, string $sessionScope, string $snapshotToken, int $now,
	): ?array
	{
		if (!($this->enabled)())
		{
			return null;
		}
		$payload = $this->snapshots->validate($userId, $sessionScope, $snapshotToken);

		return $this->snapshots->load($payload, $now);
	}

	public function getSnapshotProjections(
		int $userId,
		string $sessionScope,
		string $snapshotToken,
		int $now,
		?int $selectedMailboxId = null,
	): ?array
	{
		if (!($this->enabled)())
		{
			return null;
		}
		$payload = $this->snapshots->validate($userId, $sessionScope, $snapshotToken);
		$members = $this->snapshots->load($payload, $now);
		if ($members === null)
		{
			return null;
		}
		$projections = [];
		$current = $this->snapshots->current($userId, $sessionScope, $now);
		$reference = $current['groups'][$payload['groupKey']] ?? null;
		$selectedAuthorized = $selectedMailboxId !== null
			&& ($reference['token'] ?? null) === $snapshotToken
			&& ($reference['selectedMailboxId'] ?? null) === $selectedMailboxId;
		$ownerTotal = 0;
		foreach ($this->eligible($userId, $sessionScope, $now) as $projection)
		{
			$ownerTotal += (int)($projection['role'] === 'owner');
			$item = $projection['item'];
			if (($members[$item['mailboxId']] ?? null) === $item['episodeKey'])
			{
				$projections[] = $projection;
			}
		}
		$validated = [];
		$canManage = $this->canManageMailboxGrid($userId);
		foreach ($projections as $projection)
		{
			$group = $this->group($projection);
			if ($ownerTotal > 1)
			{
				$group['allowedAction'] = $canManage
					? 'manage'
					: ($group['role'] === 'owner' && $group['allowedAction'] === 'help' ? 'help' : 'none');
			}
			elseif ($group['role'] === 'admin')
			{
				$group['allowedAction'] = $canManage ? 'manage' : 'none';
			}
			if ($this->wireGroupKey($group) === $payload['groupKey'])
			{
				$projection['allowedAction'] = $selectedAuthorized && !$canManage && $ownerTotal > 1
					&& $projection['role'] === 'owner'
					&& $projection['item']['mailboxId'] === $selectedMailboxId
					&& $projection['item']['allowedAction'] === 'reconnect'
					? 'reconnect'
					: $group['allowedAction'];
				$validated[] = $projection;
			}
		}

		if ($validated === [])
		{
			return null;
		}
		if ($selectedMailboxId !== null && !array_filter(
			$validated,
			static fn(array $projection): bool =>
				$projection['item']['mailboxId'] === $selectedMailboxId
				&& $projection['allowedAction'] === 'reconnect',
		))
		{
			return null;
		}

		return $validated;
	}

	public function getSettings(int $userId, string $sessionScope, int $mailboxId, int $now): ?array
	{
		if (!($this->enabled)() || $userId <= 0 || $mailboxId <= 0)
		{
			return null;
		}
		foreach ($this->eligible($userId, $sessionScope, $now, [$mailboxId]) as $projection)
		{
			$group = $this->group($projection);

			return $projection['item'] + [
				'label' => $this->mailboxLabel($mailboxId),
				'category' => $group['category'], 'reasonCode' => $group['reasonCode'],
				'helpVariant' => $group['helpVariant'], 'role' => $group['role'],
				'groupKey' => $this->wireGroupKey($group),
			];
		}

		return null;
	}

	public static function sessionScope(): string
	{
		return hash('sha256', (string)Main\Application::getInstance()->getSession()->getId());
	}

	/** Only scalar display data and immutable membership leave each bounded database batch. */
	protected function eligible(int $userId, string $sessionScope, int $now, ?array $ids = null): iterable
	{
		$pool = Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$mailAccess = new MailAccessController($userId);
			$admin = $mailAccess->getUser()->isAdmin() || (new \CUser())->CanDoOperation('bitrix24_config', $userId);
			$foreign = $admin && $mailAccess->check(MailActionDictionary::ACTION_MAILBOX_LIST_VIEW);
			$controller = new MailboxAccessController($userId);
			foreach ($this->mailboxBatches($userId, $foreign, $ids) as $rows)
			{
				$roles = $this->allowedRoles($userId, $foreign, $rows, $controller);
				if ($roles === [])
				{
					continue;
				}
				$states = $this->states(array_keys($roles));
				$contextIds = [];
				foreach ($rows as $row)
				{
					$id = (int)$row['ID'];
					if (!isset($roles[$id]))
					{
						continue;
					}
					$state = $states[$id] ?? [];
					if (empty($state['OAUTH_EPISODE']) && ($state['PROBLEM_STATUS'] ?? null) === 'Y')
					{
						$state = $this->materializeLegacy($userId, $foreign, $id, $now, $controller);
						$states[$id] = $state;
					}
					if ($roles[$id] === 'owner' && ($state['OAUTH_CATEGORY'] ?? null) === 'reconnect'
						&& ($state['OAUTH_RECOVERING'] ?? null) !== 'Y')
					{
						$contextIds[] = $id;
					}
				}
				$identities = $this->credentialIdentities($contextIds);
				foreach ($rows as $row)
				{
					$id = (int)$row['ID'];
					if (!isset($roles[$id]) || empty($states[$id]['OAUTH_EPISODE']))
					{
						continue;
					}
					$projection = $this->project($row, $states[$id], $roles[$id], $now);
					if ($projection['item']['allowedAction'] === 'reconnect' && isset($identities[$id]))
					{
						$projection['item']['recoveryContext'] = $this->recoveryContext(
							$userId, $sessionScope, $projection['item'], $states[$id], $identities[$id], $now,
						);
					}
					yield $projection;
				}
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function mailboxBatches(int $userId, bool $foreign, ?array $ids): iterable
	{
		if ($ids !== null)
		{
			sort($ids, SORT_NUMERIC);
			foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk)
			{
				if ($chunk !== [])
				{
					yield $this->mailboxQuery($userId, $foreign)->whereIn('ID', $chunk)->fetchAll();
				}
			}

			return;
		}
		$after = 0;
		do
		{
			$rows = $this->mailboxQuery($userId, $foreign)->where('ID', '>', $after)
				->setLimit(self::BATCH_SIZE)->fetchAll();
			if ($rows !== [])
			{
				$after = (int)$rows[count($rows) - 1]['ID'];
				yield $rows;
			}
		}
		while (count($rows) === self::BATCH_SIZE);
	}

	private function mailboxQuery(int $userId, bool $foreign): Main\ORM\Query\Query
	{
		$query = MailboxTable::query()->setSelect(['ID', 'USER_ID'])
			->where('ACTIVE', 'Y')->where('SERVER_TYPE', 'imap')->setOrder(['ID' => 'ASC']);
		if (!$foreign)
		{
			$query->where('USER_ID', $userId);
		}

		return $query;
	}

	private function allowedRoles(int $userId, bool $foreign, array $rows, MailboxAccessController $controller): array
	{
		if ($rows === [])
		{
			return [];
		}
		$models = MailboxModel::createFromIds(array_column($rows, 'ID'));
		$resolver = new MailboxGridAudienceResolver($userId);
		$owners = array_values(array_unique(array_map('intval', array_column($rows, 'USER_ID'))));
		$visible = $foreign ? array_fill_keys($resolver->getVisibleOwnerIds($owners), true) : [];
		$editable = $foreign ? array_fill_keys($resolver->getEditableOwnerIds($owners), true) : [];

		return $controller->withMailboxBatch($models, function () use (
			$userId, $foreign, $rows, $models, $visible, $editable, $controller,
		): array {
			$roles = [];
			foreach ($rows as $row)
			{
				$id = (int)$row['ID'];
				$owner = (int)$row['USER_ID'];
				if (!isset($models[$id])
					|| !$controller->check(MailActionDictionary::ACTION_MAILBOX_LIST_ITEM_VIEW, $models[$id])
					|| !$controller->check(MailActionDictionary::ACTION_MAILBOX_LIST_ITEM_EDIT, $models[$id]))
				{
					continue;
				}
				if ($owner === $userId)
				{
					$roles[$id] = 'owner';
				}
				elseif ($foreign && isset($visible[$owner], $editable[$owner]))
				{
					$roles[$id] = 'admin';
				}
			}

			return $roles;
		});
	}

	private function states(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$properties = [
			'OAUTH_EPISODE', 'OAUTH_REVISION', 'OAUTH_CATEGORY', 'OAUTH_REASON', 'OAUTH_DEADLINE',
			'OAUTH_CREDENTIAL_EPOCH', 'OAUTH_RECOVERING', 'PROBLEM_STATUS',
		];
		$rows = MailEntityOptionsTable::query()->setSelect(['MAILBOX_ID', 'ENTITY_ID', 'PROPERTY_NAME', 'VALUE'])
			->where('ENTITY_TYPE', 'MAILBOX')->whereIn('MAILBOX_ID', $ids)->whereIn('PROPERTY_NAME', $properties)->exec();
		$states = [];
		while ($row = $rows->fetch())
		{
			if ((string)$row['MAILBOX_ID'] === $row['ENTITY_ID'])
			{
				$states[(int)$row['MAILBOX_ID']][$row['PROPERTY_NAME']] = $row['VALUE'];
			}
		}

		return $states;
	}

	private function materializeLegacy(
		int $userId, bool $foreign, int $id, int $now, MailboxAccessController $controller,
	): array
	{
		$connection = Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			$row = $connection->query('SELECT ID, USER_ID, ACTIVE FROM b_mail_mailbox WHERE ID = '
				. $id . ' FOR UPDATE')->fetch();
			$states = $this->states([$id]);
			$state = $states[$id] ?? [];
			if (!$row || $row['ACTIVE'] !== 'Y'
				|| $this->allowedRoles($userId, $foreign, [$row], $controller) === [])
			{
				$connection->commitTransaction();

				return [];
			}
			if (empty($state['OAUTH_EPISODE']) && ($state['PROBLEM_STATUS'] ?? null) === 'Y')
			{
				$credentials = MailboxTable::query()->setSelect(['PASSWORD'])->where('ID', $id)->fetch();
				if (OAuth::parseMeta((string)($credentials['PASSWORD'] ?? '')) !== null)
				{
					$store = new OAuthEpisodeStore();
					$episode = $store->read($id);
					$episode['episodeKey'] = bin2hex(Main\Security\Random::getBytes(16));
					$episode['revision']++;
					$episode['category'] = 'unknown';
					$episode['reasonCode'] = 'legacy';
					$episode['firstFailureAt'] = $now;
					$episode['deadlineAt'] = $now + 86400;
					$store->saveWithinTransaction($id, $episode);
					$state = $this->states([$id])[$id] ?? [];
				}
				unset($credentials);
			}
			$connection->commitTransaction();

			return $state;
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Throwable)
			{
			}
			throw $exception;
		}
	}

	private function credentialIdentities(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$rows = MailboxTable::query()->setSelect(['ID', 'PASSWORD'])->whereIn('ID', $ids)->exec();
		$identities = [];
		while ($row = $rows->fetch())
		{
			$meta = OAuth::parseMeta((string)$row['PASSWORD']);
			if ($meta !== null)
			{
				$identities[(int)$row['ID']] = hash('sha256', $meta['service'] . ':' . $meta['key']);
			}
		}

		return $identities;
	}

	private function project(array $row, array $state, string $role, int $now): array
	{
		$category = $state['OAUTH_CATEGORY'] ?? 'unknown';
		$reason = $state['OAUTH_REASON'] ?? 'unclassified';
		$deadline = isset($state['OAUTH_DEADLINE']) ? (int)$state['OAUTH_DEADLINE'] : null;
		if (!in_array($category, ['temporary', 'reconnect', 'restriction', 'unknown'], true))
		{
			$category = 'unknown';
			$reason = 'unclassified';
		}
		if ($category === 'temporary' && $deadline !== null && $now >= $deadline)
		{
			$category = 'unknown';
			$reason = 'prolonged_failure';
		}
		$recovering = ($state['OAUTH_RECOVERING'] ?? null) === 'Y';
		$action = $role === 'admin' ? 'none' : match ($category) {
			'reconnect' => 'reconnect', 'restriction', 'unknown' => 'help', default => 'none',
		};
		if ($recovering)
		{
			$action = 'none';
		}
		$help = match ($category) {
			'restriction' => in_array($reason, ['admin_consent', 'app_blocked'], true) ? 'admin' : 'provider',
			'unknown' => 'generic', default => 'none',
		};

		return [
			'category' => $category, 'reasonCode' => $reason, 'role' => $role, 'helpVariant' => $help,
			'deadlineAt' => $category === 'temporary' ? $deadline : null,
			'item' => [
				'mailboxId' => (int)$row['ID'], 'episodeKey' => $state['OAUTH_EPISODE'],
				'revision' => (int)($state['OAUTH_REVISION'] ?? 0),
				'recovering' => $recovering,
				'allowedAction' => $action, 'recoveryContext' => null,
			],
		];
	}

	private function recoveryContext(
		int $userId, string $sessionScope, array $item, array $state, string $identity, int $now,
	): string
	{
		return $this->snapshots->signRecoveryContext(
			$userId, $sessionScope, $item['mailboxId'], $item['episodeKey'],
			(int)($state['OAUTH_CREDENTIAL_EPOCH'] ?? 0), $identity, $now,
		);
	}

	private function mailboxLabel(int $mailboxId): string
	{
		$row = MailboxTable::query()->setSelect(['NAME', 'EMAIL'])->where('ID', $mailboxId)->fetch();

		return (string)(($row['NAME'] ?? '') ?: ($row['EMAIL'] ?? ''));
	}

	private function group(array $projection): array
	{
		return [
			'category' => $projection['category'], 'reasonCode' => $projection['reasonCode'],
			'presentation' => $projection['item']['recovering']
				? 'recovering'
				: $this->presentation($projection['category'], $projection['reasonCode']),
			'role' => $projection['role'], 'helpVariant' => $projection['helpVariant'],
			'allowedAction' => $projection['role'] === 'admin' ? 'manage' : $projection['item']['allowedAction'],
		];
	}

	private function canManageMailboxGrid(int $userId): bool
	{
		return Feature::isMailboxGridAvailable()
			&& MailAccessController::can($userId, MailActionDictionary::ACTION_MAILBOX_LIST_VIEW);
	}

	private function presentation(string $category, string $reasonCode): string
	{
		return match ($reasonCode) {
			'admin_consent' => 'admin_consent',
			'app_blocked' => 'app_blocked',
			'provider_settings' => 'provider_settings',
			default => match ($category) {
				'reconnect' => 'reconnect',
				'temporary' => 'temporary',
				'unknown' => 'unknown',
				default => 'unknown',
			},
		};
	}

	private function wireGroupKey(array $group): string
	{
		return hash('sha256', Json::encode([
			$group['category'], $group['reasonCode'], $group['role'], $group['helpVariant'], $group['allowedAction'],
		]));
	}

	private function versionRow(array $projection): string
	{
		$item = $projection['item'];
		unset($item['recoveryContext']);

		return Json::encode([$this->group($projection), $item]) . "\n";
	}
}
