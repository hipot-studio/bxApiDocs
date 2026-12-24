<?php

namespace Bitrix\Timeman\Model\Worktime\Record;

final readonly class AutoClosePlan
{
	public function __construct(
		public int $stopAt,
		public int $runAt,
		public \DateTimeZone $timeZone,
		public ?int $shiftDuration,
	) {}

	public function encodeDetails(): string
	{
		return json_encode([
			'runAt' => $this->runAt,
			'timeZone' => $this->timeZone->getName(),
			'shiftDuration' => $this->shiftDuration,
		], JSON_THROW_ON_ERROR);
	}

	public static function fromEvent(int $stopAt, string $details): ?self
	{
		$data = json_decode($details, true);
		$runAt = $data['runAt'] ?? null;
		$timeZone = $data['timeZone'] ?? null;
		$shiftDuration = $data['shiftDuration'] ?? null;
		if ($stopAt <= 0 || !is_int($runAt) || $runAt < $stopAt || !is_string($timeZone))
		{
			return null;
		}

		try
		{
			return new self(
				$stopAt,
				$runAt,
				new \DateTimeZone($timeZone),
				is_int($shiftDuration) && $shiftDuration > 0 ? $shiftDuration : null,
			);
		}
		catch (\Exception)
		{
			return null;
		}
	}
}
