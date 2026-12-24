<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\Comment;

/**
 * The fields of a comment read only when asked for: the text of the message is the heavy part of a comment.
 * The ids, the author and the time of a comment are always there.
 */
enum CommentField: string
{
	case Text = 'text';
	case TextPlain = 'textPlain';

	/**
	 * @param list<self>|null $fields the fields asked for, every one when there is no list
	 */
	public function isAskedFor(?array $fields): bool
	{
		return $fields === null || in_array($this, $fields, true);
	}
}
