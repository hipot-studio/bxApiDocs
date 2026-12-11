<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Summary;

use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\V2\Internal\Entity\Summary\SectionState;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Activity\Provider\ToDo\ToDo;
use Bitrix\Crm\RepeatSale\DataCollector\Activity\StrategyFactory;
use Bitrix\Crm\RepeatSale\DataCollector\Activity\TextLengthConfig;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Summary\SummarySection;
use Bitrix\Crm\V2\Internal\Entity\Summary\TruncationReason;
use Bitrix\Crm\V2\Internal\Service\Communications\CommunicationHistoryService;
use Bitrix\Main\Result;
use CCrmOwnerType;

class LeadCommunicationsReader
{
	public function __construct(
		private readonly CommunicationHistoryService $history = new CommunicationHistoryService(),
		private readonly int $entityTypeId = CCrmOwnerType::Lead,
		private readonly int $perKind = LeadSummaryLimits::COMMUNICATIONS_PER_KIND,
	)
	{
	}

	public function read(int $leadId, int $userId, bool $includeHistory = true): SummarySection
	{
		if (!$this->canReadLead($leadId, $userId))
		{
			return SummarySection::restricted();
		}
		$restricted = false;
		$ids = [];
		$candidates = $this->todoCandidates($leadId);
		foreach ($candidates as $row)
		{
			if (!$this->canReadOwner((int)$row['OWNER_TYPE_ID'], (int)$row['OWNER_ID'], $userId))
			{
				$restricted = true;

				continue;
			}
			$ids[] = (int)$row['ID'];
		}
		$kinds = [
			'comments' => $this->readComments($leadId),
			'todos' => $ids === [] ? [] : $this->readTodoTexts(array_slice($ids, 0, $this->perKind)),
		];
		$data = [];
		$itemCut = count($candidates) > $this->perKind;
		$lengthCut = false;
		foreach ($kinds as $kind => $texts)
		{
			$itemCut = $itemCut || count($texts) > $this->perKind;
			foreach (array_slice($texts, 0, $this->perKind) as $text)
			{
				$lengthCut = $lengthCut || mb_strlen($text) > LeadSummaryLimits::TEXT_LENGTH;
				if ($text !== '')
				{
					$data[$kind][] = mb_substr($text, 0, LeadSummaryLimits::TEXT_LENGTH);
				}
			}
		}
		$history = $includeHistory
			? $this->readHistory($leadId, $userId)
			: (new Result())->setData(['items' => [], 'truncationReason' => null])
		;
		$historyReason = null;
		if (!$history->isSuccess())
		{
			$restricted = true;
		}
		else
		{
			$historyData = $history->getData();
			$historyReason = $historyData['truncationReason'] ?? null;
			$restricted = $restricted || $historyReason === TruncationReason::RestrictedPart;
			if (!empty($historyData['items']))
			{
				$data['history'] = array_map(static fn($record): array => $record->toArray(), $historyData['items']);
			}
		}
		if ($data === [])
		{
			return $restricted ? SummarySection::restricted() : SummarySection::empty();
		}
		$reason = match (true)
		{
			$restricted => TruncationReason::RestrictedPart,
			$historyReason !== null => $historyReason,
			$itemCut => TruncationReason::ItemLimit,
			$lengthCut => TruncationReason::LengthLimit,
			default => null,
		};

		return SummarySection::filled($data, $reason);
	}

	/** @param ItemIdentifier[] $sources */
	public function readSources(array $sources, int $userId): SummarySection
	{
		$data = [];
		$reason = null;
		$restricted = false;
		$spent = [];
		foreach ($sources as $source)
		{
			$section = $this->readerForEntity($source->getEntityTypeId())
				->read($source->getEntityId(), $userId, false)
			;
			$restricted = $restricted || $section->state === SectionState::Restricted;
			$reason ??= $section->truncationReason;
			$restricted = $restricted || $section->truncationReason === TruncationReason::RestrictedPart;
			foreach ($section->data ?? [] as $kind => $texts)
			{
				foreach ($texts as $text)
				{
					if (($spent[$kind] ?? 0) + mb_strlen($text) > SummaryLimits::KIND_LENGTH)
					{
						$reason ??= TruncationReason::LengthLimit;

						break;
					}
					$data[$kind][] = [
						'source' => mb_strtolower(CCrmOwnerType::ResolveName($source->getEntityTypeId())),
						'text' => $text,
					];
					$spent[$kind] = ($spent[$kind] ?? 0) + mb_strlen($text);
				}
			}
		}
		$client = $sources[0];
		$history = $this->readLeadOriginHistory($client, $userId);
		if (!$history->isSuccess())
		{
			$restricted = true;
		}
		else
		{
			$historyData = $history->getData();
			$historyReason = $historyData['truncationReason'] ?? null;
			$restricted = $restricted || $historyReason === TruncationReason::RestrictedPart;
			$reason ??= $historyReason;
			if (!empty($historyData['items']))
			{
				$data['history'] = array_map(static fn($record): array => $record->toArray(), $historyData['items']);
			}
		}
		if ($data === [])
		{
			return $restricted ? SummarySection::restricted() : SummarySection::empty();
		}

		return SummarySection::filled($data, $restricted ? TruncationReason::RestrictedPart : $reason);
	}

	protected function readerForEntity(int $entityTypeId): LeadCommunicationsReader
	{
		return new LeadCommunicationsReader(entityTypeId: $entityTypeId, perKind: SummaryLimits::COMMUNICATIONS_PER_KIND);
	}

	protected function readLeadOriginHistory(ItemIdentifier $client, int $userId): Result
	{
		return $this->history->read(
			$client->getEntityTypeId(), $client->getEntityId(), $userId, leadOrigin: true,
		);
	}

	protected function canReadLead(int $leadId, int $userId): bool
	{
		return $leadId > 0 && $userId > 0
			&& Container::getInstance()->getUserPermissions($userId)->item()->canRead($this->entityTypeId, $leadId);
	}

	protected function canReadOwner(int $typeId, int $id, int $userId): bool
	{
		return $id > 0 && \CCrmActivity::CheckReadPermission($typeId, $id,
			Container::getInstance()->getUserPermissions($userId)->getCrmPermissions());
	}

	protected function todoCandidates(int $leadId): array
	{
		$ids = ActivityBindingTable::query()->setSelect(['ACTIVITY_ID'])
			->where('OWNER_TYPE_ID', $this->entityTypeId)->where('OWNER_ID', $leadId)
		;

		return ActivityTable::query()->setSelect(['ID', 'OWNER_TYPE_ID', 'OWNER_ID'])
			->whereIn('ID', $ids)->where('PROVIDER_ID', ToDo::PROVIDER_ID)->setOrder(['ID' => 'DESC'])
			->setLimit($this->perKind + 1)->fetchAll()
		;
	}

	protected function readTodoTexts(array $ids): array
	{
		return (new StrategyFactory(TextLengthConfig::withoutMinimumLength()))
			->createTodosStrategy($this->entityTypeId)->collectByActivityIds($ids)
		;
	}

	protected function readComments(int $leadId): array
	{
		return (new StrategyFactory(TextLengthConfig::withoutMinimumLength()))
			->createCommentsStrategy($this->entityTypeId)->collect($leadId, $this->perKind + 1)
		;
	}

	protected function readHistory(int $leadId, int $userId): Result
	{
		return $this->history->read($this->entityTypeId, $leadId, $userId, leadOrigin: true);
	}
}
