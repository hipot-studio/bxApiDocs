<?php

namespace Bitrix\Bizproc\Workflow\Entity;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Data\Internal\MergeTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class WorkflowChatTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowChat_Query query()
 * @method static EO_WorkflowChat_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowChat_Result getById($id)
 * @method static EO_WorkflowChat_Result getList(array $parameters = [])
 * @method static EO_WorkflowChat_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowChat createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowChat_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowChat wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowChat_Collection wakeUpCollection($rows)
 */
class WorkflowChatTable extends DataManager
{
	use DeleteByFilterTrait;
	use MergeTrait;

	/** How many of the last read pairs {@see $chatIds} holds. */
	private const CHAT_IDS_KEPT = 500;

	/**
	 * The chat of a process as it was last read or written, for the rest of the request.
	 *
	 * @var array<string, int|null>
	 */
	private static array $chatIds = [];

	public static function getTableName()
	{
		return 'b_bp_workflow_chat';
	}

	public static function getMap()
	{
		return [
			(new StringField('WORKFLOW_ID'))
				->configureSize(32)
				->configurePrimary()
			,
			(new IntegerField('CHAT_ID'))
				->configureNullable(false)
			,
		];
	}

	public static function getChatIdByWorkflowId(string $workflowId): ?int
	{
		if ($workflowId === '')
		{
			return null;
		}

		if (array_key_exists($workflowId, self::$chatIds))
		{
			return self::$chatIds[$workflowId];
		}

		$row = static::query()
			->setSelect(['CHAT_ID'])
			->where('WORKFLOW_ID', $workflowId)
			->setLimit(1)
			->fetch()
		;

		return self::remember($workflowId, $row ? (int)$row['CHAT_ID'] : null);
	}

	/**
	 * The pair as the table has it now, past what this request remembers: another request may have written
	 * it down since this one read it.
	 */
	public static function reloadChatIdByWorkflowId(string $workflowId): ?int
	{
		if ($workflowId === '')
		{
			return null;
		}

		unset(self::$chatIds[$workflowId]);

		return self::getChatIdByWorkflowId($workflowId);
	}

	/**
	 * @param string[] $workflowIds
	 * @return array<string, int> chat of every process that has one, keyed by the process
	 */
	public static function getChatIdsByWorkflowIds(array $workflowIds): array
	{
		$workflowIds = array_filter(array_unique(array_map('strval', $workflowIds)), static fn($id) => $id !== '');
		if (!$workflowIds)
		{
			return [];
		}

		$rows = static::query()
			->setSelect(['WORKFLOW_ID', 'CHAT_ID'])
			->whereIn('WORKFLOW_ID', $workflowIds)
			->fetchAll()
		;

		$chatIds = [];
		foreach ($rows as $row)
		{
			$chatIds[(string)$row['WORKFLOW_ID']] = (int)$row['CHAT_ID'];
		}

		foreach ($workflowIds as $workflowId)
		{
			self::remember((string)$workflowId, $chatIds[(string)$workflowId] ?? null);
		}

		return $chatIds;
	}

	public static function bind(string $workflowId, int $chatId): void
	{
		if ($workflowId === '' || $chatId <= 0)
		{
			return;
		}

		static::merge(
			['WORKFLOW_ID' => $workflowId, 'CHAT_ID' => $chatId],
			['CHAT_ID' => $chatId],
		);

		self::remember($workflowId, $chatId);
	}

	public static function deleteByWorkflow(string $workflowId): void
	{
		if ($workflowId === '')
		{
			return;
		}

		static::deleteByFilter(['=WORKFLOW_ID' => $workflowId]);

		self::remember($workflowId, null);
	}

	/**
	 * Keeps what the pair of a process is for the rest of the request, and hands it back.
	 *
	 * One screen asks the question three times over - the payload of the discussion, the unread of the user
	 * and the total of the comments each ask it of a service of their own - and the answer is the same
	 * every time. It is kept here and not in the services above them because this is the one door the pair
	 * is read and written through: both writers of the table, {@see bind()} and {@see deleteByWorkflow()},
	 * put the new answer in themselves, so nothing that changes the pair can leave a stale one behind.
	 *
	 * A process with no chat is remembered as such - that is the answer a screen of a process nobody has
	 * written about gets three times in a row - and the oldest is let go, so that a process that lives on
	 * does not gain an entry with every process it touches.
	 */
	private static function remember(string $workflowId, ?int $chatId): ?int
	{
		unset(self::$chatIds[$workflowId]);
		self::$chatIds[$workflowId] = $chatId;

		if (count(self::$chatIds) > self::CHAT_IDS_KEPT)
		{
			self::$chatIds = array_slice(self::$chatIds, -self::CHAT_IDS_KEPT, null, true);
		}

		return $chatId;
	}
}
