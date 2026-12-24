<?php

namespace Bitrix\BIConnector\Integration\UI\EntitySelector;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\ExternalSource;
use Bitrix\BIConnector\ExternalSource\Internal\EO_ExternalSource;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalSourceTable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\UI\EntitySelector\BaseProvider;
use Bitrix\UI\EntitySelector\Dialog;
use Bitrix\UI\EntitySelector\EntityError;
use Bitrix\UI\EntitySelector\Item;
use Bitrix\UI\EntitySelector\SearchQuery;

class ExternalTableProvider extends BaseProvider
{
	public const ENTITY_ID = 'biconnector-external-table';

	private ?EO_ExternalSource $externalSource;

	public function __construct(array $options = [], private readonly ?ExternalSource\RemoteTableCatalog $catalog = null)
	{
		parent::__construct();

		$connectionId = (int)($options['connectionId'] ?? 0);
		if ($connectionId)
		{
			$this->externalSource = ExternalSourceTable::getById($connectionId)->fetchObject();
		}
	}

	public function isAvailable(): bool
	{
		global $USER;

		return
			is_object($USER)
			&& $USER->isAuthorized()
			&& AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_ACCESS)
			&& AccessController::getCurrent()->check(ActionDictionary::ACTION_BIC_EXTERNAL_DASHBOARD_CONFIG)
		;
	}

	public function fillDialog(Dialog $dialog): void
	{
		$dialog->addItems($this->getItems([]));
	}

	public function doSearch(SearchQuery $searchQuery, Dialog $dialog): void
	{
		$searchQuery->setCacheable(false);
		$query = $searchQuery->getQuery();

		$filter = [
			'searchString' => $query,
		];
		$items = $this->getElements($filter, $dialog);

		$dialog->addItems($items);
	}

	private function getElements(array $filter, Dialog $dialog): array
	{
		$result = [];
		$searchString = $filter['searchString'];

		if (!$this->externalSource)
		{
			$dialog->addError(
				new EntityError(
					self::ENTITY_ID,
					Loc::getMessage('EXTERNAL_TABLE_PROVIDER_EMPTY_EXTERNAL_SOURCE')
				)
			);

			return [];
		}

		$type = ExternalSource\Type::tryFrom($this->externalSource->getType());
		if (!$type)
		{
			$dialog->addError(
				new EntityError(
					self::ENTITY_ID,
					Loc::getMessage('EXTERNAL_TABLE_PROVIDER_UNKNOWN_TYPE_EXTERNAL_SOURCE')
				)
			);

			return [];
		}

		$queryResult = ($this->catalog ?? new ExternalSource\RemoteTableCatalog())->search(
			(int)CurrentUser::get()->getId(),
			$type,
			$this->externalSource->getId(),
			$searchString,
		);
		if (!$queryResult->isSuccess())
		{
			foreach ($queryResult->getErrors() as $error)
			{
				$dialog->addError(new EntityError(self::ENTITY_ID, $error->getMessage(), $error->getCode()));
			}

			return [];
		}

		foreach ($queryResult->getData() as $table)
		{
			$result[] = $this->makeItem($table);
		}

		return $result;
	}

	public function getItems(array $ids): array
	{
		return [];
	}

	private function makeItem(array $data): Item
	{
		$itemParams = [
			'id' => $data['ID'],
			'entityId' => self::ENTITY_ID,
			'title' => $data['TITLE'],
			'tabs' => 'tables',
			'customData' => [
				'description' => $data['DESCRIPTION'],
				'datasetName' => $data['DATASET_NAME'],
			],
		];

		return new Item($itemParams);
	}
}
