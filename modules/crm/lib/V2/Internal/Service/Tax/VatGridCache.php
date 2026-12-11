<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Tax;

final class VatGridCache
{
	public static function clear(): void
	{
		\CCrmVat::clearCache();
		\CCrmTax::clearVatCache();
	}
}
