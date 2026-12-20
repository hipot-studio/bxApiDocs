<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Main\Application;

final class OpeningOperation
{
	public const TOTAL_MS = 150_000;

	private readonly \Closure $wallClock;

	public function __construct(
		private readonly float $startedAt,
		?\Closure $wallClock = null,
		private readonly bool $exhausted = false,
	)
	{
		$this->wallClock = $wallClock ?? static fn(): float => microtime(true);
	}

	public static function exhausted(?\Closure $wallClock = null): self
	{
		$wallClock ??= static fn(): float => microtime(true);

		return new self($wallClock() - self::TOTAL_MS / 1000, $wallClock, exhausted: true);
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
		$exhausted = ($opening['operationExhausted'] ?? false) === true;
		$startedAt = $opening['operationStartedAt'] ?? null;
		if (!is_int($startedAt) && !is_float($startedAt))
		{
			return $exhausted ? self::exhausted($wallClock) : null;
		}

		return new self((float)$startedAt, $wallClock, exhausted: $exhausted);
	}

	public function startedAt(): float
	{
		return $this->startedAt;
	}

	public function ageMs(): int
	{
		$age = max(0, (int)ceil((($this->wallClock)() - $this->startedAt) * 1000));

		return $this->exhausted ? max(self::TOTAL_MS, $age) : $age;
	}

	public function isExhausted(): bool
	{
		return $this->exhausted || $this->ageMs() >= self::TOTAL_MS;
	}

	public function remainingMs(): int
	{
		return $this->exhausted ? 0 : max(0, self::TOTAL_MS - $this->ageMs());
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
