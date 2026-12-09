<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Sender;

use Bitrix\Fileman\Block\Content\Engine;
use Bitrix\Main\Loader;
use Bitrix\Sender\Access\AccessController;
use Bitrix\Sender\Access\ActionDictionary;
use Bitrix\Sender\Integration\Bitrix24\Service;
use Bitrix\Sender\TemplateTable;

final class EmailTemplateRepository
{
	public const SELECTOR_ENTITY_ID = 'bizproc-sender-template';

	public function isAvailable(): bool
	{
		return Loader::includeModule('sender')
			&& Loader::includeModule('fileman')
			&& Service::isMailingsAvailable()
		;
	}

	public function canView(int $userId): bool
	{
		return $this->canCheckRights($userId) && AccessController::can($userId, ActionDictionary::ACTION_TEMPLATE_VIEW);
	}

	public function canModify(int $userId): bool
	{
		return $this->canCheckRights($userId) && AccessController::can($userId, ActionDictionary::ACTION_TEMPLATE_EDIT);
	}

	/**
	 * @return list<array{ID: int, NAME: string}>
	 */
	public function getPage(string $search, int $limit): array
	{
		if ($limit <= 0 || !$this->isAvailable())
		{
			return [];
		}

		$filter = $this->getUsableFilter();
		if ($search !== '')
		{
			$filter['%NAME'] = $search;
		}

		$rows = TemplateTable::getList([
			'select' => ['ID', 'NAME'],
			'filter' => $filter,
			'order' => ['ID' => 'DESC'],
			'limit' => $limit,
		]);

		$page = [];
		while ($row = $rows->fetch())
		{
			$page[] = ['ID' => (int)$row['ID'], 'NAME' => (string)$row['NAME']];
		}

		return $page;
	}

	/**
	 * @return array<int, string>
	 */
	public function getTitles(array $ids): array
	{
		$ids = array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0);
		if (empty($ids) || !$this->isAvailable())
		{
			return [];
		}

		$rows = TemplateTable::getList([
			'select' => ['ID', 'NAME'],
			'filter' => ['@ID' => array_values(array_unique($ids))],
		]);

		$titles = [];
		while ($row = $rows->fetch())
		{
			$titles[(int)$row['ID']] = (string)$row['NAME'];
		}

		return $titles;
	}

	public function getUsableContent(int $id): ?string
	{
		if ($id <= 0 || !$this->isAvailable())
		{
			return null;
		}

		$row = TemplateTable::getList([
			'select' => ['CONTENT'],
			'filter' => ['=ID' => $id] + $this->getUsableFilter(),
			'limit' => 1,
		])->fetch();

		return $row ? (string)$row['CONTENT'] : null;
	}

	public function isUsable(int $id): bool
	{
		if ($id <= 0 || !$this->isAvailable())
		{
			return false;
		}

		return TemplateTable::getList([
			'select' => ['ID'],
			'filter' => ['=ID' => $id] + $this->getUsableFilter(),
			'limit' => 1,
		])->fetch() !== false;
	}

	private function canCheckRights(int $userId): bool
	{
		return $userId > 0 && $this->isAvailable();
	}

	private function getUsableFilter(): array
	{
		return [
			'=ACTIVE' => 'Y',
			'%CONTENT' => Engine::BLOCK_PLACE_ATTR,
		];
	}
}
