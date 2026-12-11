<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Tracking;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;
use CRestServer;

/**
 * The tariff of the portal does not include the call tracking, so the phone numbers and the email addresses of the
 * pool are not distributed among the sources. Nothing is written; the pool itself stays available.
 */
final class TrackingCallTariffRestrictedException extends RestException implements SkipWriteToLogException
{
	public const CODE = 'CRM_TRACKING_CALL_TARIFF_RESTRICTED';

	protected const STATUS = CRestServer::STATUS_PAYMENT_REQUIRED;

	public function getRegistryCode(): string
	{
		return self::CODE;
	}

	protected function getMessagePhraseCode(): string
	{
		return 'CRM_V2_REST_TRACKING_CALL_TARIFF_RESTRICTED';
	}
}
