<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun\Dto;

final class ActivityDecision
{
	public const ACTION_EXECUTE = 'execute';
	public const ACTION_SKIP = 'skip';
	public const ACTION_SUBSTITUTE = 'substitute';
	public const ACTION_PIN = 'pin';

	public function __construct(
		public readonly array $path,
		public readonly string $action,
		public readonly string $reason = '',
		public readonly array $targets = [],
		public readonly array $propertyOverlay = [],
		public readonly array $outputValues = [],
		public readonly array $outputTypes = [],
		public readonly ?int $portId = null,
	)
	{
	}

	public static function execute(array $path): self
	{
		return new self($path, self::ACTION_EXECUTE);
	}

	/** @param array<string, array> $outputTypes the outputs the skipped node leaves empty */
	public static function skip(array $path, string $reason, array $targets = [], array $outputTypes = []): self
	{
		return new self($path, self::ACTION_SKIP, $reason, $targets, outputTypes: $outputTypes);
	}

	public function pathKey(): string
	{
		return self::key($this->path);
	}

	public function toArray(): array
	{
		return [
			'path' => $this->path,
			'action' => $this->action,
			'reason' => $this->reason,
			'targets' => $this->targets,
			'propertyOverlay' => $this->propertyOverlay,
			'outputValues' => $this->outputValues,
			'outputTypes' => $this->outputTypes,
			'portId' => $this->portId,
		];
	}

	public static function fromArray(array $decision): ?self
	{
		if (!is_array($decision['path'] ?? null) || !is_string($decision['action'] ?? null))
		{
			return null;
		}

		return new self(
			path: $decision['path'],
			action: $decision['action'],
			reason: (string)($decision['reason'] ?? ''),
			targets: is_array($decision['targets'] ?? null) ? $decision['targets'] : [],
			propertyOverlay: is_array($decision['propertyOverlay'] ?? null) ? $decision['propertyOverlay'] : [],
			outputValues: is_array($decision['outputValues'] ?? null) ? $decision['outputValues'] : [],
			outputTypes: is_array($decision['outputTypes'] ?? null) ? $decision['outputTypes'] : [],
			portId: is_int($decision['portId'] ?? null) ? $decision['portId'] : null,
		);
	}

	public static function key(array $path): string
	{
		return (string)json_encode(array_values($path), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}
}
