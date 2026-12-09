<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Main\Config\Feature;

/**
 * The value of the flag of the process debugger one boundary goes by. It is read once at the boundary and handed
 * on explicitly, so the parts of one attempt never see different values; nothing of it is kept between reads.
 */
final class JournalActivation
{
	private function __construct(
		private readonly bool $isOn,
	)
	{
	}

	public static function read(): self
	{
		return new self(Feature::isEnabled(ProcessDebuggerFlag::class));
	}

	public function isOn(): bool
	{
		return $this->isOn;
	}
}
