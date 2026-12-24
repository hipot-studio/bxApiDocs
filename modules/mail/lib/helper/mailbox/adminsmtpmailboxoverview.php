<?php

namespace Bitrix\Mail\Helper\Mailbox;

use Bitrix\Mail\Helper\MailboxSettingsGridHelper;
use Bitrix\Mail\Helper\SmtpSenderAttentionEvaluator;
use Bitrix\Mail\Grid\MailboxSettingsGrid\Row\Assembler\Field\JsFields\ActionFieldAssembler;
use Bitrix\Mail\Helper\MailboxAccess;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Mail\Sender\AdministrativeProvider;
use Bitrix\Main\Mail\Sender\AuthStateProvider;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;

class AdminSmtpMailboxOverview
{
	private const MAILBOX_CHUNK_SIZE = 100;
	private const SENDER_CHUNK_SIZE = 300;
	private const INITIAL_SENDER_LIMIT = 20;
	private const CURSOR_SALT = 'mail.smtp_sender.linked_page';

	public function __construct(
		private ?MailboxSettingsGridHelper $gridHelper = null,
		private ?AdministrativeProvider $senderProvider = null,
	)
	{
	}

	public static function getNativeFilterData(string $filterId, bool $attentionOnly): array
	{
		$filter = (new \Bitrix\Main\UI\Filter\Options($filterId))->getFilter();
		$filter['SMTP_ATTENTION'] = $attentionOnly ? 'Y' : 'N';

		return $filter;
	}

	public function getList(
		array $filterData = [],
		int $limit = 20,
		int $offset = 0,
		bool $attentionOnly = false,
		?bool $problemOnly = null,
	): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}
		$limit = max(1, min(self::MAILBOX_CHUNK_SIZE, $limit));
		$offset = max(0, $offset);
		$result = ['items' => [], 'total' => 0, 'attentionCount' => 0];
		$page = [];
		$chunk = [];
		$candidates = $problemOnly === null
			? $this->iterateMailboxCandidates($filterData, self::MAILBOX_CHUNK_SIZE)
			: $this->iteratePartitionCandidates($filterData, self::MAILBOX_CHUNK_SIZE, $problemOnly)
		;
		foreach ($candidates as $mailbox)
		{
			$chunk[] = $mailbox;
			if (count($chunk) === self::MAILBOX_CHUNK_SIZE)
			{
				$this->countBatch($chunk, $result, $page, $limit, $offset, $attentionOnly);
				$chunk = [];
			}
		}
		if ($chunk !== [])
		{
			$this->countBatch($chunk, $result, $page, $limit, $offset, $attentionOnly);
		}
		if ($page === [])
		{
			return $result;
		}

		$pageIds = array_keys($page);
		$rows = array_column($this->loadMailboxPageRows($pageIds), null, 'ID');
		foreach ($pageIds as $mailboxId)
		{
			if (!isset($rows[$mailboxId]))
			{
				continue;
			}
			$row = $rows[$mailboxId];
			$row['SMTP_ATTENTION'] = $page[$mailboxId]['attention'];
			$settingsUrl = $this->settingsUrl(
				$mailboxId,
				$page[$mailboxId]['active'],
				$page[$mailboxId]['serverType'],
				(bool)($row['CAN_EDIT'] ?? false),
			);
			$items = $page[$mailboxId]['senders'];
			$hasMore = count($items) > self::INITIAL_SENDER_LIMIT;
			if ($hasMore)
			{
				$items = array_slice($items, 0, self::INITIAL_SENDER_LIMIT);
			}
			foreach ($items as &$item)
			{
				$item['mailboxId'] = $mailboxId;
				$item['linkType'] = 'mailbox';
				$item['settingsUrl'] = $settingsUrl;
			}
			unset($item);
			$row['SMTP_SENDERS'] = [
				'items' => $items,
				'hasMore' => $hasMore,
				'nextCursor' => $hasMore
					? $this->issueCursor($mailboxId, (int)end($items)['senderId'], $filterData, $attentionOnly)
					: null,
			];
			$result['items'][] = $row;
		}

		return $result;
	}

	public function getNativeList(
		array $filterData,
		int $limit,
		int $offset,
		bool $attentionOnly,
	): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}
		$limit = max(1, min(self::MAILBOX_CHUNK_SIZE, $limit));
		$offset = max(0, $offset);
		$helper = $this->gridHelper ??= new MailboxSettingsGridHelper();
		$requestCount = $attentionOnly ? 0 : $helper->getAdminConnectionRequestCount($filterData);
		$requests = $offset < $requestCount
			? $helper->getAdminConnectionRequestRows($limit, $offset)
			: []
		;
		$mailboxOffset = max(0, $offset - $requestCount);
		$remaining = $limit - count($requests);
		$problem = ($filterData['HIDE_PROBLEM_MAILBOXES'] ?? '') === 'Y'
			? ['items' => [], 'total' => 0, 'attentionCount' => 0]
			: $this->getList(
				$filterData,
				max(1, $remaining),
				$remaining > 0 ? $mailboxOffset : PHP_INT_MAX,
				$attentionOnly,
				true,
			)
		;
		$remaining -= count($problem['items']);
		$regular = $this->getList(
			$filterData,
			max(1, $remaining),
			$remaining > 0 ? max(0, $mailboxOffset - $problem['total']) : PHP_INT_MAX,
			$attentionOnly,
			false,
		);

		return [
			'items' => array_merge($requests, $problem['items'], $regular['items']),
			'total' => $requestCount + $problem['total'] + $regular['total'],
			'attentionCount' => $problem['attentionCount'] + $regular['attentionCount'],
		];
	}

	public function getLinkedPage(
		int $mailboxId,
		?string $cursor,
		int $limit,
		array $filterData,
		bool $attentionOnly,
	): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new AccessDeniedException();
		}
		if ($mailboxId <= 0 || $limit < 1 || $limit > self::INITIAL_SENDER_LIMIT)
		{
			throw new \InvalidArgumentException('Invalid linked sender page parameters.');
		}
		$lastSenderId = $cursor === null ? 0 : $this->readCursor($cursor, $mailboxId, $filterData, $attentionOnly);
		$mailbox = $this->loadMailbox($mailboxId);
		if (!$mailbox)
		{
			throw new \InvalidArgumentException('Mailbox is unavailable.');
		}
		if (!$this->isMailboxCandidate($mailboxId, $filterData))
		{
			throw new \InvalidArgumentException('Mailbox is outside current filter.');
		}
		$settingsUrl = $this->settingsUrl(
			$mailboxId,
			$mailbox['ACTIVE'],
			$mailbox['SERVER_TYPE'],
			$this->canEditMailbox($mailboxId),
		);
		if ($attentionOnly && !$this->hasMailboxAttention($mailboxId, $mailbox))
		{
			throw new \InvalidArgumentException('Mailbox is outside current attention filter.');
		}

		$items = [];
		$evaluator = new SmtpSenderAttentionEvaluator();
		$after = $lastSenderId;
		do
		{
			$page = $this->loadLinkedSenders([$mailboxId], $after, self::SENDER_CHUNK_SIZE);
			$senders = $page['items'];
			$owners = $this->loadOwners(array_values(array_unique(array_column($senders, 'ownerId'))));
			$authStates = $this->loadAuthStates(array_column($senders, 'senderId'));
			foreach ($senders as $sender)
			{
				$id = (int)$sender['senderId'];
				if ($id <= $after || $sender['parentModuleId'] !== 'mail'
					|| (int)$sender['parentId'] !== $mailboxId)
				{
					continue;
				}
				$items[] = [
					'senderId' => $id,
					'mailboxId' => $mailboxId,
					'linkType' => 'mailbox',
					'email' => $sender['email'],
					'settingsUrl' => $settingsUrl,
				] + $evaluator->evaluate(
					$sender,
					$owners[$sender['ownerId']] ?? null,
					$mailbox,
					$authStates[$id] ?? null,
				);
				if (count($items) > $limit)
				{
					break;
				}
			}
			$next = $page['nextAfterSenderId'];
			if ($next !== null && $next <= $after)
			{
				throw new \UnexpectedValueException('Linked sender cursor did not advance.');
			}
			$after = $next ?? $after;
		}
		while (count($items) <= $limit && $next !== null);

		$hasMore = count($items) > $limit;
		$items = array_slice($items, 0, $limit);

		return [
			'items' => $items,
			'hasMore' => $hasMore,
			'nextCursor' => $hasMore
				? $this->issueCursor($mailboxId, (int)end($items)['senderId'], $filterData, $attentionOnly)
				: null,
		];
	}

	private function countBatch(
		array $chunk,
		array &$result,
		array &$page,
		int $limit,
		int $offset,
		bool $attentionOnly,
	): void
	{
		$mailboxes = array_column($chunk, null, 'ID');
		$mailboxIds = array_map('intval', array_keys($mailboxes));
		$linked = [];
		$attention = [];
		$senderItems = [];
		$lastSenderId = 0;
		$evaluator = new SmtpSenderAttentionEvaluator();
		do
		{
			$senderPage = $this->loadLinkedSenders($mailboxIds, $lastSenderId, self::SENDER_CHUNK_SIZE);
			$senders = $senderPage['items'];
			$owners = $this->loadOwners(array_values(array_unique(array_column($senders, 'ownerId'))));
			$authStates = $this->loadAuthStates(array_column($senders, 'senderId'));
			foreach ($senders as $sender)
			{
				$mailboxId = (int)$sender['parentId'];
				if (!isset($mailboxes[$mailboxId]))
				{
					continue;
				}
				$linked[$mailboxId] = true;
				if (isset($attention[$mailboxId])
					&& count($senderItems[$mailboxId] ?? []) > self::INITIAL_SENDER_LIMIT)
				{
					continue;
				}
				$evaluation = $evaluator->evaluate(
					$sender,
					$owners[$sender['ownerId']] ?? null,
					$mailboxes[$mailboxId],
					$authStates[$sender['senderId']] ?? null,
				);
				if ($evaluation['reasons'] !== [])
				{
					$attention[$mailboxId] = true;
				}
				if (count($senderItems[$mailboxId] ?? []) <= self::INITIAL_SENDER_LIMIT)
				{
					$senderItems[$mailboxId][] = [
						'senderId' => (int)$sender['senderId'],
						'email' => $sender['email'],
					] + $evaluation;
				}
			}
			$next = $senderPage['nextAfterSenderId'];
			if ($next !== null && $next <= $lastSenderId)
			{
				throw new \UnexpectedValueException('Linked sender cursor did not advance.');
			}
			$lastSenderId = $next ?? $lastSenderId;
		}
		while ($next !== null);

		foreach ($chunk as $mailbox)
		{
			$id = (int)$mailbox['ID'];
			if (($mailbox['ACTIVE'] ?? '') !== 'Y' && !isset($linked[$id]))
			{
				continue;
			}
			$isAttention = isset($attention[$id]);
			$result['attentionCount'] += (int)$isAttention;
			if ($attentionOnly && !$isAttention)
			{
				continue;
			}
			$position = $result['total']++;
			if ($position >= $offset && count($page) < $limit)
			{
				$page[$id] = [
					'attention' => $isAttention,
					'senders' => $senderItems[$id] ?? [],
					'active' => $mailbox['ACTIVE'] ?? '',
					'serverType' => $mailbox['SERVER_TYPE'] ?? '',
				];
			}
		}
	}

	private function issueCursor(int $mailboxId, int $lastSenderId, array $filterData, bool $attentionOnly): string
	{
		return (new Signer())->sign(Json::encode([
			'userId' => (int)CurrentUser::get()->getId(),
			'mailboxId' => $mailboxId,
			'lastSenderId' => $lastSenderId,
			'filterHash' => $this->scopeHash($filterData, $attentionOnly),
		]), self::CURSOR_SALT);
	}

	private function readCursor(string $cursor, int $mailboxId, array $filterData, bool $attentionOnly): int
	{
		if ($cursor === '' || strlen($cursor) > 2048)
		{
			throw new \InvalidArgumentException('Invalid linked sender cursor.');
		}
		try
		{
			$data = Json::decode((new Signer())->unsign($cursor, self::CURSOR_SALT));
		}
		catch (\Throwable)
		{
			throw new \InvalidArgumentException('Invalid linked sender cursor.');
		}
		if (!is_array($data)
			|| count($data) !== 4
			|| ($data['userId'] ?? null) !== (int)CurrentUser::get()->getId()
			|| ($data['mailboxId'] ?? null) !== $mailboxId
			|| !is_int($data['lastSenderId'] ?? null)
			|| $data['lastSenderId'] <= 0
			|| !is_string($data['filterHash'] ?? null)
			|| !hash_equals($this->scopeHash($filterData, $attentionOnly), $data['filterHash'])
		)
		{
			throw new \InvalidArgumentException('Invalid linked sender cursor.');
		}

		return $data['lastSenderId'];
	}

	private function scopeHash(array $filterData, bool $attentionOnly): string
	{
		return hash('sha256', Json::encode([$filterData, $attentionOnly]));
	}

	private function settingsUrl(int $mailboxId, string $active, string $serverType, bool $canEdit): ?string
	{
		return $canEdit && in_array($active, ['Y', 'P', 'C'], true) && $serverType === 'imap'
			? ActionFieldAssembler::getSettingsUrl($mailboxId)
			: null;
	}

	private function hasMailboxAttention(int $mailboxId, array $mailbox): bool
	{
		$after = 0;
		$evaluator = new SmtpSenderAttentionEvaluator();
		do
		{
			$page = $this->loadLinkedSenders([$mailboxId], $after, self::SENDER_CHUNK_SIZE);
			$senders = $page['items'];
			$owners = $this->loadOwners(array_values(array_unique(array_column($senders, 'ownerId'))));
			$authStates = $this->loadAuthStates(array_column($senders, 'senderId'));
			foreach ($senders as $sender)
			{
				if ($sender['parentModuleId'] !== 'mail' || (int)$sender['parentId'] !== $mailboxId)
				{
					continue;
				}
				$evaluation = $evaluator->evaluate(
					$sender,
					$owners[$sender['ownerId']] ?? null,
					$mailbox,
					$authStates[$sender['senderId']] ?? null,
				);
				if ($evaluation['reasons'] !== [])
				{
					return true;
				}
			}
			$next = $page['nextAfterSenderId'];
			if ($next !== null && $next <= $after)
			{
				throw new \UnexpectedValueException('Linked sender cursor did not advance.');
			}
			$after = $next ?? $after;
		}
		while ($next !== null);

		return false;
	}

	protected function iterateMailboxCandidates(array $filterData, int $chunkSize = 100): iterable
	{
		yield from ($this->gridHelper ??= new MailboxSettingsGridHelper())
			->iterateAdminMailboxCandidates($filterData, $chunkSize);
	}

	protected function iteratePartitionCandidates(array $filterData, int $chunkSize, bool $problemOnly): iterable
	{
		yield from ($this->gridHelper ??= new MailboxSettingsGridHelper())
			->iterateAdminMailboxCandidates($filterData, $chunkSize, $problemOnly);
	}

	protected function loadLinkedSenders(array $mailboxIds, int $afterSenderId, int $limit): array
	{
		return ($this->senderProvider ??= new AdministrativeProvider())
			->getLinkedToMailboxes($mailboxIds, $afterSenderId, $limit);
	}

	protected function loadOwners(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$rows = UserTable::query()->setSelect(['ID', 'ACTIVE'])->whereIn('ID', $ids)->fetchAll();

		return array_column($rows, null, 'ID');
	}

	protected function loadAuthStates(array $ids): array
	{
		return $ids === [] ? [] : (new AuthStateProvider())->getBySenderIds($ids);
	}

	protected function loadMailboxPageRows(array $mailboxIds): array
	{
		return ($this->gridHelper ??= new MailboxSettingsGridHelper())->getAdminMailboxPageRows($mailboxIds);
	}

	protected function loadMailbox(int $mailboxId): ?array
	{
		return MailboxTable::query()
			->setSelect(['ID', 'ACTIVE', 'SERVER_TYPE'])
			->where('ID', $mailboxId)
			->fetch() ?: null;
	}

	protected function isMailboxCandidate(int $mailboxId, array $filterData): bool
	{
		return ($this->gridHelper ??= new MailboxSettingsGridHelper())
			->isAdminMailboxCandidate($mailboxId, $filterData);
	}

	protected function canEditMailbox(int $mailboxId): bool
	{
		return MailboxAccess::hasCurrentUserAccessToEditMailbox($mailboxId);
	}
}
