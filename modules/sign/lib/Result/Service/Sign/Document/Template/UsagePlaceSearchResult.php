<?php

namespace Bitrix\Sign\Result\Service\Sign\Document\Template;

use Bitrix\Sign\Item\Document\Template\UsagePlaceCollection;
use Bitrix\Sign\Result\SuccessResult;

/**
 * Outcome of a search for places where a template is occupied. Deletion is never blocked, so an
 * unfinished search is a normal outcome and not an error: $checked tells the search happened at
 * all, $complete tells the found places are all of them.
 */
class UsagePlaceSearchResult extends SuccessResult
{
	private function __construct(
		public readonly UsagePlaceCollection $places,
		public readonly bool $checked,
		public readonly bool $complete,
	)
	{
	}

	public static function createChecked(UsagePlaceCollection $places, bool $complete): self
	{
		return new self($places, checked: true, complete: $complete);
	}

	public static function createUnchecked(): self
	{
		return new self(new UsagePlaceCollection(), checked: false, complete: false);
	}
}
