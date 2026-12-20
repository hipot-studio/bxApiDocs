<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\VibeApiKey;

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Entity\VibeApiKey\VibeApiKey;
use Bitrix\Vibecodeconnector\Internal\Repository\VibeApiKey\VibeApiKeyRepository;
use Bitrix\Vibecodeconnector\Internal\Service\VibeApiKey\Vibecode\VibeApiKeyClient;

final class IssueVibeApiKeyCommandHandler
{
	private const LOCK_TIMEOUT = 15;

	public function __invoke(IssueVibeApiKeyCommand $command): Result
	{
		$connection = Application::getConnection();
		$lock = 'vibecodeconnector_vibe_api_key_' . $command->userId;
		if (!$connection->lock($lock, self::LOCK_TIMEOUT))
		{
			return (new Result())->addError(new Error('Vibe API key is being issued', 'LOCK_TIMEOUT'));
		}

		try
		{
			return $this->issue($command);
		}
		finally
		{
			$connection->unlock($lock);
		}
	}

	private function issue(IssueVibeApiKeyCommand $command): Result
	{
		$repository = ServiceLocator::getInstance()->get(VibeApiKeyRepository::class);
		$key = $repository->get($command->userId, $command->consumer);
		if (!$key?->isActive() || hash_equals($key->getApiKey(), $command->rejectedApiKey))
		{
			$client = ServiceLocator::getInstance()->get(VibeApiKeyClient::class);
			$result = $client->issue($command->userId, $command->consumer);
			if (!$result->isSuccess())
			{
				return $client->getLastHttpStatus() === 200
					? $result
					: (new Result())->addError(new Error('Vibe is unavailable', 'VIBE_UNAVAILABLE'))
				;
			}

			$data = $result->getData();
			$apiKey = $data['apiKey'] ?? null;
			$apiBaseUrl = $data['apiBaseUrl'] ?? null;
			$expiresAt = is_string($data['expiresAt'] ?? null) ? strtotime($data['expiresAt']) : false;
			if (!is_string($apiKey) || $apiKey === '' || !is_string($apiBaseUrl) || $apiBaseUrl === '' || !$expiresAt)
			{
				return (new Result())->addError(new Error('Invalid Vibe API key response', 'PROTOCOL_ERROR'));
			}

			$key = new VibeApiKey(
				$command->userId,
				$command->consumer,
				$apiKey,
				DateTime::createFromTimestamp($expiresAt),
				$apiBaseUrl,
			);
			$repository->save($key);
		}

		return (new Result())->setData([
			'apiKey' => $key->getApiKey(),
			'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $key->getExpiresAt()->getTimestamp()),
			'apiBaseUrl' => $key->getApiBaseUrl(),
		]);
	}
}
