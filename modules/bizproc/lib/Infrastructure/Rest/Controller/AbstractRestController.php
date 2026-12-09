<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Controller;

use Bitrix\Bizproc\Infrastructure\Rest\Service\TariffGate;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Action;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\FeatureNotAvailableOnCurrentPlanException;

abstract class AbstractRestController extends RestController
{
	/**
	 * The common gate of every action (REST, batch, MCP): the tariff first, then the feature flag.
	 * Runs before the pre-filters and before the action arguments are bound, so neither the request
	 * nor the JSON body nor the access rights are read here.
	 *
	 * @throws FeatureNotAvailableOnCurrentPlanException
	 */
	protected function processBeforeAction(Action $action): bool
	{
		/** @var TariffGate $tariffGate */
		$tariffGate = ServiceLocator::getInstance()->get(TariffGate::SERVICE_ID);
		if (!$tariffGate->isAvailable())
		{
			throw new FeatureNotAvailableOnCurrentPlanException();
		}

		$this->checkFeature();

		return parent::processBeforeAction($action);
	}

	/**
	 * Throws a REST exception when the feature of the controller is turned off.
	 */
	abstract protected function checkFeature(): void;
}
