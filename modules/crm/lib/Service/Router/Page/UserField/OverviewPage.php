<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\UserField;

use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Component\SidePanelWrapper;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\UserField\UserFieldAccess;

final class OverviewPage extends AbstractPage
{
	protected ?bool $canUseFavoriteStar = false;

	private const COMPONENT = 'bitrix:crm.field.types.table';

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT);
	}

	public static function routes(): array
	{
		return [(new Route('userfield/overview/'))->setRelatedComponent(self::COMPONENT)];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		return [
			(new SidePanelAnchorRule('userfield/overview/(?:\\?[^#]*)?$'))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setWidth(720)->setCacheable(false)->setAllowChangeHistory(false);
				}),
		];
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isUsePadding = false;
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new PermissionValidator(static fn (): bool => UserFieldAccess::getInstance('crm')->canReadWithFilter([])),
		];
	}
}
