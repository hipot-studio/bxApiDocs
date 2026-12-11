<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Summary;

use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\LeadTable;
use Bitrix\Crm\StatusTable;
use Bitrix\Crm\V2\Internal\Entity\Summary\SummarySection;
use Bitrix\Crm\V2\Internal\Entity\Summary\TruncationReason;
use Bitrix\Main\ORM\Fields\ExpressionField;

class LeadProfileReader
{
	public function read(int $leadId, ?SummaryConcealment $concealment = null): SummarySection
	{
		$row = $this->readRow($leadId);
		if ($row === null)
		{
			return SummarySection::empty();
		}

		$closed = $concealment?->closedNames(\CCrmOwnerType::Lead, null) ?? [];
		$stored = (string)($row['SUMMARY_COMMENTS'] ?? '');
		$comment = trim(TextHelper::cleanTextByType($stored, \CCrmContentType::BBCode));
		$truncated = mb_strlen($comment) > LeadSummaryLimits::PROFILE_COMMENT_LENGTH
			|| mb_strlen($stored) >= LeadSummaryLimits::READ_TEXT_LENGTH;

		$profile = [
			'id' => (int)$row['ID'],
			'title' => (string)($row['TITLE'] ?? ''),
			'status' => $this->dictionaryName('STATUS', (string)($row['STATUS_ID'] ?? '')),
			'source' => $this->dictionaryName('SOURCE', (string)($row['SOURCE_ID'] ?? '')),
			'assignedById' => (int)($row['ASSIGNED_BY_ID'] ?? 0),
			'comments' => mb_substr($comment, 0, LeadSummaryLimits::PROFILE_COMMENT_LENGTH),
			'opportunity' => $row['OPPORTUNITY'] ?? null,
			'currencyId' => (string)($row['CURRENCY_ID'] ?? ''),
		];
		if (isset($closed['SOURCE_ID']))
		{
			unset($profile['source']);
		}
		if (isset($closed['COMMENTS']))
		{
			unset($profile['comments']);
			$truncated = false;
		}

		return SummarySection::filled($profile, $truncated ? TruncationReason::LengthLimit : null);
	}

	protected function readRow(int $leadId): ?array
	{
		return LeadTable::query()
			->setSelect(['ID', 'TITLE', 'STATUS_ID', 'SOURCE_ID', 'ASSIGNED_BY_ID', 'OPPORTUNITY', 'CURRENCY_ID'])
			->registerRuntimeField(new ExpressionField(
				'SUMMARY_COMMENTS',
				'SUBSTRING(%s, 1, ' . LeadSummaryLimits::READ_TEXT_LENGTH . ')',
				['COMMENTS'],
			))
			->addSelect('SUMMARY_COMMENTS')
			->where('ID', $leadId)
			->fetch() ?: null;
	}

	protected function dictionaryName(string $dictionary, string $id): string
	{
		return (string)(StatusTable::getStatusesList($dictionary)[$id] ?? $id);
	}
}
