<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Rest\Controller;

use Bitrix\Main;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception\VibeApiKeyIssueDeniedException;
use Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception\VibeApiKeyIssueFailedException;
use Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception\VibeApiKeyRateLimitedException;
use Bitrix\Vibecodeconnector\Infrastructure\Rest\Exception\VibeUserNotFoundException;
use Bitrix\Vibecodeconnector\Public\Command\VibeApiKey\IssueVibeApiKeyCommand;
use Bitrix\Vibecodeconnector\Public\Provider\PurchasePromoterProvider;
use Bitrix\Vibecodeconnector\Public\Provider\VibecodeUrlProvider;

final class VibeApiKey extends RestController
{
	private const BGPT_AUTH_TYPE = 'aiassistant_signed_user';
	private const BGPT_CONSUMER = 'bgpt';

	#[Description('Issues a Vibe API key of the current user for BGPT')]
	public function issueForBgptAction(#[\SensitiveParameter] string $rejectedApiKey = ''): ArrayResponse
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if ($this->getServer()?->getAuthType() !== self::BGPT_AUTH_TYPE || $userId <= 0)
		{
			throw new AccessDeniedException();
		}

		$result = (new IssueVibeApiKeyCommand($userId, self::BGPT_CONSUMER, $rejectedApiKey))->run();
		if ($result->isSuccess())
		{
			return new ArrayResponse($result->getData());
		}

		$error = $result->getErrors()[0];
		$code = (string)$error->getCode();
		throw match ($code)
		{
			'MEMBER_NOT_FOUND' => new VibeUserNotFoundException($this->getProfileUrl($userId)),
			'RATE_LIMITED' => new VibeApiKeyRateLimitedException(
				(int)($error->getCustomData()['retryAfterSeconds'] ?? 0),
			),
			'VIBE_UNAVAILABLE',
			'LOCK_TIMEOUT',
			'PROTOCOL_ERROR',
			'MALFORMED_REQUEST',
			'INVALID_PAYLOAD',
			'REPLAY_REJECTED',
			'CONSUMER_NOT_SUPPORTED',
			'UPSTREAM_UNAVAILABLE',
			'INVALID_RESPONSE' => new VibeApiKeyIssueFailedException(new Main\SystemException(
				'Vibe API key issue failed: ' . implode(', ', array_map(
					static fn(Main\Error $error): string => (string)$error->getCode(),
					$result->getErrors(),
				)),
			)),
			default => new VibeApiKeyIssueDeniedException(
				$code,
				$error->getCustomData()['userMessage'] ?? null,
				$error->getCustomData()['upgradeUrl'] ?? null,
				(new PurchasePromoterProvider())->getCode($code),
			),
		};
	}

	private function getProfileUrl(int $userId): string
	{
		$url = (new VibecodeUrlProvider())->getDashboardUrl($userId);

		return str_starts_with($url, '/') ? Main\Engine\UrlManager::getInstance()->getHostUrl() . $url : $url;
	}
}
