<?php

namespace Bitrix\Crm\Search\Result\Provider;

use Bitrix\Crm\Item;
use Bitrix\Crm\Search\Result;
use Bitrix\Crm\Search\Result\Provider;
use Bitrix\Crm\Search\SearchEnvironment;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Search\Content;
use CCrmOwnerType;

class FactoryBased extends Provider
{
	/** @var Factory */
	private $factory;

	public function __construct(Factory $factory)
	{
		$this->factory = $factory;

		parent::__construct();
	}

	public function getSearchResult(string $searchQuery): Result
	{
		$result = new Result();

		$searchQuery = trim($searchQuery);
		if ($searchQuery === '')
		{
			return $result;
		}

		$isPhoneDetectionEnabled = false;
		$filter = [];
		if ($this->useDenominationSearch)
		{
			$filter['%' . Item::FIELD_NAME_TITLE] = $searchQuery;
		}
		else
		{
			$isPhoneDetectionEnabled = $this->isPhoneDetectionEnabled();
			$filter = $this->prepareSearchContentFilter($searchQuery, $isPhoneDetectionEnabled);
		}

		foreach ($this->findIds($filter, $this->limit) as $id)
		{
			$result->addId($id);
		}

		// add extra search results for raw numbers (not interpreted as phone):
		$limit = max(0, $this->limit - count($result->getIds()));
		if (
			$isPhoneDetectionEnabled
			&& Content::isIntegerToken($searchQuery)
			&& $searchQuery !== SearchEnvironment::prepareSearchContent($searchQuery)
			&& $limit > 0
		)
		{
			$ids = $this->findIds($this->prepareSearchContentFilter($searchQuery, false), $limit, $result->getIds());
			if (!empty($ids))
			{
				$result->addIdsByPriority(1, $ids);
			}
		}

		return $result;
	}

	private function isPhoneDetectionEnabled(): bool
	{
		return CCrmOwnerType::isPossibleDynamicTypeId($this->factory->getEntityTypeId())
			&& $this->factory->isMultiFieldsEnabled()
		;
	}

	private function prepareSearchContentFilter(string $searchQuery, bool $isPhoneDetectionEnabled): array
	{
		$filter = ['SEARCH_CONTENT' => $searchQuery];
		SearchEnvironment::prepareSearchFilter(
			$this->factory->getEntityTypeId(),
			$filter,
			[
				'ENABLE_PHONE_DETECTION' => $isPhoneDetectionEnabled,
			],
		);

		return $filter;
	}

	private function findIds(array $filter, int $limit, array $excludedIds = []): array
	{
		if (!empty($excludedIds))
		{
			// nested, so that an ID condition of the additional filter does not replace it
			$filter[] = ['!@' . Item::FIELD_NAME_ID => $excludedIds];
		}

		$items = $this->factory->getItemsFilteredByPermissions(
			[
				'select' => [Item::FIELD_NAME_ID],
				'filter' => array_merge($filter, $this->additionalFilter),
				'limit' => $limit,
			],
			$this->userId,
		);

		return array_map(static fn(Item $item): int => $item->getId(), $items);
	}
}
