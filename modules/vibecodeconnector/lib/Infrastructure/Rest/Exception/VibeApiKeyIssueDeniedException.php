<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception;

use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\SkipWriteToLogException;

final class VibeApiKeyIssueDeniedException extends RestException implements SkipWriteToLogException
{
	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;

	public function __construct(
		private readonly string $vibeErrorCode,
		private readonly ?string $userMessage,
		private readonly ?string $url,
		private readonly ?string $sliderCode,
	)
	{
		parent::__construct();
	}

	public function getRegistryCode(): string
	{
		return 'VIBECODECONNECTOR_VIBE_API_KEY_ISSUE_DENIED';
	}

	public function output(?string $responseLanguage = null): array
	{
		return [
			...parent::output($responseLanguage),
			'customData' => [
				'vibeErrorCode' => $this->vibeErrorCode,
				'sliderCode' => $this->sliderCode,
				'url' => $this->url,
			],
		];
	}

	protected function getLocalMessage(string $languageCode): string
	{
		return $this->userMessage ?? parent::getLocalMessage($languageCode);
	}

	protected function getMessagePhraseCode(): string
	{
		return 'VIBECODECONNECTOR_REST_VIBE_API_KEY_ISSUE_DENIED';
	}
}
