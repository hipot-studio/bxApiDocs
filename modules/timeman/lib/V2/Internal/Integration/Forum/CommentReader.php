<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Integration\Forum;

use Bitrix\Forum\MessageTable;
use Bitrix\Main\DB\Order;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;

/**
 * Comments of forum topics, the ones of full reports and of workday records alike. The reader knows topics
 * alone: whose they are and who may read them is decided by the callers. The topics are read wherever they
 * are, without the forum of timeman: resolving that forum creates it when it is missing.
 */
class CommentReader
{
	// The mark of the message the daily report page starts its topic with; the page hides it by the mark.
	private const TOPIC_START_MARK = 'TM';

	/**
	 * Visible comments of the topics: approved, neither the start message of the daily report page nor
	 * a service message, ordered by id. Without the text the message is not read, the comments have no text.
	 *
	 * @param int[] $topicIds
	 * @return list<ForumComment>
	 */
	public function read(
		array $topicIds,
		Order $order = Order::Asc,
		?int $limit = null,
		int $offset = 0,
		bool $withText = true,
	): array
	{
		$topicIds = $this->normalizeIds($topicIds);
		if ($topicIds === [] || ($limit !== null && $limit <= 0) || !$this->isForumAvailable())
		{
			return [];
		}

		$offset = max(0, $offset);

		$select = ['ID', 'TOPIC_ID', 'AUTHOR_ID', 'POST_DATE'];
		if ($withText)
		{
			$select[] = 'POST_MESSAGE';
		}

		$query = MessageTable::query()
			->setSelect($select)
			->whereIn('TOPIC_ID', $topicIds)
			->where('APPROVED', 'Y')
			->where($this->nullOr('PARAM1', '!=', self::TOPIC_START_MARK))
			// An ordinary comment is written without a service type, so a zero type alone would lose it.
			->where($this->nullOr('SERVICE_TYPE', '=', 0))
			->setOrder(['ID' => $order->value])
		;

		if ($limit !== null)
		{
			$query->setLimit($limit)->setOffset($offset);
		}

		$comments = [];
		foreach ($query->exec() as $row)
		{
			$comments[] = $this->mapComment($row, $withText);
		}

		// The database takes no offset without a limit, so the rest of an unlimited read is cut here.
		return $limit === null && $offset > 0 ? array_slice($comments, $offset) : $comments;
	}

	protected function isForumAvailable(): bool
	{
		return Loader::includeModule('forum');
	}

	private function nullOr(string $column, string $operator, string|int $value): ConditionTree
	{
		$condition = Query::filter()
			->whereNull($column)
			->where($column, $operator, $value)
		;
		$condition->logic(ConditionTree::LOGIC_OR);

		return $condition;
	}

	/**
	 * @return list<int>
	 */
	private function normalizeIds(array $ids): array
	{
		$ids = array_map(static fn (mixed $id): int => is_numeric($id) ? (int)$id : 0, $ids);

		return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
	}

	private function mapComment(array $row, bool $withText): ForumComment
	{
		$postDate = $row['POST_DATE'] ?? null;

		return new ForumComment(
			id: (int)$row['ID'],
			topicId: (int)$row['TOPIC_ID'],
			authorId: (int)($row['AUTHOR_ID'] ?? 0),
			// The forum keeps emoji encoded; the comment is given back the way it was written.
			text: $withText ? (string)Emoji::decode((string)($row['POST_MESSAGE'] ?? '')) : null,
			postDate: $postDate instanceof DateTime ? $postDate->getTimestamp() : 0,
		);
	}
}
