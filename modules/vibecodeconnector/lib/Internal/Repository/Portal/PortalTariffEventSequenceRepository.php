<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Portal;

use Bitrix\Vibecodeconnector\Internal\Config\ModuleOptions;

class PortalTariffEventSequenceRepository
{
	public function __construct(private readonly ModuleOptions $options = new ModuleOptions())
	{
	}

	public function reserve(): int
	{
		$next = (int)$this->options->get($this->getOptionName(), '0') + 1;
		$this->options->set($this->getOptionName(), (string)$next);

		return $next;
	}

	protected function getOptionName(): string
	{
		return 'portal_tariff_event_sequence';
	}
}
