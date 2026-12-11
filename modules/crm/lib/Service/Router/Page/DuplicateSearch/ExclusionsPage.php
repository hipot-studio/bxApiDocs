<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\DuplicateSearch;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Crm\V2\Infrastructure\Component\DuplicateSearch\ExclusionGrid;
use Bitrix\Crm\V2\Internal\Access\Duplicate\DuplicateSearchAccess;
use Bitrix\Crm\V2\Internal\Access\Duplicate\SearchAccess;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchema;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\UI\Filter\Options as FilterOptions;
use Bitrix\UI\Toolbar\Facade\Toolbar;

final class ExclusionsPage extends AbstractPage
{
	private const GRID_ID = 'CRM_DUPLICATE_SEARCH_EXCLUSIONS';
	private const FILTER_ID = 'CRM_DUPLICATE_SEARCH_EXCLUSIONS_FILTER';
	private ?ExclusionGrid $grid = null;

	public function __construct(
		HttpRequest $request,
		?Scope $currentScope,
		private readonly DuplicateSearchAccess $duplicateSearchAccess = new DuplicateSearchAccess(),
	)
	{
		parent::__construct($request, $currentScope);
		Loc::loadMessages(__FILE__);
		$this->title = Loc::getMessage('CRM_DUPLICATE_SEARCH_EXCLUSIONS_TITLE');
		$this->canUseFavoriteStar = false;
	}

	public function component(): Contract\Component
	{
		$grid = $this->getGrid();

		return new Component('bitrix:main.ui.grid', $grid->getComponentParams([
			'GRID_ID' => $grid->getId(),
			'ALLOW_COLUMNS_SORT' => true,
		]));
	}

	private function getGrid(): ExclusionGrid
	{
		if ($this->grid !== null)
		{
			return $this->grid;
		}

		$typeId = (int)$this->request->getQuery('entityTypeId');
		$userId = Container::getInstance()->getContext()->getUserId();
		$filterId = self::FILTER_ID . '_' . $typeId;
		$filterFields = $this->getFilterFields();
		$filterOptions = new FilterOptions($filterId);
		$this->grid = new ExclusionGrid(
			new Settings(['ID' => self::GRID_ID . '_' . $typeId]),
			$userId,
			$typeId,
			[
				'ID' => (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_EXCLUSIONS_ID_FILTER'),
				'TITLE' => (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_EXCLUSIONS_NAME_FILTER'),
				'RESTORE' => (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_EXCLUSIONS_RESTORE'),
			],
			$this->getSearchString($filterOptions),
			$filterOptions->getFilter($filterFields),
		);
		$this->grid->processRequest();

		return $this->grid;
	}

	public static function routes(): array
	{
		return [new Route('duplicate-search/exclusions/')];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('duplicate-search/exclusions/'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setCustomLeftBoundary(0)->setCacheable(false)->setAllowChangeHistory(false);
				})
		];
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new PermissionValidator(function (): bool {
				$typeId = (int)$this->request->getQuery('entityTypeId');
				$userId = Container::getInstance()->getContext()->getUserId();

				return $userId > 0
					&& (new SearchStorageSchema())->isTypeAvailable($typeId)
					&& $this->duplicateSearchAccess->isAvailable($typeId, $userId);
			}),
		];
	}

	protected function beforeRender(): void
	{
		Extension::load('crm.duplicate-search');
		Toolbar::deleteFavoriteStar();
		$typeId = (int)$this->request->getQuery('entityTypeId');
		$gridId = self::GRID_ID . '_' . $typeId;
		Toolbar::addFilter([
			'GRID_ID' => $gridId,
			'FILTER_ID' => self::FILTER_ID . '_' . $typeId,
			'FILTER' => $this->getFilterFields(),
			'FILTER_PRESETS' => [],
			'ENABLE_LABEL' => true,
			'CONFIG' => [
				'AUTOFOCUS' => false,
			],
		]);
	}

	private function getFilterFields(): array
	{
		return [
			[
				'id' => 'ID',
				'name' => (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_EXCLUSIONS_ID_FILTER'),
				'type' => 'string',
				'default' => true,
			],
			[
				'id' => 'TITLE',
				'name' => (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_EXCLUSIONS_NAME_FILTER'),
				'type' => 'string',
				'default' => true,
			],
		];
	}

	private function getSearchString(FilterOptions $filterOptions): string
	{
		$search = $this->request->getPost('FIND') ?? $this->request->getQuery('FIND');
		if (is_string($search))
		{
			return $search;
		}

		return $filterOptions->getSearchString();
	}
}
