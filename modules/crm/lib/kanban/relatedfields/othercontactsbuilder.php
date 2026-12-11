<?php

namespace Bitrix\Crm\Kanban\RelatedFields;

use Bitrix\Crm\Component\EntityDetails\ClientTab\ClientTabBuilder;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\ClientTabs;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Web\Uri;
use CCrmContact;
use CCrmOwnerType;

/**
 * Data of the field "More contacts" of the deal kanban cards of one page.
 *
 * Only the contacts the current user may read are named; the others are counted in restCount and nothing else
 * of them leaves the server.
 */
final class OtherContactsBuilder
{
	public const MAX_NAMES = 3;

	private const NAMES_CHUNK_SIZE = 6000;

	/**
	 * @param array<int, ContactBindings> $bindingsByDealId Deal ID => bindings, see {@see ContactBindingsLoader}.
	 * @param array<int, string> $dealUrlById Deal ID => URL of the deal card.
	 *
	 * @return array<int, array{items: list<array{id: int, title: string, url: string}>, restCount: int,
	 *     isOverLimit: bool, link: string}> Deal ID => field data; a deal with one binding or less has no entry.
	 */
	public function build(array $bindingsByDealId, array $dealUrlById): array
	{
		$candidates = [];
		$contactIds = [];
		foreach ($bindingsByDealId as $dealId => $bindings)
		{
			if (!($bindings instanceof ContactBindings) || $bindings->readCount <= 1)
			{
				continue;
			}

			$candidates[(int)$dealId] = $bindings;
			foreach ($bindings->otherContactIds as $contactId)
			{
				$contactIds[$contactId] = $contactId;
			}
		}

		if (empty($candidates))
		{
			return [];
		}

		$names = $this->loadAccessibleNames(array_values($contactIds));
		$isClientTabsEnabled = Feature::enabled(ClientTabs::class);
		$router = Container::getInstance()->getRouter();

		$result = [];
		foreach ($candidates as $dealId => $bindings)
		{
			$items = [];
			foreach ($bindings->otherContactIds as $contactId)
			{
				if (!isset($names[$contactId]))
				{
					continue;
				}

				$items[] = [
					'id' => $contactId,
					'title' => $names[$contactId],
					'url' => (string)$router->getItemDetailUrl(CCrmOwnerType::Contact, $contactId)?->getUri(),
				];
				if (count($items) >= self::MAX_NAMES)
				{
					break;
				}
			}

			$isOverLimit = $bindings->isOverLimit();

			$result[$dealId] = [
				'items' => $items,
				'restCount' => $isOverLimit ? 0 : max(0, count($bindings->otherContactIds) - count($items)),
				'isOverLimit' => $isOverLimit,
				'link' => $this->prepareLink((string)($dealUrlById[$dealId] ?? ''), $isClientTabsEnabled),
			];
		}

		return $result;
	}

	/**
	 * @param int[] $contactIds
	 *
	 * @return array<int, string> Contact ID => formatted name, only of the contacts the current user may read.
	 */
	private function loadAccessibleNames(array $contactIds): array
	{
		$names = [];
		foreach (array_chunk($contactIds, self::NAMES_CHUNK_SIZE) as $chunk)
		{
			$dbResult = CCrmContact::GetListEx(
				[],
				[
					'@ID' => $chunk,
					'CHECK_PERMISSIONS' => 'Y',
				],
				false,
				false,
				['ID', 'HONORIFIC', 'NAME', 'SECOND_NAME', 'LAST_NAME'],
			);
			while ($row = $dbResult->Fetch())
			{
				$names[(int)$row['ID']] = CCrmContact::PrepareFormattedName([
					'HONORIFIC' => $row['HONORIFIC'] ?? '',
					'NAME' => $row['NAME'] ?? '',
					'SECOND_NAME' => $row['SECOND_NAME'] ?? '',
					'LAST_NAME' => $row['LAST_NAME'] ?? '',
				]);
			}
		}

		return $names;
	}

	private function prepareLink(string $dealUrl, bool $isClientTabsEnabled): string
	{
		if ($dealUrl === '' || !$isClientTabsEnabled)
		{
			return $dealUrl;
		}

		return (new Uri($dealUrl))
			->addParams(['active_tab' => ClientTabBuilder::TAB_ID_CONTACTS])
			->getUri()
		;
	}
}
