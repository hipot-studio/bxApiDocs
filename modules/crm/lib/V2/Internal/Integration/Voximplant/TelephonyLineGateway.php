<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Voximplant;

use Bitrix\Crm\Communication\Normalizer;
use Bitrix\Crm\Communication\Validator;
use Bitrix\Main\Loader;

/**
 * The single point CRM V2 reads the inbound lines of the telephony through: the numbers the calls of the
 * tracking come to, which belong to the pool of numbers without being stored in it.
 *
 * The numbers are those the pool screen of legacy lists as lines: the inbound lines with the lines of the
 * applications, the short name of a line with a code, in E.164; a name that is no phone (a SIP line named by
 * its owner) is no number. The order is that of the telephony, and a number two lines share is listed for each
 * of them, as the screen lists it.
 *
 * The telephony is an optional dependency: a portal without it has no lines.
 *
 * The class is open for the tests alone: the lines of a telephony are checked on a portal without one.
 *
 * @internal
 */
class TelephonyLineGateway
{
	private const MODULE_ID = 'voximplant';

	/** @return list<string> the numbers of the inbound lines in E.164 */
	public function listInboundNumbers(): array
	{
		if (!$this->isTelephonyAvailable())
		{
			return [];
		}

		$numbers = [];
		foreach ($this->readInboundLines() as $lineCode => $line)
		{
			$name = $line['SHORT_NAME'] ?? '';
			if (!$lineCode || !$name)
			{
				continue;
			}

			$number = Normalizer::normalizePhone($name);
			if (Validator::validatePhone($number))
			{
				$numbers[] = $number;
			}
		}

		return $numbers;
	}

	protected function isTelephonyAvailable(): bool
	{
		return Loader::includeModule(self::MODULE_ID);
	}

	/** @return array<array-key, array> the inbound lines of the telephony and of its applications by their codes */
	protected function readInboundLines(): array
	{
		return \CVoxImplantConfig::GetLinesEx([
			'showRestApps' => true,
			'showInboundOnly' => true,
		]);
	}
}
