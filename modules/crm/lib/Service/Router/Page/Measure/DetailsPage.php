<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\Measure;

use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Component\SidePanelWrapper;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\PageValidator\ScopeAvailabilityValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Crm\V2\Internal\Access\Measure\MeasureAccess;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Routing\RoutingConfiguration;

final class DetailsPage extends AbstractPage
{
	private const COMPONENT_NAME = 'bitrix:crm.config.measure.form';

	public function __construct(
		HttpRequest $request,
		?Scope $currentScope,
		private readonly ?string $measureId = null,
	)
	{
		parent::__construct($request, $currentScope);
		$titleKey = match (true) {
			$measureId === '0' => 'CRM_MEASURE_DETAILS_PAGE_TITLE_CREATE',
			self::isValidEditId($measureId) => 'CRM_MEASURE_DETAILS_PAGE_TITLE_EDIT',
			default => 'CRM_MEASURE_DETAILS_PAGE_TITLE',
		};
		$this->title = Loc::getMessage($titleKey);
		$this->canUseFavoriteStar = false;
	}

	public function component(): Contract\Component
	{
		return new Component(self::COMPONENT_NAME, parameters: ['measureId' => $this->measureId]);
	}

	public static function routes(): array
	{
		return [
			(new Route('measure/edit/{measureId}/'))
				->setRelatedComponent(self::COMPONENT_NAME)
				->configure(static function (RoutingConfiguration $configuration): void {
					$configuration->where('measureId', '[^/]+');
				})
			,
			new Route('measure/edit/'),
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
				'measure/edit/(?:[^/?]+/?)?(?:\\?.*)?$',
			]))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options->setWidth(760)->setCacheable(false);
				})
			,
		];
	}

	protected function getPageValidators(): array
	{
		return [
			new ScopeAvailabilityValidator(Scope::Crm),
			new PermissionValidator(static function (): bool {
				try
				{
					return (new MeasureAccess())->canEdit();
				}
				catch (LoaderException)
				{
					return false;
				}
			}),
		];
	}

	protected function configureSidePanel(SidePanelWrapper $sidePanel): void
	{
		$sidePanel->isUsePadding = false;
		$sidePanel->isUseBackgroundContent = false;
		$sidePanel->isPlainView = false;
		$sidePanel->pageModeBackUrl = Container::getInstance()->getRouter()->getMeasureGridUrl()->getUri();
	}

	private static function isValidEditId(?string $measureId): bool
	{
		if ($measureId === null || preg_match('/^[1-9][0-9]*$/D', $measureId) !== 1)
		{
			return false;
		}

		$max = (string)PHP_INT_MAX;

		return strlen($measureId) < strlen($max)
			|| (strlen($measureId) === strlen($max) && strcmp($measureId, $max) <= 0)
		;
	}
}
