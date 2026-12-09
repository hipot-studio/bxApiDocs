<?php

namespace Bitrix\Bizproc\Api\Service;

use Bitrix\Forum\MessageTable;
use Bitrix\Forum\TopicTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Uri;

/**
 * Reads the comments a process accumulated in the forum before the discussion moved to the chat.
 *
 * The storage is the hidden topic WF_{workflowId} of the forum bizproc.forum_id: its starting message is
 * written by the bridge itself when the topic appears, so a topic that carries nothing else carries no
 * comment of anyone.
 */
class WorkflowLegacyCommentService
{
	private const ENTITY_TYPE = 'WF';
	private const XML_ID_PREFIX = 'WF_';
	private const SLIDER_ACTION = 'bizproc.Workflow.LegacyComment.get';
	private const SLIDER_PATH = '/bitrix/services/main/ajax.php';
	private const MOBILE_PATH = '/mobile/bp/comments.php';

	/**
	 * Whether the process carries anything from the days of the forum that the slider would show. The
	 * slider is forum.comments, which leaves out the starting message and the service ones, so a topic
	 * of service messages alone answers no: an entry to it would open an empty slider.
	 *
	 * The question is whether such a message exists, so one row of the topic is asked for and not a count
	 * of all of them: the topic of a process discussed for a year is long, and the screen asks this on
	 * every opening.
	 */
	public function hasLegacyComments(string $workflowId): bool
	{
		$topic = $this->getTopic($workflowId);
		if (!$topic)
		{
			return false;
		}

		$message = MessageTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=TOPIC_ID' => (int)$topic['ID'],
				[
					'LOGIC' => 'OR',
					'=PARAM1' => null,
					'!=PARAM1' => self::ENTITY_TYPE,
				],
				[
					'LOGIC' => 'OR',
					['=SERVICE_TYPE' => null],
					['=SERVICE_TYPE' => 0],
				],
			],
		]);

		return $message !== null;
	}

	/** The address of the slider over the accumulated comments of the process. */
	public function getSliderUrl(string $workflowId): string
	{
		return (new Uri(self::SLIDER_PATH))
			->addParams([
				'action' => self::SLIDER_ACTION,
				'workflowId' => $workflowId,
			])
			->getUri()
		;
	}

	/** The page of the mobile application the accumulated comments of the process are read on. */
	public function getMobileUrl(string $workflowId): string
	{
		return (new Uri(self::MOBILE_PATH))
			->addParams(['workflowId' => $workflowId])
			->getUri()
		;
	}

	/**
	 * The total the module has always shown beside the discussion: POSTS of the topic, which leaves the
	 * starting message out and keeps the service messages in.
	 */
	public function getLegacyCommentCount(string $workflowId): int
	{
		$topic = $this->getTopic($workflowId);

		return $topic ? (int)$topic['POSTS'] : 0;
	}

	protected function isForumAvailable(): bool
	{
		return Loader::includeModule('forum');
	}

	private function getTopic(string $workflowId): ?array
	{
		if ($workflowId === '' || !$this->isForumAvailable())
		{
			return null;
		}

		$forumId = \CBPHelper::getForumId();
		if ($forumId <= 0)
		{
			return null;
		}

		return TopicTable::getRow([
			'select' => ['ID', 'POSTS'],
			'filter' => [
				'=FORUM_ID' => $forumId,
				'=XML_ID' => self::XML_ID_PREFIX . $workflowId,
			],
		]);
	}
}
