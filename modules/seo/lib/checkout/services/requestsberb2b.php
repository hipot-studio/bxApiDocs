<?php

namespace Bitrix\Seo\Checkout\Services;

use Bitrix\Seo\Checkout\Request;
use Bitrix\Seo\Engine\Bitrix as EngineBitrix;

/**
 * Calls checkout.sberb2b.* methods of seoproxy; the proxy holds the platform certificate and client tokens.
 */
class RequestSberb2b extends Request
{
	public const TYPE_CODE = 'sberb2b';

	public function query(array $params = [])
	{
		if (empty($params['methodName']))
		{
			return false;
		}

		$engine = new EngineBitrix();
		if (!$engine->isRegistered())
		{
			return false;
		}

		$engineInterface = $engine->getInterface();
		if (!$engineInterface)
		{
			return false;
		}

		$response = $engineInterface->getTransport()->call(
			'checkout.sberb2b.' . $params['methodName'],
			$params['parameters'] ?? [],
		);

		return $response['result']['RESULT'] ?? [];
	}
}
