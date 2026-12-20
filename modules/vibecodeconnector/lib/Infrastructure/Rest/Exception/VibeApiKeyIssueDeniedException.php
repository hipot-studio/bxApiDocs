<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class VibeApiKeyIssueDeniedException extends RestException implements SkipWriteToLogException
{
	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;

	public function __construct(private readonly string $vibeCode)
	{
		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return 'VIBECODECONNECTOR_VIBE_API_KEY_ISSUE_DENIED';
	}

	public function output(?string $responseLanguage = null): array
	{
		return [...parent::output($responseLanguage), 'vibeCode' => $this->vibeCode];
	}

	protected function getMessagePhraseCode(): string
	{
		return 'VIBECODECONNECTOR_REST_VIBE_API_KEY_ISSUE_DENIED';
	}
}
