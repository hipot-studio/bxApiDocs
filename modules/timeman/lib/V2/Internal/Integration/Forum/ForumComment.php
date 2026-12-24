<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Integration\Forum;

/**
 * A comment as the forum keeps it: the message of a topic with its source text and the time it was posted.
 * The text is null when it was not read.
 */
final class ForumComment
{
	public function __construct(
		public readonly int $id,
		public readonly int $topicId,
		public readonly int $authorId,
		public readonly ?string $text,
		public readonly int $postDate,
	)
	{
	}
}
