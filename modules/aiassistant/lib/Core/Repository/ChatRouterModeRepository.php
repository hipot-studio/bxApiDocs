<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Repository;

use Bitrix\AiAssistant\Core\Enum\RouterMode;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Model\AiAssistantProfileTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Throwable;

class ChatRouterModeRepository
{
	private const MODULE_ID = 'aiassistant';
	private const ENTITY_TYPE = 'chat';
	private const BLOCK_TYPE = 'chat_settings';
	private const DATA_KEY = 'router_mode';
	private const RIGHTS_MODE = 'NO_CHECK';
	private const VALUE_FIELD = 'mode';
	private const LOCK_NAME_PREFIX = 'aiassistant_router_mode_';

	public function get(int $chatId): RouterMode
	{
		if ($chatId <= 0)
		{
			return RouterMode::SingleTurn;
		}

		try
		{
			$row = AiAssistantProfileTable::query()
				->setSelect(['DATA_VALUE'])
				->where('ENTITY_TYPE', self::ENTITY_TYPE)
				->where('ENTITY_ID', (string)$chatId)
				->where('DATA_KEY', self::DATA_KEY)
				->setLimit(1)
				->fetch();

			if ($row === false)
			{
				return RouterMode::SingleTurn;
			}

			return $this->extractMode($row['DATA_VALUE'] ?? null);
		}
		catch (Throwable $e)
		{
			$this->getTracedLogger()->error(sprintf(
				'ChatRouterModeRepository::get failed for chatId %d: %s',
				$chatId,
				$e->getMessage(),
			));

			return RouterMode::SingleTurn;
		}
	}

	/**
	 * Tells whether the chat is left in the orchestrated mode: a refused write is reported to the
	 * caller instead of being guessed from a side signal. A chat already in the mode is answered
	 * from the read alone, so a repeated call writes nothing.
	 */
	public function setOrchestratedMode(int $chatId): bool
	{
		if ($chatId <= 0)
		{
			return false;
		}

		$connection = Application::getConnection();
		$lockName = self::LOCK_NAME_PREFIX . $chatId;

		if (!$connection->lock($lockName, 0))
		{
			return false;
		}

		try
		{
			$existing = AiAssistantProfileTable::query()
				->setSelect(['ID', 'DATA_VALUE'])
				->where('ENTITY_TYPE', self::ENTITY_TYPE)
				->where('ENTITY_ID', (string)$chatId)
				->where('DATA_KEY', self::DATA_KEY)
				->setLimit(1)
				->fetch();

			$isAlreadyOrchestrated = $existing !== false
				&& $this->extractMode($existing['DATA_VALUE'] ?? null) === RouterMode::Orchestrated
			;
			if ($isAlreadyOrchestrated)
			{
				return true;
			}

			$now = new DateTime();
			$payload = [self::VALUE_FIELD => RouterMode::Orchestrated->value];

			if ($existing !== false && isset($existing['ID']))
			{
				return AiAssistantProfileTable::update((int)$existing['ID'], [
					'DATA_VALUE' => $payload,
					'UPDATED_AT' => $now,
				])->isSuccess();
			}

			return AiAssistantProfileTable::add([
				'MODULE_ID' => self::MODULE_ID,
				'ENTITY_TYPE' => self::ENTITY_TYPE,
				'ENTITY_ID' => (string)$chatId,
				'BLOCK_TYPE' => self::BLOCK_TYPE,
				'DATA_KEY' => self::DATA_KEY,
				'DATA_VALUE' => $payload,
				'RIGHTS_MODE' => self::RIGHTS_MODE,
				'UPDATED_AT' => $now,
			])->isSuccess();
		}
		catch (Throwable $e)
		{
			$this->getTracedLogger()->error(sprintf(
				'ChatRouterModeRepository::setOrchestratedMode failed for chatId %d: %s',
				$chatId,
				$e->getMessage(),
			));

			return false;
		}
		finally
		{
			$connection->unlock($lockName);
		}
	}

	private function extractMode(mixed $dataValue): RouterMode
	{
		$value = is_array($dataValue) ? ($dataValue[self::VALUE_FIELD] ?? null) : null;

		if (!is_string($value))
		{
			return RouterMode::SingleTurn;
		}

		return RouterMode::tryFrom($value) ?? RouterMode::SingleTurn;
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}
}
