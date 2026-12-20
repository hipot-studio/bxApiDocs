<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class VibeApiKeyRateLimitedException extends RestException implements SkipWriteToLogException
{
	protected const STATUS = \CRestServer::STATUS_TO_MANY_REQUESTS;

	public function __construct(private readonly int $retryAfterSeconds)
	{
		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return 'VIBECODECONNECTOR_VIBE_API_KEY_RATE_LIMITED';
	}

	public function output(?string $responseLanguage = null): array
	{
		return [...parent::output($responseLanguage), 'retryAfterSeconds' => $this->retryAfterSeconds];
	}

	protected function getMessagePhraseCode(): string
	{
		return 'VIBECODECONNECTOR_REST_VIBE_API_KEY_RATE_LIMITED';
	}
}
