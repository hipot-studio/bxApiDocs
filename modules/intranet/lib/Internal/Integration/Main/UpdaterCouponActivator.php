<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Main;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use CUpdateClient;

class UpdaterCouponActivator
{
	public function activate(string $coupon): Result
	{
		$error = '';
		$success = CUpdateClient::ActivateCoupon(
			$coupon,
			$error,
			LANGUAGE_ID,
			Option::get('main', 'stable_versions_only', 'Y'),
		);
		$result = new Result();

		if (!$success)
		{
			$result->addError(new Error($this->getFailureMessage($error), 'COUPON_ACTIVATION_FAILED'));
		}

		return $result;
	}

	private function getFailureMessage(string $error): string
	{
		$connectionError = GetMessage('SUPP_GHTTP_ER');

		if (
			preg_match('/^\[(?:GNSU02|UPSD0[123])\] /', $error) === 1
			|| (is_string($connectionError) && $connectionError !== '' && str_starts_with($error, $connectionError . ':'))
		)
		{
			return Loc::getMessage('INTRANET_COUPON_UPDATE_SERVER_RESPONSE_ERROR');
		}

		if (preg_match('/^\[(?:RV01|Ux09|Ux11|Ux15|UGL0[012])\] /', $error) === 1)
		{
			return Loc::getMessage('INTRANET_COUPON_ACTIVATION_FAILED');
		}

		$message = strip_tags(html_entity_decode($error, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$message = preg_replace('/(^|\.\s+)\[[A-Za-z0-9_-]+\]\s*/', '$1', $message);
		$message = trim($message);

		return trim($message, '.') !== '' ? $message : Loc::getMessage('INTRANET_COUPON_ACTIVATION_FAILED');
	}
}
