<?php

namespace Bitrix\Rest\V3\Attribute;

#[\Attribute]
class Filterable extends AbstractAttribute
{
	public const LIKE_MAX_LENGTH = 255;

	public function __construct(
		public readonly bool $like = false,
		public readonly ?int $likeMaxLength = null,
	)
	{
	}
}
