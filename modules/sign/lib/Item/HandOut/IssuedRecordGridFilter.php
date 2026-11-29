<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Main\Type\DateTime;

/**
 * The conditions of the "My documents" filter a handed-out document can answer. An empty list or an
 * empty string imposes nothing.
 */
final class IssuedRecordGridFilter
{
	/**
	 * @param list<int> $issuedByIds authors of the hand-out operation
	 * @param list<int> $representativeIds
	 * @param list<int> $companyIds
	 */
	public function __construct(
		public readonly string $text = '',
		public readonly ?DateTime $dateIssuedFrom = null,
		public readonly ?DateTime $dateIssuedTo = null,
		public readonly array $issuedByIds = [],
		public readonly array $representativeIds = [],
		public readonly array $companyIds = [],
	)
	{
	}

	/**
	 * Same guarantees as {@see \Bitrix\Sign\Item\MyDocumentsGrid\MyDocumentsFilter::getCacheKey()}.
	 */
	public function getCacheKey(): string
	{
		return json_encode([
			'text' => $this->text,
			'dateIssuedFrom' => $this->dateIssuedFrom?->getTimestamp(),
			'dateIssuedTo' => $this->dateIssuedTo?->getTimestamp(),
			'issuedByIds' => $this->sortedIds($this->issuedByIds),
			'representativeIds' => $this->sortedIds($this->representativeIds),
			'companyIds' => $this->sortedIds($this->companyIds),
		], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
	}

	/**
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private function sortedIds(array $ids): array
	{
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}
