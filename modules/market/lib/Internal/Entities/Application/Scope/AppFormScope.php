<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Entities\Application\Scope;

use Bitrix\Main\Localization\Loc;

class AppFormScope extends BasicScope
{
	public function getTitle(): string
	{
		if ($this->title === null)
		{
			$restTitle = $this->getLocMessage();
			$this->title = $restTitle !== null && $restTitle !== ''
				? $restTitle
				: (Loc::getMessage('MARKET_REST_SCOPE_APPFORM') ?: ($this->getName() ?: $this->getKey()));
		}

		return $this->title;
	}
}
