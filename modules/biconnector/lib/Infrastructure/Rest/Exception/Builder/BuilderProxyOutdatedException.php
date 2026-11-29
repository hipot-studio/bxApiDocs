<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder;

class BuilderProxyOutdatedException extends BuilderInstanceOutdatedException
{
	protected function getMessagePhraseCode(): string
	{
		return 'BICONNECTOR_REST_BUILDER_EXCEPTION_PROXY_OUTDATED';
	}
}
