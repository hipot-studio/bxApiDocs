<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Delete\Config;

use Bitrix\Tasks\V2\Internal\Entity\Analytics\AnalyticsData;

class DeleteConfig
{
	private int $userId;
	private array $byPassParameters;
	private bool $skipExchangeSync;
	private ?string $eventGuid;
	private bool $skipBP;
	private bool $useConsistency;
	private RuntimeData $runtime;
	private ?AnalyticsData $analyticsData;

	public function __construct(
		int $userId,
		array $byPassParameters = [],
		bool $skipExchangeSync = false,
		?string $eventGuid = null,
		bool $skipBP = false,
		bool $useConsistency = false,
		RuntimeData $runtime = new RuntimeData(),
		?AnalyticsData $analyticsData = null,
	)
	{
		$this->userId = $userId;
		$this->byPassParameters = $byPassParameters;
		$this->skipExchangeSync = $skipExchangeSync;
		$legacyEventGuid = $byPassParameters['META::EVENT_GUID'] ?? null;
		$this->eventGuid = $eventGuid ?? (is_string($legacyEventGuid) ? $legacyEventGuid : null);
		$this->skipBP = $skipBP;
		$this->useConsistency = $useConsistency;
		$this->runtime = $runtime;
		$this->analyticsData = $analyticsData;
	}

	public function getRuntime(): RuntimeData
	{
		return $this->runtime;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getByPassParameters(): array
	{
		return $this->byPassParameters;
	}

	public function isSkipExchangeSync(): bool
	{
		return $this->skipExchangeSync;
	}

	public function getEventGuid(): ?string
	{
		return $this->eventGuid;
	}

	public function isSkipBP(): bool
	{
		return $this->skipBP;
	}

	public function isUseConsistency(): bool
	{
		return $this->useConsistency;
	}

	public function getAnalyticsData(): ?AnalyticsData
	{
		return $this->analyticsData;
	}
}
