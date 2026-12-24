<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Provider;

use Bitrix\Main\DB\Order;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Internal\Integration\Forum\CommentReader;
use Bitrix\Timeman\V2\Internal\Integration\Forum\ForumComment;
use Bitrix\Timeman\V2\Internal\Repository\FullReportRepository;
use Bitrix\Timeman\V2\Public\Dto\Comment\Comment;
use Bitrix\Timeman\V2\Public\Dto\Comment\CommentCollection;
use Bitrix\Timeman\V2\Public\Dto\Comment\CommentField;

/**
 * Comments to sent full reports: the messages of the forum topic of each report. A draft and a report that does not
 * exist have neither an owner nor comments; a report without a topic, as a report of BitrixGPT is, has no comments.
 * Who may read the comments is decided by the caller by the owners.
 */
final class FullReportCommentProvider
{
	private readonly FullReportRepository $repository;
	private readonly CommentReader $commentReader;

	public function __construct()
	{
		$container = Container::getInstance();

		$this->repository = $container->getFullReportRepository();
		$this->commentReader = $container->getForumCommentReader();
	}

	/**
	 * The authors of the sent reports of the list by the report ID.
	 *
	 * @param int[] $reportIds
	 * @return array<int, int>
	 */
	public function getOwnerIds(array $reportIds): array
	{
		return array_map(
			static fn (array $report): int => $report['userId'],
			$this->getSubmittedReports($reportIds),
		);
	}

	/**
	 * Comments of the sent reports of the list in the order of their ids; the entity of a comment is its report.
	 * Without a pager every comment of the reports is given.
	 *
	 * @param int[] $reportIds
	 * @param list<CommentField>|null $fields the texts to read, every one when there is no list; a text not asked for
	 *   is null, and the plain text is made of the text, so it brings the text along
	 */
	public function getComments(
		array $reportIds,
		Order $order = Order::Asc,
		?Pager $pager = null,
		?array $fields = null,
	): CommentCollection
	{
		$reportIdsByTopicId = [];
		foreach ($this->getSubmittedReports($reportIds) as $reportId => $report)
		{
			if ($report['forumTopicId'] > 0)
			{
				$reportIdsByTopicId[$report['forumTopicId']] = $reportId;
			}
		}

		if ($reportIdsByTopicId === [])
		{
			return new CommentCollection();
		}

		$withTextPlain = CommentField::TextPlain->isAskedFor($fields);
		$comments = $this->commentReader->read(
			array_keys($reportIdsByTopicId),
			$order,
			$pager?->getLimit(),
			$pager?->getOffset() ?? 0,
			$withTextPlain || CommentField::Text->isAskedFor($fields),
		);

		return new CommentCollection(
			...array_map(
				static fn (ForumComment $comment): Comment => new Comment(
					id: $comment->id,
					entityId: $reportIdsByTopicId[$comment->topicId] ?? 0,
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

	/**
	 * @param int[] $reportIds
	 * @return array<int, array{userId: int, active: bool, forumTopicId: int}>
	 */
	private function getSubmittedReports(array $reportIds): array
	{
		return array_filter(
			$this->repository->getOwnersAndTopics($reportIds),
			static fn (array $report): bool => $report['active'],
		);
	}
}
