<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\Comment;

use Bitrix\Timeman\V2\Public\Dto\AbstractCollection;

final class CommentCollection extends AbstractCollection
{
	protected static function getItemClass(): string
	{
		return Comment::class;
	}
}
