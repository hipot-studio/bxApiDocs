<?php

namespace Bitrix\StaffTrack\Infrastructure\Agent\Office;

use Bitrix\Main\Update\Stepper;
use Bitrix\StaffTrack\Public\Services\OpenOfficeRequestsSweeper;

/**
 * Closes the requests left waiting by the update of the module in the offices it opened to everyone, a few offices
 * a step in the order of their identifiers ({@see OpenOfficeRequestsSweeper}).
 */
class OpenOfficeRequestsSweep extends Stepper
{
	private const OFFICES_PER_STEP = 20;

	/** @var string */
	protected static $moduleId = 'stafftrack';

	private OpenOfficeRequestsSweeper $sweeper;

	public function __construct(?OpenOfficeRequestsSweeper $sweeper = null)
	{
		$this->sweeper = $sweeper ?? new OpenOfficeRequestsSweeper();
	}

	public function execute(array &$option): bool
	{
		$swept = $this->sweeper->sweepAfter((int)($option['lastOfficeId'] ?? 0), self::OFFICES_PER_STEP);
		$option['lastOfficeId'] = $swept['lastOfficeId'];

		return $swept['hasMore'] ? self::CONTINUE_EXECUTION : self::FINISH_EXECUTION;
	}
}
