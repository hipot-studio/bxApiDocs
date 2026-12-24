<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;

class MessageFilter
{
	public int $chatId;
	public int $beforeMessageId;

	/** @var MessageType[] */
	public array $onlyMessageTypes;

	public function __construct(int $chatId, int $beforeMessageId, ?array $onlyMessageTypes)
	{
		$this->chatId = $chatId;
		$this->beforeMessageId = $beforeMessageId;
		$this->onlyMessageTypes = $onlyMessageTypes ?? [];
	}

	public function getConditionTree(): ConditionTree
	{
		$conditionsTree = new ConditionTree();
		$conditionsTree->where('CHAT_ID', $this->chatId);
		$conditionsTree->where('ID', '<', $this->beforeMessageId);
		if (!empty($this->onlyMessageTypes))
		{
			$conditionsTree->whereIn('TYPE', array_map(fn($type) => $type->value, $this->onlyMessageTypes));
		}

		return $conditionsTree;
	}
}
