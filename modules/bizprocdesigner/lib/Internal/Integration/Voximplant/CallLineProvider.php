<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Integration\Voximplant;

use Bitrix\Main\Loader;

/**
 * Lines of telephony as the form of a call trigger offers them (`crm.automation::getCallLines`): inbound ones,
 * REST applications included. Loaded at most once per instance.
 */
class CallLineProvider
{
	private ?array $lines = null;

	public function isAvailable(): bool
	{
		return Loader::includeModule('voximplant');
	}

	/**
	 * @return array<string, array> Lines of `\CVoxImplantConfig::GetLinesEx()` keyed by LINE_NUMBER; empty
	 *     without voximplant.
	 */
	public function getLines(): array
	{
		if ($this->lines !== null)
		{
			return $this->lines;
		}

		if (!$this->isAvailable())
		{
			return $this->lines = [];
		}

		$this->lines = [];
		foreach ($this->fetchLines() as $key => $line)
		{
			if (is_array($line))
			{
				$this->lines[(string)($line['LINE_NUMBER'] ?? $key)] = $line;
			}
		}

		return $this->lines;
	}

	/** The query itself, apart from the memo of the instance. */
	protected function fetchLines(): array
	{
		$lines = \CVoxImplantConfig::GetLinesEx(['showRestApps' => true, 'showInboundOnly' => true]);

		return is_array($lines) ? $lines : [];
	}
}
