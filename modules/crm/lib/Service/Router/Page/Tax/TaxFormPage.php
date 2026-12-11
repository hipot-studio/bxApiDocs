<?php

declare(strict_types=1);

namespace Bitrix\Crm\Service\Router\Page\Tax;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\SettingsHub;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\AbstractPage;
use Bitrix\Crm\Service\Router\Component\Component;
use Bitrix\Crm\Service\Router\Contract;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorOptions;
use Bitrix\Crm\Service\Router\Dto\SidePanelAnchorRule;
use Bitrix\Crm\Service\Router\Enum\Scope;
use Bitrix\Crm\Service\Router\PageValidator\ModuleIncludedValidator;
use Bitrix\Crm\Service\Router\PageValidator\PermissionValidator;
use Bitrix\Crm\Service\Router\Route;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\Extension;

Loc::loadMessages(__FILE__);

final class TaxFormPage extends AbstractPage
{
	public const EDIT_PATH = 'crm/tax/edit/';
	public const SHOW_PATH = 'crm/tax/show/';

	protected ?bool $canUseFavoriteStar = false;

	public function __construct(HttpRequest $request, ?Scope $currentScope)
	{
		parent::__construct($request, $currentScope);

		$isVatMode = \CCrmTax::isVatMode();
		$id = $this->positiveId($request->getQuery($isVatMode ? 'vat_id' : 'tax_id'));
		$isShow = $this->isShowPage();
		$titleCode = match (true)
		{
			$isShow && $isVatMode => 'CRM_TAX_FORM_VAT_SHOW_TITLE',
			$isShow => 'CRM_TAX_FORM_DOCUMENT_SHOW_TITLE',
			$id > 0 && $isVatMode => 'CRM_TAX_FORM_VAT_EDIT_TITLE',
			$id > 0 => 'CRM_TAX_FORM_DOCUMENT_EDIT_TITLE',
			$isVatMode => 'CRM_TAX_FORM_VAT_ADD_TITLE',
			default => 'CRM_TAX_FORM_DOCUMENT_ADD_TITLE',
		};
		$this->title = Loc::getMessage($titleCode);
	}

	public function component(): Contract\Component
	{
		$isVatMode = \CCrmTax::isVatMode();
		$isShow = $this->isShowPage();
		$idParam = $isVatMode ? 'vat_id' : 'tax_id';
		$id = $this->positiveId($this->request->getQuery($idParam));
		$parameters = [
			'USE_TRUSTED_ID' => true,
			'SLIDER_SAVE_STATUS_KEY' => 'crmTaxGridSaved',
			($isVatMode ? 'VAT_ID' : 'TAX_ID') => $id,
		];

		return new Component(
			$isVatMode
				? ($isShow ? 'bitrix:crm.config.vat.show' : 'bitrix:crm.config.vat.edit')
				: ($isShow ? 'bitrix:crm.config.tax.show' : 'bitrix:crm.config.tax.edit'),
			$parameters,
		);
	}

	public static function routes(): array
	{
		return [
			(new Route('tax/edit/'))->setRelatedComponent('bitrix:crm.config.tax.edit'),
			(new Route('tax/show/'))->setRelatedComponent('bitrix:crm.config.tax.show'),
		];
	}

	public static function scopes(): array
	{
		return [Scope::Crm];
	}

	public static function getSidePanelAnchorRules(): array
	{
		if (!self::isActive())
		{
			return [];
		}

		return [
			(new SidePanelAnchorRule(['tax/edit/(?:\\?[^#]*)?$', 'tax/show/(?:\\?[^#]*)?$']))
				->scopes(self::scopes())
				->configureOptions(static function (SidePanelAnchorOptions $options): void {
					$options
						->setWidth(700)
						->setCacheable(false)
						->setAllowChangeHistory(false)
						->setData(['crmTaxGridSaved' => false])
					;
				}),
		];
	}

	public static function isActive(): bool
	{
		return Feature::enabled(SettingsHub::class);
	}

	protected function beforeRender(): void
	{
		if (!$this->isShowPage())
		{
			Extension::load('crm.tax-form-cancel');
		}
	}

	protected function getPageValidators(): array
	{
		return [
			...parent::getPageValidators(),
			new ModuleIncludedValidator('catalog'),
			new ModuleIncludedValidator('sale'),
			new ModuleIncludedValidator('currency'),
			new PermissionValidator(static fn (): bool =>
				Container::getInstance()->getUserPermissions()->isCrmAdmin()
				&& AccessController::getCurrent()->check(ActionDictionary::ACTION_VAT_EDIT)
			),
		];
	}

	private function positiveId(mixed $value): int
	{
		if ((!is_string($value) && !is_int($value)) || preg_match('/^[0-9]+$/D', (string)$value) !== 1)
		{
			return 0;
		}

		return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
	}

	private function isShowPage(): bool
	{
		$requestedPage = rtrim($this->request->getRequestedPage(), '/');

		return str_ends_with($requestedPage, '/show')
			|| str_ends_with($requestedPage, '/show/index.php');
	}
}
