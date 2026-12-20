<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Entity\VibeApiKey;

use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\Type\DateTime;

final class VibeApiKey implements EntityInterface
{
	public function __construct(
		private readonly int $userId,
		private readonly string $consumer,
		private readonly string $apiKey,
		private readonly DateTime $expiresAt,
		private readonly string $apiBaseUrl,
	)
	{
	}

	public function getId(): int
	{
		return $this->userId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getConsumer(): string
	{
		return $this->consumer;
	}

	public function getApiKey(): string
	{
		return $this->apiKey;
	}

	public function getExpiresAt(): DateTime
	{
		return $this->expiresAt;
	}

	public function getApiBaseUrl(): string
	{
		return $this->apiBaseUrl;
	}

	public function isActive(): bool
	{
		return $this->expiresAt->getTimestamp() > (new DateTime())->getTimestamp();
	}
}
