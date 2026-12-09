<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Embed;

use Bitrix\Main\Config\Feature;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\EmbedCreate;

final class EmbedCreateSettings
{
	public function isEnabled(): bool
	{
		return Feature::isEnabled(EmbedCreate::class);
	}

	public function setEnabled(bool $value): void
	{
		if ($value)
		{
			Feature::enable(EmbedCreate::class);
		}
		else
		{
			Feature::disable(EmbedCreate::class);
		}
	}
}
