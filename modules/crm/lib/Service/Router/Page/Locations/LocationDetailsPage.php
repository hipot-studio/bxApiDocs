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
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Routing\RoutingConfiguration;

final class LocationDetailsPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.settings.location.details';

	public function __construct(
		HttpRequest $request,
		?Scope $currentScope,
		private readonly ?int $id = null,
	)
	{
		parent::__construct($request, $currentScope);
	}

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME, [
			'ID' => $this->id,
			'PARENT_ID' => $this->id === null ? $this->request->getQuery('PARENT_ID') : null,
		]);
	}

	public static function routes(): array
	{
		return [
			new Route('locations/add/'),
			(new Route('locations/edit/{id}/'))
				->setRelatedComponent(self::COMPONENT_NAME)
				->configure(static function (RoutingConfiguration $configuration): void {
					$configuration->where('id', '[1-9][0-9]*');
				}),
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('locations/(?:add|edit/[1-9][0-9]*)/?(?:\\?.*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setCacheable(false)->setAllowChangeHistory(false)->setWidth(922);
				}),
		];
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new PermissionValidator(static fn (): bool => Container::getInstance()->getUserPermissions()->isCrmAdmin()),
			new LocationProValidator(),
		];
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isPlainView = true;
		$sidePanel->isUsePadding = false;
		$sidePanel->isUseToolbar = false;
		$sidePanel->isHideToolbar = true;
	}
}
