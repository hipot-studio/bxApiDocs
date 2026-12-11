<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\ImOpenLines;

use Bitrix\Crm\V2\Internal\Service\Summary\LeadSummaryLimits;
use Bitrix\Crm\Activity\Provider\OpenLine;
use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\ActivityTable;
use Bitrix\ImConnector\Connector;
use Bitrix\ImOpenLines\Model\SessionTable;
use Bitrix\ImOpenLines\Operator;
use Bitrix\ImOpenLines\V2\Session\HistoryAccess;
use Bitrix\Main\Loader;

class LeadSummaryHistoryGateway
{
	public function isAvailable(): bool
	{
		return Loader::includeModule('imopenlines') && Loader::includeModule('imconnector');
	}

	/** @return array{ids: int[], readDepth: bool} */
	public function chats(int $leadId, ?int $chatId = null): array
	{
		if ($chatId !== null)
		{
			return $this->explicitChat($leadId, $chatId);
		}
		$ids = [];
		$before = null;
		$readDepth = false;
		for ($step = 0; $step < LeadSummaryLimits::BINDING_SCAN_STEPS; $step++)
		{
			$batch = $this->bindings($leadId, $before);
			$readDepth = count($batch) > LeadSummaryLimits::BINDINGS_PER_STEP;
			$batch = array_slice($batch, 0, LeadSummaryLimits::BINDINGS_PER_STEP);
			$ids = array_merge($ids, $batch);
			if (!$readDepth)
			{
				break;
			}
			$before = (int)end($batch);
		}
		$activities = $this->activities($ids);
		$sessionIds = $this->positiveIds(array_column($activities, 'ASSOCIATED_ENTITY_ID'));
		$sessions = $this->sessionsByIds($sessionIds);
		$connectors = $this->activeConnectors();
		$chats = [];
		foreach ($activities as $activity)
		{
			$session = $sessions[(int)$activity['ASSOCIATED_ENTITY_ID']] ?? null;
			if (!$this->matches($activity, $session) || !isset($connectors[$activity['RESULT_SOURCE_ID']]))
			{
				continue;
			}
			$chats[] = $session;
		}
		usort($chats, static function(array $a, array $b): int {
			$timestamp = static fn(array $row): int => ($row['DATE_MODIFY'] ?? null)?->getTimestamp() ?? 0;

			return ($timestamp($b) <=> $timestamp($a)) ?: ((int)$b['ID'] <=> (int)$a['ID']);
		});
		$unique = [];
		foreach ($chats as $session)
		{
			$unique[(int)$session['CHAT_ID']] = (int)$session['CHAT_ID'];
		}
		$readDepth = $readDepth || count($unique) > LeadSummaryLimits::CHAT_SCAN_LIMIT;

		return ['ids' => array_slice(array_values($unique), 0, LeadSummaryLimits::CHAT_SCAN_LIMIT),
			'readDepth' => $readDepth];
	}

	private function explicitChat(int $leadId, int $chatId): array
	{
		if ($chatId <= 0)
		{
			return ['ids' => [], 'readDepth' => false];
		}
		$sessions = $this->sessions($chatId);
		$activities = array_column($this->activities($this->positiveIds(array_column($sessions, 'CRM_ACTIVITY_ID'))), null, 'ID');
		$bound = array_flip($this->boundActivityIds($leadId, array_keys($activities)));
		$connectors = $this->activeConnectors();
		foreach ($sessions as $session)
		{
			$activityId = (int)$session['CRM_ACTIVITY_ID'];
			$activity = $activities[$activityId] ?? null;
			if ($activity !== null && isset($bound[$activityId]) && (int)$session['CHAT_ID'] === $chatId
				&& $this->matches($activity, $session) && isset($connectors[$activity['RESULT_SOURCE_ID']]))
			{
				return ['ids' => [$chatId], 'readDepth' => count($sessions) >= LeadSummaryLimits::SESSION_SCAN_LIMIT];
			}
		}

		return ['ids' => [], 'readDepth' => count($sessions) >= LeadSummaryLimits::SESSION_SCAN_LIMIT];
	}

	protected function bindings(int $leadId, ?int $before): array
	{
		$query = ActivityBindingTable::query()->setSelect(['ACTIVITY_ID'])
			->where('OWNER_TYPE_ID', \CCrmOwnerType::Lead)->where('OWNER_ID', $leadId)
			->setOrder(['ACTIVITY_ID' => 'DESC'])->setLimit(LeadSummaryLimits::BINDINGS_PER_STEP + 1)
		;
		if ($before !== null)
		{
			$query->where('ACTIVITY_ID', '<', $before);
		}

		return array_map('intval', array_column($query->fetchAll(), 'ACTIVITY_ID'));
	}

	protected function boundActivityIds(int $leadId, array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		return array_map('intval', array_column(ActivityBindingTable::query()->setSelect(['ACTIVITY_ID'])
			->whereIn('ACTIVITY_ID', $ids)->where('OWNER_TYPE_ID', \CCrmOwnerType::Lead)->where('OWNER_ID', $leadId)
			->fetchAll(), 'ACTIVITY_ID'));
	}

	protected function activities(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		return ActivityTable::query()->setSelect(['ID', 'ASSOCIATED_ENTITY_ID', 'PROVIDER_ID', 'RESULT_SOURCE_ID'])
			->whereIn('ID', $ids)->where('PROVIDER_ID', OpenLine::ACTIVITY_PROVIDER_ID)->fetchAll()
		;
	}

	protected function sessionsByIds(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		return array_column(SessionTable::query()
			->setSelect(['ID', 'CHAT_ID', 'OPERATOR_ID', 'CRM_ACTIVITY_ID', 'DATE_MODIFY'])
			->whereIn('ID', $ids)->fetchAll(), null, 'ID');
	}

	protected function activeConnectors(): array
	{
		return Connector::getListActiveConnectorReal();
	}

	private function positiveIds(array $ids): array
	{
		return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
	}

	private function matches(array $activity, ?array $session): bool
	{
		return $session !== null && (int)$session['ID'] > 0 && (int)$session['CHAT_ID'] > 0
			&& (int)$activity['ID'] > 0 && (int)$session['CRM_ACTIVITY_ID'] === (int)$activity['ID']
			&& (int)$activity['ASSOCIATED_ENTITY_ID'] === (int)$session['ID']
			&& ($activity['PROVIDER_ID'] ?? '') === OpenLine::ACTIVITY_PROVIDER_ID;
	}

	public function sessions(int $chatId): array
	{
		return SessionTable::query()
			->setSelect(['ID', 'CHAT_ID', 'OPERATOR_ID', 'CRM_ACTIVITY_ID', 'START_ID', 'END_ID'])
			->where('CHAT_ID', $chatId)
			->where('CLOSED', 'Y')
			->setOrder(['ID' => 'DESC'])
			->setLimit(LeadSummaryLimits::SESSION_SCAN_LIMIT)
			->fetchAll()
		;
	}

	public function canReadSession(array $session, int $userId): bool
	{
		return HistoryAccess::canView($session, $userId);
	}

	public function canReadActivity(int $activityId, int $userId): bool
	{
		if ($activityId <= 0 || $userId <= 0)
		{
			return false;
		}
		$activity = $this->activities([$activityId])[0] ?? null;
		if ($activity === null || (int)$activity['ASSOCIATED_ENTITY_ID'] <= 0)
		{
			return false;
		}
		$sessionId = (int)$activity['ASSOCIATED_ENTITY_ID'];
		$session = $this->sessionsByIds([$sessionId])[$sessionId] ?? null;

		return $this->matches($activity, $session) && $this->canReadSession($session, $userId);
	}

	public function history(int $chatId, int $sessionId, int $userId, int $limit): ?array
	{
		$result = (new Operator($chatId, $userId))->getSessionHistory($sessionId, max(1, $limit));

		return is_array($result) ? array_values($result['message'] ?? []) : null;
	}
}
