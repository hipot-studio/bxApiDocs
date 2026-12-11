<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

final class AttachmentContext
{
	private const VERSION = 1;

	private function __construct(
		public readonly int $entityTypeId,
		public readonly int $ufId,
		public readonly ?string $origin,
	)
	{
	}

	public static function forField(int $entityTypeId, int $ufId, ?string $origin = null): ?self
	{
		if ($entityTypeId < 1 || $ufId < 1 || ($origin !== null && $origin !== 'selected'))
		{
			return null;
		}

		return new self($entityTypeId, $ufId, $origin);
	}

	public static function fromOwnerParameters(?array $parameters): ?self
	{
		if (
			$parameters === null
			|| count($parameters) !== (isset($parameters['origin']) ? 4 : 3)
			|| ($parameters['version'] ?? null) !== self::VERSION
			|| !is_int($parameters['entityTypeId'] ?? null)
			|| !is_int($parameters['ufId'] ?? null)
			|| (isset($parameters['origin']) && $parameters['origin'] !== 'selected')
		)
		{
			return null;
		}

		return self::forField($parameters['entityTypeId'], $parameters['ufId'], $parameters['origin'] ?? null);
	}

	public function toOwnerParameters(): array
	{
		$parameters = [
			'entityTypeId' => $this->entityTypeId,
			'ufId' => $this->ufId,
			'version' => self::VERSION,
		];
		if ($this->origin !== null)
		{
			$parameters['origin'] = $this->origin;
		}

		return $parameters;
	}

	public function matches(int $entityTypeId, int $ufId): bool
	{
		return $this->entityTypeId === $entityTypeId && $this->ufId === $ufId;
	}
}
