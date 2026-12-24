<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Controller\License;

use Bitrix\Intranet\Public\Provider\CouponOptionsProvider;
use Bitrix\Intranet\Public\Service\Coupon\ActivationCommandFactory;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\ActionFilter\Scope;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

class Coupon extends Controller
{
	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	#[Rule\Scope(Scope::AJAX)]
	public function getOptionsAction(): AjaxJson
	{
		$options = (new CouponOptionsProvider())->getOptions();

		return $options === null
			? AjaxJson::createError(new ErrorCollection([
				new Error(Loc::getMessage('INTRANET_COUPON_UNAVAILABLE'), 'COUPON_OPTIONS_UNAVAILABLE'),
			]))
			: AjaxJson::createSuccess($options);
	}

	#[Rule\HttpMethod([HttpMethod::METHOD_POST])]
	#[Rule\Scope(Scope::AJAX)]
	public function activateAction(string $coupon): AjaxJson
	{
		$command = (new ActivationCommandFactory())->create($coupon);

		if ($command === null)
		{
			return AjaxJson::createError(new ErrorCollection([
				new Error(Loc::getMessage('INTRANET_COUPON_UNAVAILABLE'), 'COUPON_ACTIVATION_FAILED'),
			]));
		}

		$result = $command->run();

		if (!$result->isSuccess())
		{
			return AjaxJson::createError($result->getErrorCollection());
		}

		return AjaxJson::createSuccess($result->getData());
	}
}
