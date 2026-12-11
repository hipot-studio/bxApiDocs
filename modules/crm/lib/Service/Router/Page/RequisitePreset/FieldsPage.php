<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\RequisitePreset;

use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Routing\RoutingConfiguration;

final class FieldsPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.requisite.preset.fields';
	protected ?bool $canUseFavoriteStar = false;

	public function __construct(
		HttpRequest $request,
		?Scope $currentScope,
		private readonly int $presetId,
	)
	{
		parent::__construct($request, $currentScope);
	}

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME, [
			'PRESET_ID' => $this->presetId,
		]);
	}

	public static function routes(): array
	{
		return [
			(new Route('requisite-presets/fields/{presetId}/'))
				->setRelatedComponent(self::COMPONENT_NAME)
				->configure(static function (RoutingConfiguration $configuration): void {
					$configuration->where('presetId', '[1-9][0-9]*');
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
			(new SidePanelAnchorRule([
				'requisite-presets/fields/[1-9][0-9]*/?(?:\?.*)?$',
				'type/\?c=bitrix%3Acrm\.requisite\.preset\.fields'
					. '&cp%5BPRESET_ID%5D=[1-9][0-9]*(?:&|$)',
			]))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options
						->setCacheable(false)
						->setAllowChangeHistory(false)
						->setCustomLeftBoundary(0)
					;
				}),
		];
	}
}
