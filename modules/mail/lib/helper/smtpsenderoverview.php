<?php

namespace Bitrix\Mail\Helper;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Mail\Sender\AdministrativeProvider;
use Bitrix\Main\Mail\Sender\AuthStateProvider;
use Bitrix\Main\UserTable;
use Bitrix\Mail\MailboxTable;

class SmtpSenderOverview
{
	public function __construct(private ?AdministrativeProvider $provider = null)
	{
		$this->provider ??= new AdministrativeProvider();
	}

	public function getList(array $params = []): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}
		$offset = max(0, (int)($params['offset'] ?? 0));
		$limit = max(1, min(100, (int)($params['limit'] ?? 50)));
		$attentionOnly = ($params['attentionOnly'] ?? false) === true;
		$search = SmtpSenderSearch::normalize(array_key_exists('search', $params) ? $params['search'] : '');
		$countOnly = ($params['countOnly'] ?? false) === true;
		$result = ['items' => [], 'total' => 0, 'attentionCount' => 0];
		$chunk = [];
		$lastId = 0;
		foreach ($this->provider->iterate(300) as $sender)
		{
			$id = (int)$sender['senderId'];
			if ($id <= $lastId)
			{
				continue;
			}
			$lastId = $id;
			$chunk[] = $sender;
			if (count($chunk) === 300)
			{
				$this->appendChunk($result, $chunk, $attentionOnly, $offset, $limit, $search, $countOnly);
				$chunk = [];
			}
		}
		if ($chunk !== [])
		{
			$this->appendChunk($result, $chunk, $attentionOnly, $offset, $limit, $search, $countOnly);
		}

		return $result;
	}

	private function appendChunk(
		array &$result,
		array $chunk,
		bool $attentionOnly,
		int $offset,
		int $limit,
		string $search,
		bool $countOnly,
	): void
	{
		$ownerIds = $mailboxIds = [];
		foreach ($chunk as $sender)
		{
			if ($sender['ownerId'] > 0)
			{
				$ownerIds[$sender['ownerId']] = $sender['ownerId'];
			}
			if ($sender['parentModuleId'] === 'mail' && $sender['parentId'] > 0)
			{
				$mailboxIds[$sender['parentId']] = $sender['parentId'];
			}
		}
		$owners = $this->loadOwners(array_values($ownerIds));
		$mailboxes = $this->loadMailboxes(array_values($mailboxIds));
		$visibleSenders = [];
		foreach ($chunk as $sender)
		{
			$linked = $sender['parentModuleId'] === 'mail' && $sender['parentId'] > 0;
			if ($linked && isset($mailboxes[$sender['parentId']]))
			{
				continue;
			}
			$visibleSenders[] = $sender;
		}
		$authStates = $this->loadAuthStates(array_column($visibleSenders, 'senderId'));
		$evaluator = new SmtpSenderAttentionEvaluator();
		foreach ($visibleSenders as $sender)
		{
			$owner = $owners[$sender['ownerId']] ?? null;
			$linked = $sender['parentModuleId'] === 'mail' && $sender['parentId'] > 0;
			$evaluation = $evaluator->evaluate(
				$sender,
				$owner,
				$linked ? ($mailboxes[$sender['parentId']] ?? null) : null,
				$authStates[$sender['senderId']] ?? null
			);
			$ownerName = $owner === null ? '' : trim(($owner['NAME'] ?? '') . ' ' . ($owner['LAST_NAME'] ?? ''));
			if (
				$search !== ''
				&& mb_stripos($sender['email'], $search, 0, 'UTF-8') === false
				&& mb_stripos($ownerName, $search, 0, 'UTF-8') === false
			)
			{
				continue;
			}
			$attention = $evaluation['reasons'] !== [];
			$result['attentionCount'] += (int)$attention;
			if ($attentionOnly && !$attention)
			{
				continue;
			}
			$position = $result['total']++;
			if ($countOnly || $position < $offset || count($result['items']) >= $limit)
			{
				continue;
			}
			$result['items'][] = [
				'senderId' => (int)$sender['senderId'],
				'email' => $sender['email'],
				'owner' => $owner === null ? null : [
					'id' => (int)$owner['ID'],
					'name' => $ownerName,
					'active' => $owner['ACTIVE'] === 'Y',
				],
				'mailboxId' => $linked ? (int)$sender['parentId'] : null,
				'linkType' => $linked ? 'mailbox_missing' : 'independent',
			] + $evaluation;
		}
	}

	protected function loadOwners(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$rows = UserTable::query()->setSelect(['ID', 'NAME', 'LAST_NAME', 'ACTIVE'])->whereIn('ID', $ids)->fetchAll();

		return array_column($rows, null, 'ID');
	}

	protected function loadMailboxes(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$rows = MailboxTable::query()->setSelect(['ID', 'ACTIVE'])->whereIn('ID', $ids)->fetchAll();

		return array_column($rows, null, 'ID');
	}

	protected function loadAuthStates(array $ids): array
	{
		return $ids === [] ? [] : (new AuthStateProvider())->getBySenderIds($ids);
	}
}
