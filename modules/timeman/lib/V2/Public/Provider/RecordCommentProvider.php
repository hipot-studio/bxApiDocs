<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Provider;

use Bitrix\Main\DB\Order;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Internal\Integration\Forum\CommentReader;
use Bitrix\Timeman\V2\Internal\Integration\Forum\ForumComment;
use Bitrix\Timeman\V2\Internal\Repository\RecordRepository;
use Bitrix\Timeman\V2\Public\Dto\Comment\Comment;
use Bitrix\Timeman\V2\Public\Dto\Comment\CommentCollection;
use Bitrix\Timeman\V2\Public\Dto\Comment\CommentField;

/**
 * Comments to workdays: the messages of the forum topic of each workday record, the ones of the livefeed and of the
 * daily report page alike, since both write to the one topic of the day. A record that does not exist has neither
 * an owner nor comments; a day nobody has commented has no topic and no comments. Who may read the comments is
 * decided by the caller by the owners.
 */
final class RecordCommentProvider
{
	private readonly RecordRepository $repository;
	private readonly CommentReader $commentReader;

	public function __construct()
	{
		$container = Container::getInstance();

		$this->repository = $container->getRecordRepository();
		$this->commentReader = $container->getForumCommentReader();
	}

	/**
	 * The owners of the existing records of the list by the record ID.
	 *
	 * @param int[] $recordIds
	 * @return array<int, int>
	 */
	public function getOwnerIds(array $recordIds): array
	{
		return array_map(
			static fn (array $record): int => $record['userId'],
			$this->repository->getOwnersAndTopics($recordIds),
		);
	}

	/**
	 * Comments of the records of the list in the order of their ids; the entity of a comment is its record.
	 * Without a pager every comment of the records is given.
	 *
	 * @param int[] $recordIds
	 * @param list<CommentField>|null $fields the texts to read, every one when there is no list; a text not asked for
	 *   is null, and the plain text is made of the text, so it brings the text along
	 */
	public function getComments(
		array $recordIds,
		Order $order = Order::Asc,
		?Pager $pager = null,
		?array $fields = null,
	): CommentCollection
	{
		$recordIdsByTopicId = [];
		foreach ($this->repository->getOwnersAndTopics($recordIds) as $recordId => $record)
		{
			if ($record['forumTopicId'] > 0)
			{
				$recordIdsByTopicId[$record['forumTopicId']] = $recordId;
			}
		}

		if ($recordIdsByTopicId === [])
		{
			return new CommentCollection();
		}

		$withTextPlain = CommentField::TextPlain->isAskedFor($fields);
		$comments = $this->commentReader->read(
			array_keys($recordIdsByTopicId),
			$order,
			$pager?->getLimit(),
			$pager?->getOffset() ?? 0,
			$withTextPlain || CommentField::Text->isAskedFor($fields),
		);

		return new CommentCollection(
			...array_map(
				static fn (ForumComment $comment): Comment => new Comment(
					id: $comment->id,
					entityId: $recordIdsByTopicId[$comment->topicId] ?? 0,
					authorId: $comment->authorId,
					text: $comment->text,
					textPlain: $withTextPlain && $comment->text !== null
						? Comment::makePlainText($comment->text)
						: null,
					createdAt: $comment->postDate,
				),
				$comments,
			),
		);
	}
}
