<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Repository;

use Bitrix\AiAssistant\Core\Model\MessageParamsTable;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\Im\Model\MessageTable;
use RuntimeException;

class AnswerVersionRepository
{
	private const BATCH_SIZE = 100;

	public function __construct(
		private readonly MessageParamsRepository $messageParamsRepository,
		private readonly AnswerVersionChatStateRepository $chatStateRepository,
	)
	{
	}

	public function getChain(int $triggerId): ?array
	{
		return $this->getByMessageIds([$triggerId])[$triggerId] ?? null;
	}

	/** @return array<int, array> Chains keyed by the original trigger ID. */
	public function getByMessageIds(array $messageIds): array
	{
		$sourceRows = $this->getRows($messageIds);
		$triggerIds = [];
		foreach ($sourceRows as $id => $row)
		{
			$params = $row['PARAMS'];
			if (array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $params))
			{
				$triggerIds[] = $id;
			}
			elseif (array_key_exists(MessageParamsRepository::ANSWER_VERSION_REF, $params))
			{
				$ref = $params[MessageParamsRepository::ANSWER_VERSION_REF];
				if (!is_array($ref) || !is_int($ref['triggerMessageId'] ?? null) || $ref['triggerMessageId'] <= 0)
				{
					throw new RuntimeException('Invalid answer version reference');
				}
				$triggerIds[] = $ref['triggerMessageId'];
			}
		}
		$triggerRows = $this->getRows($triggerIds);
		$chains = [];
		foreach ($sourceRows as $id => $row)
		{
			$params = $row['PARAMS'];
			$triggerId = array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $params)
				? $id
				: ($params[MessageParamsRepository::ANSWER_VERSION_REF]['triggerMessageId'] ?? null)
			;
			$trigger = $triggerRows[$triggerId] ?? null;
			if ($trigger === null)
			{
				continue;
			}
			if ((int)$row['CHAT_ID'] !== (int)$trigger['CHAT_ID'])
			{
				throw new RuntimeException('Answer version reference belongs to another chat');
			}
			if (!array_key_exists(MessageParamsRepository::ANSWER_VERSIONS, $trigger['PARAMS']))
			{
				throw new RuntimeException('Answer version reference has no chain');
			}
			$chain = $trigger['PARAMS'][MessageParamsRepository::ANSWER_VERSIONS];
			$this->validateChain($chain);
			$chains[$triggerId] = array_replace($chain, [
				'triggerMessageId' => $triggerId,
				'chatId' => (int)$trigger['CHAT_ID'],
			]);
		}

		return $chains;
	}

	public function getContinuation(int $turnId): ?array
	{
		$row = $this->getRows([$turnId])[$turnId] ?? null;
		if ($row === null || !array_key_exists(MessageParamsRepository::ANSWER_VERSION_CONTINUATION, $row['PARAMS']))
		{
			return null;
		}
		$snapshot = $row['PARAMS'][MessageParamsRepository::ANSWER_VERSION_CONTINUATION];
		if (!is_array($snapshot))
		{
			throw new RuntimeException('Invalid answer version continuation');
		}

		return $snapshot;
	}

	public function saveChain(int $triggerId, int $chatId, array $state): void
	{
		$this->validateChain($state);
		unset($state['triggerMessageId'], $state['chatId']);
		$this->saveParam($triggerId, $chatId, MessageParamsRepository::ANSWER_VERSIONS, $state);
	}

	public function saveOutputRef(int $messageId, int $chatId, array $ref): void
	{
		$triggerId = $ref['triggerMessageId'] ?? null;
		if (!is_int($triggerId) || $triggerId <= 0)
		{
			throw new RuntimeException('Invalid answer version reference');
		}
		$this->chatStateRepository->transaction($chatId, [$messageId, $triggerId], function () use (
			$messageId, $chatId, $triggerId, $ref,
		): void {
			$chain = $this->getChain($triggerId);
			if ($chain === null || $chain['chatId'] !== $chatId)
			{
				throw new RuntimeException('Answer version reference has no matching chain');
			}
			$this->saveParam($messageId, $chatId, MessageParamsRepository::ANSWER_VERSION_REF, $ref);
		});
	}

	public function saveContinuation(int $turnId, int $chatId, array $snapshot): void
	{
		$this->saveParam($turnId, $chatId, MessageParamsRepository::ANSWER_VERSION_CONTINUATION, $snapshot);
	}

	private function saveParam(int $messageId, int $chatId, string $key, array $value): void
	{
		$this->chatStateRepository->transaction($chatId, [$messageId], function () use (
			$messageId, $chatId, $key, $value,
		): void {
			$exists = MessageTable::query()
				->setSelect(['ID'])
				->where('ID', $messageId)
				->where('CHAT_ID', $chatId)
				->fetch()
			;
			if ($exists === false || $this->messageParamsRepository->transitionParam(
				$messageId,
				$chatId,
				$key,
				static fn(): array => ['value' => $value, 'result' => true],
			) !== true)
			{
				throw new RuntimeException('Cannot save answer version message state');
			}
		});
	}

	private function getRows(array $messageIds): array
	{
		foreach ($messageIds as $id)
		{
			if (!is_int($id) || $id <= 0)
			{
				throw new RuntimeException('Invalid answer version message identifier');
			}
		}
		$result = [];
		foreach (array_chunk(array_values(array_unique($messageIds)), self::BATCH_SIZE) as $chunk)
		{
			$messages = MessageTable::query()
				->setSelect(['ID', 'CHAT_ID'])
				->whereIn('ID', $chunk)
				->fetchAll()
			;
			$chats = array_column($messages, 'CHAT_ID', 'ID');
			foreach ($messages as $message)
			{
				$result[(int)$message['ID']] = $message + ['PARAMS' => []];
			}
			$rows = MessageParamsTable::query()
				->setSelect(['ID', 'CHAT_ID', 'PARAMS'])
				->whereIn('ID', $chunk)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$id = (int)$row['ID'];
				if (!isset($chats[$id]))
				{
					continue;
				}
				if ((int)$row['CHAT_ID'] !== (int)$chats[$id] || !is_array($row['PARAMS']))
				{
					throw new RuntimeException('Invalid answer version message state');
				}
				$result[$id] = $row;
			}
		}

		return $result;
	}

	private function validateChain(mixed $state): void
	{
		if (!is_array($state) || ($state['schemaVersion'] ?? null) !== 1)
		{
			throw new RuntimeException('Unsupported answer version chain state');
		}
	}
}
