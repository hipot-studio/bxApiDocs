<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Ui\EntitySelector;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\AppApiNode;
use Bitrix\Vibecodeconnector\Public\Dto\Catalog\AppFilter;
use Bitrix\Vibecodeconnector\Public\Provider\CatalogProvider;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;

final class AppProvider extends BaseProvider
{
	public const ENTITY_ID = 'vibecodeconnector-app';
	public const DIALOG_CONTEXT = 'VIBECODECONNECTOR_APP';
	public const OPTION_REQUIRES_EXTERNAL_API = 'requiresExternalApi';

	public function __construct(array $options = [])
	{
		parent::__construct();

		$this->options = $options;
	}

	public function isAvailable(): bool
	{
		return $this->getUserId() > 0
			&& Loader::includeModule('vibecodeconnector')
			&& Feature::isEnabled(AppApiNode::class)
			&& ServiceLocator::getInstance()->get(AvailabilityService::class)->isReady()
		;
	}

	public function fillDialog(Dialog $dialog): void
	{
		foreach ($this->listApps() as $item)
		{
			$dialog->addRecentItem($item);
		}
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$searchQuery->setCacheable(false);

		$dialog->addItems($this->listApps($searchQuery->getQuery()));
	}

	public function getItems(array $ids): array
	{
		if (!$ids)
		{
			return [];
		}

		return $this->listApps(null, $ids);
	}

	private function listApps(?string $query = null, array $ids = []): array
	{
		$requiresExternalApi = (bool)$this->getOption(self::OPTION_REQUIRES_EXTERNAL_API, false);
		$apps = (new CatalogProvider())->listAccessibleToUser(
			$this->getUserId(),
			$query,
			limit: $ids ? count($ids) : 20,
			appFilter: new AppFilter($ids, $requiresExternalApi),
		);

		$items = [];
		foreach ($apps as $app)
		{
			$items[] = new Item([
				'id' => $app->id,
				'entityId' => self::ENTITY_ID,
				'title' => $app->title,
			]);
		}

		return $items;
	}

	private function getUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}
}
