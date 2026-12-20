<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot;

use Bitrix\Im\Model\ChatParamTable;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Chat\Copilot\Title\DefaultTitleWriter;
use Bitrix\Im\V2\Chat\Copilot\Title\TitleWriteMode;
use Bitrix\Im\V2\Chat\Param\Params;
use Bitrix\Im\V2\Chat\Param\Param;
use Bitrix\Im\V2\Pull\Event\SetCopilotTitle;
use Bitrix\Main\Application;

class CopilotTitle
{
	protected int $chatId;
	protected Params $params;

	public function __construct(int $chatId)
	{
		$this->chatId = $chatId;
		$this->params = Params::getInstance($chatId);
	}

	public function isCustom(): bool
	{
		return (bool)$this->getCurrentParams()->get(Params::COPILOT_TITLE_IS_CUSTOM)?->getValue();
	}

	public function applyFinal(string $title): bool
	{
		$chat = $this->getChat();
		$title = mb_substr(trim($title), 0, 255);
		if (!$chat instanceof CopilotChat || $title === '')
		{
			return false;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = ChatTable::query()->setSelect(['TITLE'])->where('ID', $this->chatId)->fetch();
		}
		catch (\Throwable)
		{
			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
		if (!$row)
		{
			return false;
		}

		return (new DefaultTitleWriter())->write($chat, $title, (string)$row['TITLE'], TitleWriteMode::Final);
	}

	public function canGenerateFinal(): bool
	{
		return $this->isDefault() && (new DefaultTitleWriter())->canUseTransactions();
	}

	public function isDefault(): bool
	{
		$chat = $this->getChat();
		if (!$chat instanceof CopilotChat)
		{
			return false;
		}

		$params = $this->getCurrentParams();
		$default = $params->get(Params::COPILOT_TITLE_IS_DEFAULT);
		if ($default !== null)
		{
			return (bool)$default->getValue();
		}

		if ((bool)$params->get(Params::COPILOT_TITLE_IS_CUSTOM)?->getValue())
		{
			return false;
		}

		$template = CopilotChat::getTitleTemplate();
		if ($template === null || $template === '')
		{
			return false;
		}

		$pattern = str_replace(preg_quote('#NUMBER#', '/'), '[0-9]+', preg_quote($template, '/'));

		return preg_match('/\A' . $pattern . '\z/u', $chat->getTitle() ?? '') === 1;
	}

	public function isDefaultMarked(): bool
	{
		if (!$this->getChat() instanceof CopilotChat)
		{
			return false;
		}

		return (bool)$this->getCurrentParams()->get(Params::COPILOT_TITLE_IS_DEFAULT)?->getValue();
	}

	public function hasLegacyDraftOrigin(): bool
	{
		if (!$this->getChat() instanceof CopilotChat)
		{
			return false;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return ChatParamTable::query()
				->where('CHAT_ID', $this->chatId)
				->where('PARAM_NAME', Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN)
				->where('PARAM_VALUE', 'Y')
				->fetch() !== false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function markDefault(): void
	{
		if ($this->chatId <= 0 || !$this->getChat() instanceof CopilotChat)
		{
			return;
		}

		$this->params = $this->getCurrentParams();
		$this->params->addParamByName(Params::COPILOT_TITLE_IS_DEFAULT, true);
	}

	public function dropDefault(): bool
	{
		if ($this->chatId <= 0 || !$this->getChat() instanceof CopilotChat)
		{
			return false;
		}

		$connection = Application::getConnection();
		ChatParamTable::deleteBatch([
			'=CHAT_ID' => $this->chatId,
			'=PARAM_NAME' => Params::COPILOT_TITLE_IS_DEFAULT,
		]);
		$removed = $connection->getAffectedRowsCount() > 0;
		ChatParamTable::deleteBatch([
			'=CHAT_ID' => $this->chatId,
			'=PARAM_NAME' => Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN,
		]);
		Params::cleanCache($this->chatId);
		$this->params = $this->getCurrentParams();

		return $removed;
	}

	protected function getChat(): Chat
	{
		return Chat::getInstance($this->chatId);
	}

	protected function getCurrentParams(): Params
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$rows = ChatParamTable::query()
				->setSelect(['ID', 'CHAT_ID', 'PARAM_NAME', 'PARAM_VALUE', 'PARAM_JSON'])
				->where('CHAT_ID', $this->chatId)
				->whereIn('PARAM_NAME', [Params::COPILOT_TITLE_IS_DEFAULT, Params::COPILOT_TITLE_IS_CUSTOM])
				->fetchAll()
			;
			$params = Params::loadWithoutChat($rows)->setChatId($this->chatId);
			$params->setIsCreated(false);

			return $params;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function markAsCustom(): void
	{
		if (!$this->chatId)
		{
			return;
		}

		$chat = Chat::getInstance($this->chatId);
		Chat\CopilotChat::activateDraftIfNeeded($chat);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$custom = new Param();
			$custom->setType(Param::TYPE_BOOL);
			$row = ChatParamTable::query()->setSelect(['*'])
				->where('CHAT_ID', $this->chatId)->where('PARAM_NAME', Params::COPILOT_TITLE_IS_CUSTOM)->fetch();
			if ($row)
			{
				$custom->load($row);
			}
			$custom->setChatId($this->chatId)->setName(Params::COPILOT_TITLE_IS_CUSTOM)->setValue(true);
			if (!$custom->save()->isSuccess())
			{
				return;
			}

			$this->dropDefault();
			$synced = [];
			foreach ([$this->params, Params::getInstance($this->chatId), $chat->getChatParams()] as $params)
			{
				if (in_array($params, $synced, true))
				{
					continue;
				}
				$values = $params->getArrayCopy();
				unset($values[Params::COPILOT_TITLE_IS_DEFAULT]);
				$values[Params::COPILOT_TITLE_IS_CUSTOM] = $custom;
				$params->exchangeArray($values);
				$synced[] = $params;
			}
			$this->sendPush($chat);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	protected function sendPush(Chat $chat): void
	{
		$row = ChatTable::query()->setSelect(['TITLE'])->where('ID', $this->chatId)->fetch();
		if ($row)
		{
			(new SetCopilotTitle($chat, (string)$row['TITLE']))->send();
		}
	}
}
