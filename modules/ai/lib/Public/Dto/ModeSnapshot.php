<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Dto;

final class ModeSnapshot
{
	public const LEGACY = 'LEGACY';
	public const COMPANY = 'COMPANY';
	public const PERSONAL = 'PERSONAL';

	public function __construct(
		private readonly string $mode,
		private readonly int $version,
		private readonly ?int $observedAt,
	)
	{
		if (!in_array($mode, [self::LEGACY, self::COMPANY, self::PERSONAL], true) || $version < 0)
		{
			throw new \InvalidArgumentException('Invalid company quota mode snapshot');
		}
	}

	/** @internal Only for persisted server-owned queue settings. */
	public static function fromQueueMetadata(mixed $data): self
	{
		if ($data === null)
		{
			return new self(self::LEGACY, 0, null);
		}
		if (!is_array($data) || !is_string($data['mode'] ?? null) || !is_int($data['version'] ?? null)
			|| (!is_int($data['observedAt'] ?? null) && ($data['observedAt'] ?? null) !== null))
		{
			throw new \InvalidArgumentException('Invalid persisted company quota mode');
		}

		return new self($data['mode'], $data['version'], $data['observedAt'] ?? null);
	}

	public function getMode(): string
	{
		return $this->mode;
	}

	public function isCompany(): bool
	{
		return $this->mode === self::COMPANY;
	}

	public function usesExternalQuota(): bool
	{
		return $this->mode !== self::LEGACY;
	}

	public function getVersion(): int
	{
		return $this->version;
	}

	public function getObservedAt(): ?int
	{
		return $this->observedAt;
	}

	public function toArray(): array
	{
		return ['mode' => $this->mode, 'version' => $this->version, 'observedAt' => $this->observedAt];
	}
}
