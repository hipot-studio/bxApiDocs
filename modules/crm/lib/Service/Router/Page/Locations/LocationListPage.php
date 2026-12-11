<?php

namespace Bitrix\Crm\Service\Router\Page\Locations;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Component\SidePanelWrapper;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\LocationProValidator;
use Bitrix\Crm\Service\Router\PageValidator\ModuleIncludedValidator;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\Grid\Context;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;

final class LocationListPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.config.locations.list.v2';

	protected ?bool $canUseFavoriteStar = false;

	public function __construct(HttpRequest $request, ?Scope $currentScope)
	{
		parent::__construct($request, $currentScope);

		Loc::loadMessages(__FILE__);
		$this->title = Loc::getMessage('CRM_LOCATION_LIST_PAGE_TITLE');
	}

	public function component(): Contract\Component
	{
		\CAllCrmInvoice::installExternalEntities();
		$parentId = $this->request->getQuery('PARENT_ID');
		$fromRequest = $parentId !== null && !Context::isInternalRequest();

		return new Component(self::COMPONENT_NAME, [
			'PARENT_ID' => $fromRequest ? max(0, (int)$parentId) : 0,
			'PARENT_ID_FROM_REQUEST' => $fromRequest ? 'Y' : 'N',
		]);
	}

	public static function routes(): array
	{
		return [(new Route('locations/'))->setRelatedComponent('crm.config.locations.list.v2')];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('locations/?(?:\\?.*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setCacheable(false)->setCustomLeftBoundary(0);
				}),
		];
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new PermissionValidator(static fn (): bool => Container::getInstance()->getUserPermissions()->isCrmAdmin()),
			new ModuleIncludedValidator('currency'),
			new ModuleIncludedValidator('catalog'),
			new ModuleIncludedValidator('sale'),
			new LocationProValidator(),
		];
	}

	protected function beforeRender(): void
	{
		global $APPLICATION;
		$APPLICATION->ShowViewContent('crm-grid-filter');
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isUsePadding = false;
	}
}
