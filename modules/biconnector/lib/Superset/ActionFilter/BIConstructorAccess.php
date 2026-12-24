<?php

namespace Bitrix\BIConnector\Superset\ActionFilter;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class BIConstructorAccess extends Base
{
	// Consumed by the biconnectormobile dashboard-list screen (detectNoAccessCode) to pick the "no access" screen text.
	public const ERROR_INSUFFICIENT_TARIFF = 'INSUFFICIENT_TARIFF';
	public const ERROR_TOOL_DISABLED = 'TOOL_DISABLED';
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';

	public const RIGHTS_TARIFF_LIMIT_CODE = 'limit_crm_BI_constructor_access_permissions';

	private bool $restOnly = false;

	/**
	 * @param bool $requireRightsTariff Refuse the plans that have BI Builder but not the BI rights feature.
	 *   A call in the REST scope always needs that feature.
	 */
	public function __construct(private readonly bool $requireRightsTariff = false)
	{
		parent::__construct();
	}

	/**
	 * For the actions that have no access filter: passes any call outside the REST scope, and in the REST scope
	 * checks only the plan (BI Builder, then the BI rights feature). The tool and the rights stay with the action.
	 */
	public static function restOnly(): self
	{
		$filter = new self();
		$filter->restOnly = true;

		return $filter;
	}

	public function onBeforeAction(Event $event): ?EventResult
	{
		$isRestCall = $this->isRestCall();
		if ($this->restOnly && !$isRestCall)
		{
			return null;
		}

		$requireRightsTariff = $this->requireRightsTariff || $isRestCall;
		$result = $this->restOnly
			? $this->checkTariff($requireRightsTariff)
			: $this->checkWith(AccessController::getCurrent(), $requireRightsTariff);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return new EventResult(EventResult::ERROR, null, null, $this);
		}

		return null;
	}

	public function check(int $userId): Result
	{
		return $this->checkWith(AccessController::getInstance($userId), $this->requireRightsTariff);
	}

	private function isRestCall(): bool
	{
		return $this->getAction()?->getController()->getScope() === Controller::SCOPE_REST;
	}

	private function checkWith(AccessController $access, bool $requireRightsTariff): Result
	{
		$result = $this->checkTariff($requireRightsTariff);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if (Loader::includeModule('intranet') && !ToolsManager::getInstance()->checkAvailabilityByToolId('crm_bi'))
		{
			return $result->addError(new UserFacingError(
				Loc::getMessage('BIC_ACTION_FILTER_TOOL_DISABLED'),
				self::ERROR_TOOL_DISABLED,
			));
		}

		if (!$access->check(ActionDictionary::ACTION_BIC_ACCESS))
		{
			return $result->addError(new UserFacingError(
				Loc::getMessage('BIC_ACTION_FILTER_ACCESS_DENIED'),
				self::ERROR_ACCESS_DENIED,
			));
		}

		return $result;
	}

	private function checkTariff(bool $requireRightsTariff): Result
	{
		$result = new Result();
		if (!Feature::isBuilderEnabled())
		{
			return $result->addError(new UserFacingError(
				Loc::getMessage('BIC_ACTION_FILTER_FEATURE_UNAVAILABLE'),
				self::ERROR_INSUFFICIENT_TARIFF,
			));
		}

		if ($requireRightsTariff && !Feature::isBiBuilderRightsEnabled())
		{
			return $result->addError($this->createRightsTariffError());
		}

		return $result;
	}

	/**
	 * The refusal text of the plan without BI rights, for the paths that refuse it without this filter.
	 */
	public static function getRightsTariffMessage(): string
	{
		return (string)Loc::getMessage('BIC_ACTION_FILTER_RIGHTS_TARIFF_REQUIRED');
	}

	private function createRightsTariffError(): UserFacingError
	{
		return new UserFacingError(
			self::getRightsTariffMessage(),
			self::ERROR_INSUFFICIENT_TARIFF,
			['limitCode' => self::RIGHTS_TARIFF_LIMIT_CODE],
		);
	}
}
