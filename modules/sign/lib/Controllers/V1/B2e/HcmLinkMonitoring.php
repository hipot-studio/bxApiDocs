<?php

namespace Bitrix\Sign\Controllers\V1\B2e;

use Bitrix\HumanResources;
use Bitrix\Main\Loader;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Attribute;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Engine\Controller;

/**
 * The state of the exchange of KEDO with 1C, company by company: what the page of the monitoring
 * shows and what its refresh button asks for.
 *
 * Reading only, and gated by the permission of the monitoring alone: the summary tells about the
 * exchange of the whole portal, so the rights a person has to their own documents and templates say
 * nothing about whether they may see it. The attribute hands the check to the prefilter of the module,
 * so a refusal happens before the body of the action and no summary is ever collected for it.
 *
 * The shape of the answer is not built here: it belongs to the presenter, which the page of the
 * monitoring calls as well, so the first drawing of the screen and its every refresh agree.
 */
final class HcmLinkMonitoring extends Controller
{
	#[Attribute\ActionAccess(ActionDictionary::ACTION_B2E_HCM_LINK_MONITORING_READ)]
	public function getSummaryAction(): array
	{
		// The action is reachable on its own, so the feature flag is asked here as well and not only
		// where the menu item and the page are drawn.
		if (!Feature::instance()->isHcmLinkMonitoringEnabled())
		{
			$this->addAccessDeniedError();

			return [];
		}

		// The summary lives in humanresources, so the module is checked right where its code is
		// first reached. An integration closed on the portal has no exchange to tell about at all,
		// and an empty answer would read as a working one.
		if (!Loader::includeModule('humanresources') || !$this->container->getHcmLinkService()->isAvailable())
		{
			$this->addAccessDeniedError();

			return [];
		}

		return $this->container->getHcmLinkMonitoringPresenter()->toArray(
			HumanResources\Public\Service\Container::getHcmLinkMonitoringService()->getSummary(),
		);
	}
}
