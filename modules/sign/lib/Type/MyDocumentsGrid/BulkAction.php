<?php

namespace Bitrix\Sign\Type\MyDocumentsGrid;

use Bitrix\Sign\Type\ValuesTrait;

enum BulkAction: string
{
	use ValuesTrait;

	case APPROVE = 'approve';
	case REJECT = 'reject';
	case DOWNLOAD = 'download';

	/**
	 * How the panel combines the action across the selection (ALG-02).
	 *
	 * @return 'all'|'any'
	 */
	public function aggregation(): string
	{
		return match ($this)
		{
			self::DOWNLOAD => 'any',
			self::APPROVE, self::REJECT => 'all',
		};
	}
}
