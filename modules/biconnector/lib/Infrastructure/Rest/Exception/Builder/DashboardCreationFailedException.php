<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder;

final class DashboardCreationFailedException extends DomainRuleException
{
	protected function getMessagePhraseCode(): string
	{
		return 'BICONNECTOR_REST_BUILDER_EXCEPTION_DASHBOARD_CREATION_FAILED';
	}
}
