<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot\Title;

use Bitrix\Im\Internals\ChatIndex;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Chat\Param\Params;
use Bitrix\Im\V2\Pull\Event\SetCopilotTitle;
use Bitrix\Im\V2\Sync;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\Text\Emoji;
use Throwable;

class DefaultTitleWriter
{
	private Connection $connection;
	private static bool $unsupportedStorageLogged = false;

	public function __construct(?Connection $connection = null)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	public function canUseTransactions(): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$supported = $this->supportsStorage();
			if (!$supported && !self::$unsupportedStorageLogged)
			{
				self::$unsupportedStorageLogged = true;
				try
				{
					(new LoggerFactory())->createById('im.copilot.default_title')?->warning(
						'Copilot title generation skipped: unsupported transactional storage',
					);
				}
				catch (Throwable)
				{
					// A logger failure must not interrupt message delivery.
				}
			}

			return $supported;
		}
		catch (Throwable)
		{
			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function supportsStorage(): bool
	{
		if ($this->connection->getType() === 'pgsql')
		{
			return true;
		}

		if ($this->connection->getType() !== 'mysql')
		{
			return false;
		}

		$rows = $this->connection->query($this->sql(
			'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES'
			. ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?@)',
			['b_im_chat', 'b_im_chat_param'],
		))->fetchAll();
		$engines = [];
		foreach ($rows as $row)
		{
			$engines[$row['TABLE_NAME']] = strtoupper((string)$row['ENGINE']);
		}

		return ($engines['b_im_chat'] ?? '') === 'INNODB'
			&& ($engines['b_im_chat_param'] ?? '') === 'INNODB';
	}

	public function rememberLegacyDraftOrigin(CopilotChat $chat, string $expectedTitle): bool
	{
		if ($chat->getChatId() <= 0 || !$this->isLegacyTitle($expectedTitle))
		{
			return false;
		}

		$transactionStarted = false;
		$commitAttempted = false;
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (!$this->supportsStorage())
			{
				return false;
			}
			$this->connection->startTransaction();
			$transactionStarted = true;
			$row = $this->connection->query($this->sql(
				'SELECT TYPE, TITLE FROM b_im_chat WHERE ID = ?i FOR UPDATE',
				$chat->getChatId(),
			))->fetch();
			$params = $this->lockParams($chat->getChatId());
			if (!$row || trim((string)$row['TYPE']) !== Chat::IM_TYPE_COPILOT
				|| Emoji::decode((string)$row['TITLE']) !== $expectedTitle
				|| isset($params[Params::COPILOT_TITLE_IS_DEFAULT])
				|| in_array('Y', $params[Params::COPILOT_TITLE_IS_CUSTOM] ?? [], true)
				|| !in_array('Y', $params[Params::IS_COPILOT_DRAFT] ?? [], true)
				|| isset($params[Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN]))
			{
				$this->rollback();

				return false;
			}
			$this->setParam($chat->getChatId(), Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN, $params);
			$commitAttempted = true;
			$this->connection->commitTransaction();
			$transactionStarted = false;

			return true;
		}
		catch (Throwable $exception)
		{
			if ($transactionStarted)
			{
				$this->rollback($commitAttempted);
			}
			$this->logFailure($chat->getChatId(), $exception);

			return false;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The supported callers invoke this operation outside a caller-owned transaction.
	 */
	public function write(
		CopilotChat $chat,
		string $newTitle,
		string $expectedTitle,
		TitleWriteMode $mode,
	): bool
	{
		$newTitle = mb_substr(trim($newTitle), 0, 255);
		if ($chat->getChatId() <= 0 || $newTitle === '')
		{
			return false;
		}

		$transactionStarted = false;
		$commitAttempted = false;
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			try
			{
				if (!$this->supportsStorage())
				{
					return false;
				}

				$this->connection->startTransaction();
				$transactionStarted = true;
				$row = $this->connection->query($this->sql(
					'SELECT ID, TYPE, TITLE FROM b_im_chat WHERE ID = ?i FOR UPDATE',
					$chat->getChatId(),
				))->fetch();
				$params = $this->lockParams($chat->getChatId());

				if (
					!$row
					|| trim((string)$row['TYPE']) !== Chat::IM_TYPE_COPILOT
					|| Emoji::decode((string)$row['TITLE']) !== $expectedTitle
					|| !$this->isAllowed($params, $expectedTitle, $mode)
				)
				{
					$this->rollback($commitAttempted);

					return false;
				}

				$this->connection->queryExecute($this->sql(
					'UPDATE b_im_chat SET TITLE = ?s WHERE ID = ?i',
					Emoji::encode($newTitle),
					$chat->getChatId(),
				));

				if ($mode === TitleWriteMode::Preliminary && !isset($params[Params::COPILOT_TITLE_IS_DEFAULT]))
				{
					$this->setParam($chat->getChatId(), Params::COPILOT_TITLE_IS_DEFAULT, $params);
				}
				$this->setParam($chat->getChatId(), Params::COPILOT_TITLE_IS_CUSTOM, $params);
				$this->connection->queryExecute($this->sql(
					'DELETE FROM b_im_chat_param WHERE CHAT_ID = ?i AND PARAM_NAME = ?s',
					$chat->getChatId(),
					Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN,
				));
				if ($mode === TitleWriteMode::Final)
				{
					$this->connection->queryExecute($this->sql(
						'DELETE FROM b_im_chat_param WHERE CHAT_ID = ?i AND PARAM_NAME = ?s',
						$chat->getChatId(),
						Params::COPILOT_TITLE_IS_DEFAULT,
					));
				}

				$commitAttempted = true;
				$this->connection->commitTransaction();
				$transactionStarted = false;
			}
			catch (Throwable $exception)
			{
				if ($transactionStarted)
				{
					$this->rollback($commitAttempted);
				}
				$this->logFailure($chat->getChatId(), $exception);

				return false;
			}

			try
			{
				$current = $this->readCurrentState($chat->getChatId());
				if ($current !== null)
				{
					$this->updateObjects($chat, $current['title']);
					if ($this->isCurrentTransition($current, $newTitle, $mode))
					{
						$this->notify($chat, $newTitle, $mode);
					}
				}
			}
			catch (Throwable $exception)
			{
				$this->logFailure($chat->getChatId(), $exception);
			}

			return true;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function readCurrentState(int $chatId): ?array
	{
		$rows = $this->connection->query($this->sql(
			'SELECT c.TYPE, c.TITLE, p.PARAM_NAME, p.PARAM_VALUE FROM b_im_chat c'
			. ' LEFT JOIN b_im_chat_param p ON p.CHAT_ID = c.ID AND p.PARAM_NAME IN (?@)'
			. ' WHERE c.ID = ?i',
			[Params::COPILOT_TITLE_IS_DEFAULT, Params::COPILOT_TITLE_IS_CUSTOM],
			$chatId,
		))->fetchAll();
		if ($rows === [])
		{
			return null;
		}
		$params = [];
		foreach ($rows as $row)
		{
			if ($row['PARAM_NAME'] !== null)
			{
				$params[$row['PARAM_NAME']][] = $row['PARAM_VALUE'];
			}
		}

		return [
			'type' => trim((string)$rows[0]['TYPE']),
			'title' => Emoji::decode((string)$rows[0]['TITLE']),
			'params' => $params,
		];
	}

	private function isCurrentTransition(array $current, string $title, TitleWriteMode $mode): bool
	{
		if ($current['type'] !== Chat::IM_TYPE_COPILOT || $current['title'] !== $title)
		{
			return false;
		}
		$params = $current['params'];
		$hasDefault = isset($params[Params::COPILOT_TITLE_IS_DEFAULT]);
		$isDefault = $hasDefault && !array_diff($params[Params::COPILOT_TITLE_IS_DEFAULT], ['Y']);
		$isCustom = in_array('Y', $params[Params::COPILOT_TITLE_IS_CUSTOM] ?? [], true);

		return match ($mode) {
			TitleWriteMode::Preliminary => $isDefault && $isCustom,
			TitleWriteMode::Final => !$hasDefault && $isCustom,
		};
	}

	private function lockParams(int $chatId): array
	{
		$rows = $this->connection->query($this->sql(
			'SELECT ID, PARAM_NAME, PARAM_VALUE FROM b_im_chat_param'
			. ' WHERE CHAT_ID = ?i AND PARAM_NAME IN (?@) FOR UPDATE',
			$chatId,
			[
				Params::COPILOT_TITLE_IS_DEFAULT,
				Params::COPILOT_TITLE_IS_CUSTOM,
				Params::IS_COPILOT_DRAFT,
				Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN,
			],
		))->fetchAll();
		$params = [];
		foreach ($rows as $row)
		{
			$params[$row['PARAM_NAME']][] = $row['PARAM_VALUE'];
		}

		return $params;
	}

	private function isAllowed(array $params, string $title, TitleWriteMode $mode): bool
	{
		$hasDefault = isset($params[Params::COPILOT_TITLE_IS_DEFAULT]);
		$isDefault = $hasDefault && !array_diff($params[Params::COPILOT_TITLE_IS_DEFAULT], ['Y']);
		$isCustom = in_array('Y', $params[Params::COPILOT_TITLE_IS_CUSTOM] ?? [], true);

		return match ($mode) {
			TitleWriteMode::Preliminary => !$isCustom && (
				$isDefault
				|| (!$hasDefault
					&& (in_array('Y', $params[Params::IS_COPILOT_DRAFT] ?? [], true)
						|| in_array('Y', $params[Params::COPILOT_TITLE_LEGACY_DRAFT_ORIGIN] ?? [], true))
					&& $this->isLegacyTitle($title))
			),
			TitleWriteMode::Final => $isDefault || (!$hasDefault && !$isCustom && $this->isLegacyTitle($title)),
		};
	}

	private function isLegacyTitle(string $title): bool
	{
		$template = CopilotChat::getTitleTemplate();
		if ($template === null || $template === '')
		{
			return false;
		}

		$pattern = str_replace(preg_quote('#NUMBER#', '/'), '[0-9]+', preg_quote($template, '/'));

		return preg_match('/\A' . $pattern . '\z/u', $title) === 1;
	}

	private function setParam(int $chatId, string $name, array $params): void
	{
		if (isset($params[$name]))
		{
			$this->connection->queryExecute($this->sql(
				'UPDATE b_im_chat_param SET PARAM_VALUE = ?s WHERE CHAT_ID = ?i AND PARAM_NAME = ?s',
				'Y',
				$chatId,
				$name,
			));
		}
		else
		{
			$this->connection->add('b_im_chat_param', [
				'CHAT_ID' => $chatId,
				'PARAM_NAME' => $name,
				'PARAM_VALUE' => 'Y',
			]);
		}
	}

	private function rollback(bool $commitAttempted = false): void
	{
		try
		{
			if ($commitAttempted)
			{
				// Native top-level commit decrements its level before executing COMMIT.
				$this->connection->query('ROLLBACK');
			}
			else
			{
				$this->connection->rollbackTransaction();
			}
		}
		catch (Throwable)
		{
			try
			{
				$this->connection->disconnect();
			}
			catch (Throwable)
			{
				// A failed connection must never lead to external effects.
			}
		}
	}

	protected function updateObjects(CopilotChat $chat, string $title): void
	{
		$fields = ['TITLE' => $title];
		$chat->onAfterOrmUpdate($fields);
		Chat::updateStateAfterOrmEvent($chat->getChatId(), $fields);
		Chat::cleanCache($chat->getChatId(), false);
		$rows = $this->connection->query($this->sql(
			'SELECT ID, CHAT_ID, PARAM_NAME, PARAM_VALUE, PARAM_JSON FROM b_im_chat_param'
			. ' WHERE CHAT_ID = ?i AND PARAM_NAME IN (?@)',
			$chat->getChatId(),
			[Params::COPILOT_TITLE_IS_DEFAULT, Params::COPILOT_TITLE_IS_CUSTOM],
		))->fetchAll();
		$fresh = Params::loadWithoutChat($rows)->setChatId($chat->getChatId());
		$fresh->setIsCreated(false);
		foreach ($rows as $row)
		{
			$fresh->get($row['PARAM_NAME'])?->load($row);
		}
		foreach ([
			Params::getInstance($chat->getChatId()),
			$chat->getChatParams(),
			Chat::getInstance($chat->getChatId())->getChatParams(),
		] as $params)
		{
			$this->synchronizeFlags($params, $fresh);
		}
		Params::cleanCache($chat->getChatId());
	}

	private function synchronizeFlags(Params $params, Params $fresh): void
	{
		$values = $params->getArrayCopy();
		foreach ([Params::COPILOT_TITLE_IS_DEFAULT, Params::COPILOT_TITLE_IS_CUSTOM] as $name)
		{
			$flag = $fresh->get($name);
			if ($flag === null)
			{
				unset($values[$name]);
			}
			else
			{
				$values[$name] = $flag;
			}
		}
		// ArrayObject replaces local values without marking removed flags for a later database delete.
		$params->exchangeArray($values);
	}

	protected function notify(CopilotChat $chat, string $title, TitleWriteMode $mode): void
	{
		$current = $this->readCurrentState($chat->getChatId());
		if ($current === null)
		{
			return;
		}
		if (!$this->isCurrentTransition($current, $title, $mode))
		{
			$this->updateObjects($chat, $current['title']);

			return;
		}

		if (!$chat->isDraftChat())
		{
			ChatTable::updateIndexRecord(ChatIndex::create()->setChatId($chat->getChatId()));
		}

		$userIds = $chat->getRelations()->filterActive()->getUserIds();
		foreach ($userIds as $userId)
		{
			\CIMContactList::CleanChatCache($userId);
		}
		Sync\Logger::getInstance()->add(
			new Sync\Event(Sync\Event::ADD_EVENT, Sync\Event::CHAT_ENTITY, $chat->getChatId()),
			$userIds,
			$chat,
			false,
		);
		foreach (\GetModuleEvents('im', 'OnChatRename', true) as $handler)
		{
			\ExecuteModuleEventEx($handler, [
				$chat->getChatId(),
				$title,
				$chat->getEntityType(),
				$chat->getEntityId(),
				0,
			]);
		}

		$current = $this->readCurrentState($chat->getChatId());
		if ($current === null)
		{
			return;
		}
		if (!$this->isCurrentTransition($current, $title, $mode))
		{
			$this->updateObjects($chat, $current['title']);

			return;
		}

		if (Loader::includeModule('pull'))
		{
			\Bitrix\Pull\Event::add($userIds, [
				'module_id' => 'im',
				'command' => 'chatRename',
				'params' => [
					'chatId' => $chat->getChatId(),
					'name' => $title,
					'isDefault' => $mode === TitleWriteMode::Preliminary,
				],
				'extra' => \Bitrix\Im\Common::getPullExtra(),
			]);
			(new SetCopilotTitle($chat, $title, $mode === TitleWriteMode::Preliminary))->send();
			\Bitrix\Pull\Event::send();
		}
	}

	private function sql(string $template, mixed ...$values): string
	{
		$expression = new SqlExpression($template, ...$values);
		$expression->setConnection($this->connection);

		return $expression->compile();
	}

	private function logFailure(int $chatId, Throwable $exception): void
	{
		try
		{
			(new LoggerFactory())->createById('im.copilot.default_title')?->warning('Copilot title write failed', [
				'chatId' => $chatId,
				'code' => (string)$exception->getCode(),
			]);
		}
		catch (Throwable)
		{
			// A logger failure must not interrupt message delivery.
		}
	}
}
