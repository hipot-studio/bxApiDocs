<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Config;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;

final class TemplateBlocksAvailability
{
	/** @param class-string<AbstractFlag> $flag */
	public function __construct(private readonly string $flag)
	{
	}

	public function isEnabled(): bool
	{
		return Feature::isEnabled($this->flag);
	}
}
