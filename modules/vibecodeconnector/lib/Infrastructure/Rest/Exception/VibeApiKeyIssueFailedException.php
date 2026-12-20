<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\Internal\InternalException;

final class VibeApiKeyIssueFailedException extends InternalException
{
	public function getRegistryCode(): string
	{
		return 'VIBECODECONNECTOR_VIBE_API_KEY_ISSUE_FAILED';
	}

	protected function getMessagePhraseCode(): string
	{
		return 'VIBECODECONNECTOR_REST_VIBE_API_KEY_ISSUE_FAILED';
	}
}
