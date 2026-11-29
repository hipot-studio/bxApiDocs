<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\Application;

final class OpeningOperation
{
	public const TOTAL_MS = 150_000;

	private readonly \Closure $wallClock;

	public function __construct(private readonly float $startedAt, ?\Closure $wallClock = null)
	{
		$this->wallClock = $wallClock ?? static fn(): float => microtime(true);
	}

	public static function startedAtRequest(?\Closure $wallClock = null): self
	{
		$wallClock ??= static fn(): float => microtime(true);
		$requestTime = Application::getInstance()->getContext()->getRequest()->getServer()->get('REQUEST_TIME_FLOAT');

		return new self(
			is_int($requestTime) || is_float($requestTime) ? (float)$requestTime : $wallClock(),
			$wallClock,
		);
	}

	public static function fromTrustedOpening(array $opening, ?\Closure $wallClock = null): ?self
	{
		$startedAt = $opening['operationStartedAt'] ?? null;
		if (!is_int($startedAt) && !is_float($startedAt))
		{
			return null;
		}

		return new self((float)$startedAt, $wallClock);
	}

	public function startedAt(): float
	{
		return $this->startedAt;
	}

	public function ageMs(): int
	{
		return max(0, (int)ceil((($this->wallClock)() - $this->startedAt) * 1000));
	}

	public function isExhausted(): bool
	{
		return $this->ageMs() >= self::TOTAL_MS;
	}

	public function remainingMs(): int
	{
		return max(0, self::TOTAL_MS - $this->ageMs());
	}

	public function toArray(): array
	{
		return [
			'version' => 1,
			'totalMs' => self::TOTAL_MS,
			'ageMs' => $this->ageMs(),
		];
	}
}
