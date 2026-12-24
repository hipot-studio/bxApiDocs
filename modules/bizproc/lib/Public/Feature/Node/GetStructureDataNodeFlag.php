<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Node;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class GetStructureDataNodeFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
