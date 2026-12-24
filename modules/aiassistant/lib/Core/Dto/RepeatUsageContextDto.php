<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Enum\LaunchSource;

/**
 * Usage attribution of the turn a repeat was made from: it travels with the new message instead of
 * being recomputed, so a chain of repeats keeps the source and the user of the very first turn.
 */
final class RepeatUsageContextDto
{
	public const VERSION = 1;

	/**
	 * @throws \UnexpectedValueException when the user is not a positive identifier.
	 */
	public function __construct(
		public readonly LaunchSource $launchSource,
		public readonly int $userId,
	)
	{
		if ($userId < 1)
		{
			throw new \UnexpectedValueException('Repeat usage context user must be a positive integer');
		}
	}

	/**
	 * @throws \UnexpectedValueException when the stored value is not a snapshot of this version.
	 */
	public static function fromMessageParamValue(mixed $value): self
	{
		if (!is_array($value))
		{
			throw new \UnexpectedValueException('Repeat usage context must be an array');
		}

		if (($value['version'] ?? null) !== self::VERSION)
		{
			throw new \UnexpectedValueException('Unsupported repeat usage context version');
		}

		$storedSource = $value['launchSource'] ?? null;
		$launchSource = is_string($storedSource) ? LaunchSource::tryFrom($storedSource) : null;
		if ($launchSource === null)
		{
			throw new \UnexpectedValueException('Unknown launch source in repeat usage context');
		}

		$userId = $value['userId'] ?? null;
		if (!is_int($userId) || $userId < 1)
		{
			throw new \UnexpectedValueException('Repeat usage context user must be a positive integer');
		}

		return new self(launchSource: $launchSource, userId: $userId);
	}

	public function toMessageParamValue(): array
	{
		return [
			'version' => self::VERSION,
			'launchSource' => $this->launchSource->value,
			'userId' => $this->userId,
		];
	}
}
