<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Sender;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;

final class EmailTemplateProvider extends BaseProvider
{
	public const ENTITY_ID = EmailTemplateRepository::SELECTOR_ENTITY_ID;
	public const PAGE_SIZE = 50;

	private EmailTemplateRepository $repository;

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->repository = new EmailTemplateRepository();
	}

	public function isAvailable(): bool
	{
		return $this->repository->isAvailable();
	}

	public function fillDialog(Dialog $dialog): void
	{
		if (!$this->canCurrentUserView())
		{
			return;
		}

		foreach ($this->makeItems($this->repository->getPage('', self::PAGE_SIZE)) as $index => $item)
		{
			$item->setSort($index);
			$dialog->addRecentItem($item);
		}
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		if (!$this->canCurrentUserView())
		{
			return;
		}

		$page = $this->repository->getPage($searchQuery->getQuery(), self::PAGE_SIZE);
		if (count($page) >= self::PAGE_SIZE)
		{
			$searchQuery->setCacheable(false);
		}

		$dialog->addItems($this->makeItems($page));
	}

	public function getItems(array $ids): array
	{
		if (!$this->canCurrentUserView())
		{
			return [];
		}

		$titles = $this->repository->getTitles($ids);

		return array_map(
			static fn(int $id, string $title): Item => self::makeItem($id, $title),
			array_keys($titles),
			$titles,
		);
	}

	private function canCurrentUserView(): bool
	{
		return $this->repository->canView((int)CurrentUser::get()->getId());
	}

	/**
	 * @param list<array{ID: int, NAME: string}> $page
	 * @return Item[]
	 */
	private function makeItems(array $page): array
	{
		return array_map(static fn(array $row): Item => self::makeItem($row['ID'], $row['NAME']), $page);
	}

	private static function makeItem(int $id, string $title): Item
	{
		return new Item([
			'id' => $id,
			'entityId' => self::ENTITY_ID,
			'title' => $title,
		]);
	}
}
