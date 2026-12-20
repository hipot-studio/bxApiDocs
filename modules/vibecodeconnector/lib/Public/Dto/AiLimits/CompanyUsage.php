<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\AiLimits;

use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\PlatformDate;

final class CompanyUsage
{
	private function __construct(
		public readonly string $windowId,
		public readonly string $availability,
		public readonly ?string $actualAt = null,
		public readonly int|float|null $totalUsedPercent = null,
		public readonly array $groups = [],
		public readonly ?string $refreshStatus = null,
	)
	{
	}

	public static function unavailable(string $windowId): self
	{
		self::validateWindowId($windowId);

		return new self($windowId, 'unavailable');
	}

	public static function fromPlatformData(array $data, string $windowId, DateTime $now): self
	{
		self::validateWindowId($windowId);
		if (($data['windowId'] ?? null) !== $windowId
			|| array_key_exists('status', $data)
			|| !self::isPercent($data['totalUsedPercent'] ?? null)
			|| !is_array($data['groups'] ?? null)
			|| !array_is_list($data['groups']))
		{
			return self::unavailable($windowId);
		}

		$groups = [];
		foreach ($data['groups'] as $group)
		{
			if (!is_array($group)
				|| !is_string($group['id'] ?? null) || trim($group['id']) === ''
				|| !self::isPercent($group['usedPercent'] ?? null))
			{
				return self::unavailable($windowId);
			}
			$fields = ['id' => $group['id'], 'usedPercent' => $group['usedPercent']];
			if (is_string($group['title'] ?? null))
			{
				$fields['title'] = $group['title'];
			}
			$groups[] = $fields;
		}

		try
		{
			$actualAt = PlatformDate::parse($data['actualAt'] ?? null);
		}
		catch (\Throwable)
		{
			return self::unavailable($windowId);
		}
		if ($actualAt === null || PlatformDate::compare($actualAt, $now) > 0)
		{
			return self::unavailable($windowId);
		}

		$freshUntil = clone $actualAt;
		$freshUntil->add('300 seconds');

		return new self(
			$windowId,
			PlatformDate::compare($now, $freshUntil) > 0 ? 'stale' : 'fresh',
			$actualAt->format('Y-m-d\TH:i:s.v\Z'),
			$data['totalUsedPercent'],
			$groups,
		);
	}

	public function toArray(): array
	{
		return [
			'windowId' => $this->windowId,
			'availability' => $this->availability,
			'actualAt' => $this->actualAt,
			'totalUsedPercent' => $this->totalUsedPercent,
			'groups' => $this->groups,
			...($this->refreshStatus === null ? [] : ['refreshStatus' => $this->refreshStatus]),
		];
	}

	/** @param 'success'|'error' $refreshStatus */
	public function withRefreshStatus(string $refreshStatus): self
	{
		return new self(
			$this->windowId,
			$this->availability,
			$this->actualAt,
			$this->totalUsedPercent,
			$this->groups,
			$refreshStatus,
		);
	}

	private static function isPercent(mixed $value): bool
	{
		return (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0;
	}

	private static function validateWindowId(string $windowId): void
	{
		if (!in_array($windowId, ['day', 'week', 'month'], true))
		{
			throw new \InvalidArgumentException('Invalid company usage window.');
		}
	}
}
