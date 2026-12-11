<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Summary;

use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\V2\Internal\Entity\Summary\SummarySection;
use Bitrix\Crm\V2\Internal\Entity\Summary\TruncationReason;
use Bitrix\Crm\V2\Internal\Integration\ImOpenLines\LeadSummaryHistoryGateway;

class LeadOpenLineReader
{
	public function __construct(private readonly LeadSummaryHistoryGateway $gateway = new LeadSummaryHistoryGateway())
	{
	}

	public function read(int $leadId, int $userId, ?int $chatId = null): SummarySection
	{
		if ($leadId <= 0 || $userId <= 0 || !$this->gateway->isAvailable())
		{
			return SummarySection::restricted();
		}

		$chats = $this->gateway->chats($leadId, $chatId);
		if ($chatId !== null && $chats['ids'] === [] && !$chats['readDepth'])
		{
			return SummarySection::restricted();
		}

		$restricted = false;
		foreach ($chats['ids'] as $candidateId)
		{
			$sessions = $this->gateway->sessions($candidateId);
			$accessible = [];
			foreach ($sessions as $session)
			{
				if (
					(int)$session['CHAT_ID'] !== $candidateId
					|| !$this->gateway->canReadSession($session, $userId)
				)
				{
					$restricted = true;

					continue;
				}
				$accessible[] = $session;
			}
			if ($accessible !== [])
			{
				return $this->collect($candidateId, $userId, $accessible, $restricted,
					$chats['readDepth'] || count($sessions) >= LeadSummaryLimits::SESSION_SCAN_LIMIT);
			}
		}

		return $restricted ? SummarySection::restricted()
			: ($chats['readDepth'] ? SummarySection::filled(['messages' => []], TruncationReason::ReadDepth)
				: SummarySection::empty());
	}

	private function collect(int $chatId, int $userId, array $sessions, bool $restricted, bool $depth): SummarySection
	{
		$itemsCut = count($sessions) > LeadSummaryLimits::OPEN_LINE_SESSIONS;
		$lengthCut = false;
		$messages = [];
		$readCount = 0;
		foreach (array_slice($sessions, 0, LeadSummaryLimits::OPEN_LINE_SESSIONS) as $session)
		{
			if ($readCount > LeadSummaryLimits::OPEN_LINE_MESSAGES)
			{
				$itemsCut = true;

				break;
			}
			$rows = $this->gateway->history($chatId, (int)$session['ID'], $userId,
				LeadSummaryLimits::OPEN_LINE_MESSAGES + 1 - $readCount);
			if ($rows === null)
			{
				$restricted = true;

				continue;
			}
			$readCount += count($rows);
			$itemsCut = $itemsCut || $readCount > LeadSummaryLimits::OPEN_LINE_MESSAGES;
			foreach ($rows as $row)
			{
				if ((int)($row['senderId'] ?? 0) <= 0 || ($row['params']['IS_SYSTEM'] ?? 'N') === 'Y')
				{
					continue;
				}
				$text = trim(TextHelper::cleanTextByType((string)($row['textLegacy'] ?? $row['text'] ?? ''),
					\CCrmContentType::Html));
				if ($text === '')
				{
					continue;
				}
				$lengthCut = $lengthCut || mb_strlen($text) > LeadSummaryLimits::MESSAGE_LENGTH;
				$messages[(int)$row['id']] = [
					'id' => (int)$row['id'],
					'text' => mb_substr($text, 0, LeadSummaryLimits::MESSAGE_LENGTH),
				];
			}
		}
		krsort($messages, SORT_NUMERIC);
		$itemsCut = $itemsCut || count($messages) > LeadSummaryLimits::OPEN_LINE_MESSAGES;
		$messages = array_slice($messages, 0, LeadSummaryLimits::OPEN_LINE_MESSAGES);
		$remaining = LeadSummaryLimits::HISTORY_LENGTH;
		$kept = [];
		foreach ($messages as $message)
		{
			$length = mb_strlen($message['text']);
			if ($remaining <= 0)
			{
				$lengthCut = true;

				break;
			}
			$lengthCut = $lengthCut || $length > $remaining;
			$kept[] = ['text' => mb_substr($message['text'], 0, $remaining)];
			$remaining -= min($remaining, $length);
		}
		if ($kept === [])
		{
			return $restricted ? SummarySection::restricted()
				: ($depth ? SummarySection::filled(['messages' => []], TruncationReason::ReadDepth) : SummarySection::empty());
		}
		$reason = match (true)
		{
			$restricted => TruncationReason::RestrictedPart,
			$depth => TruncationReason::ReadDepth,
			$itemsCut => TruncationReason::ItemLimit,
			$lengthCut => TruncationReason::LengthLimit,
			default => null,
		};

		return SummarySection::filled(['messages' => array_reverse($kept)], $reason);
	}
}
