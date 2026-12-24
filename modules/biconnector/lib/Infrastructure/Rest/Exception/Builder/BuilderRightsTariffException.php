<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder;

use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;

/**
 * The plan has BI Builder but no BI rights, see BuilderRestAvailabilityCheck. The code is the one of BI Builder
 * switched off on the plan, while the message names the plan that opens the REST API.
 */
class BuilderRightsTariffException extends BuilderRestException
{
	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;

	public function getFailureCode(): FailureCode
	{
		return FailureCode::FeatureDisabled;
	}

	protected function getMessagePhraseCode(): string
	{
		return 'BICONNECTOR_REST_BUILDER_EXCEPTION_RIGHTS_TARIFF';
	}
}
