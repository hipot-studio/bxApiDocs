<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class VibeUserNotFoundException extends RestException implements SkipWriteToLogException
{
	protected const STATUS = \CRestServer::STATUS_NOT_FOUND;

	public function __construct(private readonly string $profileUrl)
	{
		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return 'VIBECODECONNECTOR_VIBE_USER_NOT_FOUND';
	}

	public function output(?string $responseLanguage = null): array
	{
		return [...parent::output($responseLanguage), 'profileUrl' => $this->profileUrl];
	}

	protected function getMessagePhraseCode(): string
	{
		return 'VIBECODECONNECTOR_REST_VIBE_USER_NOT_FOUND';
	}
}
