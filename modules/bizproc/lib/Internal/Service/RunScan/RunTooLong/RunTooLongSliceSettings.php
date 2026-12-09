<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\RunTooLong;

use Bitrix\Main\Config\Option;

/**
 * The numbers of the slice the source of the node «Процесс выполняется дольше N» reads its queue by. Each one is
 * a constant a hidden option of the module `run_scan_run_too_long_<name>` may override; a value that is not
 * a positive integer, or a percent above 100, falls back to the constant.
 */
final class RunTooLongSliceSettings
{
	public const STEP_SECONDS = 3600;
	public const GROWTH_FACTOR = 4;
	public const UNDERFILL_PERCENT = 50;
	/** The weight of the newly observed density in the estimate. */
	public const DECAY_PERCENT = 50;

	private const MODULE_ID = 'bizproc';
	private const OPTION_PREFIX = 'run_scan_run_too_long_';
	private const MAX_PERCENT = 100;

	/** The length of the first slice of a read and of a read with no estimate yet. */
	public function getStepSeconds(): int
	{
		return $this->read('slice_step_seconds', self::STEP_SECONDS);
	}

	/** How many times a slice grows at most after a slice that read too few runs. */
	public function getGrowthFactor(): int
	{
		return $this->read('slice_growth_factor', self::GROWTH_FACTOR);
	}

	/** The share of the limit below which a slice counts as underfilled and the next one may grow. */
	public function getUnderfillPercent(): int
	{
		return $this->readPercent('slice_underfill_percent', self::UNDERFILL_PERCENT);
	}

	/** The weight of the newly observed density when it is averaged with the estimate. */
	public function getDecayPercent(): int
	{
		return $this->readPercent('slice_decay_percent', self::DECAY_PERCENT);
	}

	private function readPercent(string $name, int $default): int
	{
		$value = $this->read($name, $default);

		return $value > self::MAX_PERCENT ? $default : $value;
	}

	private function read(string $name, int $default): int
	{
		$value = filter_var(
			Option::get(self::MODULE_ID, self::OPTION_PREFIX . $name, ''),
			FILTER_VALIDATE_INT,
			['options' => ['min_range' => 1]],
		);

		return $value === false ? $default : $value;
	}
}
