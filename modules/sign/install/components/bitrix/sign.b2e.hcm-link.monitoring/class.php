<?php
if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\HumanResources;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Trait\Components\NotAvailableStubTrait;

\Bitrix\Main\Loader::includeModule('sign');

/**
 * The page of the state of the exchange of KEDO with 1C.
 *
 * The permission of the monitoring is asked first and by itself: the summary tells about the exchange
 * of the whole portal, so no right a person has to their own documents opens this screen, and nothing
 * about the integration of the portal is told before that right is seen.
 *
 * The shape of the summary is not built here - it belongs to the presenter the reading action calls as
 * well, so the first drawing of the page and every refresh of it show one and the same thing. The page
 * carries no grid: the table of the companies and the block of the verdict are drawn by the extension
 * out of that one structure.
 */
class SignB2eHcmLinkMonitoringComponent extends \CBitrixComponent
{
	use NotAvailableStubTrait;

	protected AccessController $accessController;

	public function executeComponent(): void
	{
		if (!$this->prepareResult())
		{
			return;
		}

		$this->includeComponentTemplate();
	}

	/**
	 * Fills arResult with the summary of the exchange, or answers false where the page has nothing to
	 * draw: a person without the permission of the monitoring, and a portal the integration is closed
	 * on, whose table of zeros would read as a working exchange.
	 *
	 * The wrapper of sign answers for the module of the summary as well: its isAvailable() is false
	 * where humanresources is not installed, so the public service is reached only where it exists.
	 */
	protected function prepareResult(): bool
	{
		if (!Feature::instance()->isHcmLinkMonitoringEnabled())
		{
			$this->renderNotAvailableStub();

			return false;
		}

		if (!$this->getAccessController()->check(ActionDictionary::ACTION_B2E_HCM_LINK_MONITORING_READ))
		{
			showError('access denied');

			return false;
		}

		if (!Container::instance()->getHcmLinkService()->isAvailable())
		{
			$this->renderNotAvailableStub();

			return false;
		}

		$this->arResult['SUMMARY'] = Container::instance()->getHcmLinkMonitoringPresenter()->toArray(
			HumanResources\Public\Service\Container::getHcmLinkMonitoringService()->getSummary(),
		);

		return true;
	}

	private function getAccessController(): AccessController
	{
		$this->accessController ??= new AccessController((int)CurrentUser::get()->getId());

		return $this->accessController;
	}
}
