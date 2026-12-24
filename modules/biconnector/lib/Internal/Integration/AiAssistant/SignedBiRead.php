<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant;

use Bitrix\AiAssistant\Rest\SignedUserRequestContext;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

final class SignedBiRead
{
	public static function isPrivateRestRequest(): bool
	{
		return method_exists(SignedUserRequestContext::class, 'isPrivateChatRead')
			&& SignedUserRequestContext::isPrivateChatRead()
		;
	}

	public static function bindRestResult(mixed $response): bool
	{
		return !($response instanceof ArrayResponse)
			|| !method_exists(SignedUserRequestContext::class, 'bindPrivateReadResult')
			|| SignedUserRequestContext::bindPrivateReadResult()
		;
	}
}
