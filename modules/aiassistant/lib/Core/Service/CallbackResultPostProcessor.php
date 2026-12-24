<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AiAssistant\Core\Dto\CallbackDataDto;
use Bitrix\AiAssistant\Core\Factory\WebhookCommandFactory;
use Bitrix\AiAssistant\Core\Repository\MessageParamsRepository;
use Bitrix\AiAssistant\Core\Service\Command\SendContextualStatus;
use Bitrix\AiAssistant\Core\Service\Command\BaseCommand;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Disk\File;
use Bitrix\Im\Model\MessageParamTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Entity\File\FileCollection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;

class CallbackResultPostProcessor
{
	/**
	 * The set is read in parts: the ids come from the body of an answer of the AI service and are
	 * limited by nothing on the way, so one query by the whole list could outgrow what the database
	 * takes.
	 */
	private const DISK_READ_CHUNK_SIZE = 500;
	public const FILE_CONTEXT_PARAM = 'AI_ASSISTANT_FILE_CONTEXT_ID';
	private ?string $publishingFileContext = null;
	private bool $reuseVersionedMessage = false;
	private ?array $versionedProgress = null;

	public function __construct(private readonly MessageParamsRepository $messageParamsRepository)
	{
	}

	/**
	 * @param int[]|null $tailFileIds what the file tail is left to deliver, as the published answer
	 *                                reported it. null means there is no report to read: the tail owns
	 *                                the whole set and takes it from `outbound_files` of the body.
	 */
	public function process(
		CallbackDataDto $callbackData,
		int $messageId,
		?array $tailFileIds = null,
	): void
	{
		try
		{
			$this->deliverOutboundFiles($callbackData, $tailFileIds);
		}
		catch (\Throwable $e)
		{
			// The files are the last of the terminal steps to be owned by anyone, and the three below
			// know nothing about them: a set the AI service made unreadable must cost its own files and
			// not the commands, the copilot data and the system event of the same answer.
			$this->getTracedLogger()->error(sprintf(
				'deliverOutboundFiles: the delivery failed for chat %d, the files of the answer are lost: %s: %s',
				$callbackData->chatContext->chatId,
				$e::class,
				$e->getMessage(),
			));
		}

		$this->processCommands($callbackData, $messageId, isTerminalCallback: true);
		$this->processCopilotData($callbackData, $messageId);
		$this->processSystemEvent($callbackData);
	}

	/** Delivers under the caller's pending lock; a failed receipt keeps the session retryable. */
	public function deliverVersionedFiles(CallbackDataDto $data, array $pendingFileIds, callable $record): bool
	{
		return $this->deliverFiles($data, $pendingFileIds, $record, false);
	}

	/** Ordinary answers skip invalid files while keeping publication failures retryable. */
	public function deliverOrdinaryFiles(CallbackDataDto $data, array $pendingFileIds): bool
	{
		return $this->deliverFiles($data, $pendingFileIds, static fn(): bool => true, true);
	}

	private function deliverFiles(
		CallbackDataDto $data, array $pendingFileIds, callable $record, bool $skipInvalidFiles,
	): bool
	{
		$chatId = $data->chatContext->chatId;
		$contextId = (string)$data->chatContext->contextId;
		$remaining = array_values(array_unique(array_map('intval', $pendingFileIds)));
		foreach ($this->findDeliveredFileMessages($chatId, $contextId) as $messageId => $fileIds)
		{
			$delivered = array_values(array_intersect($remaining, $fileIds));
			if ($delivered === [])
			{
				continue;
			}
			if (
				!$this->getMessageParamsRepository()->setGroupFileOwnerContextId($messageId, $chatId, $contextId)
				|| !$record($messageId, $delivered)
			)
			{
				return false;
			}
			$remaining = array_values(array_diff($remaining, $delivered));
		}
		if ($remaining === [])
		{
			return true;
		}
		if (!Loader::includeModule('disk') || !Loader::includeModule('im'))
		{
			return $skipInvalidFiles;
		}
		$folderId = (int)$this->resolveChatFolderId($chatId);
		$files = $folderId > 0 ? $this->loadChatDiskFiles($remaining, $chatId) : [];
		$allowed = [];
		foreach ($remaining as $fileId)
		{
			if ($folderId <= 0 || !isset($files[$fileId]) || (int)$files[$fileId]->getParentId() !== $folderId)
			{
				if (!$skipInvalidFiles)
				{
					return false;
				}

				continue;
			}
			$allowed[] = $fileId;
		}
		if (count($allowed) !== count($remaining))
		{
			$this->getTracedLogger()->error(sprintf(
				'deliverOrdinaryFiles: rejected %d file(s) for chat %d folder %d',
				count($remaining) - count($allowed), $chatId, $folderId,
			));
		}
		$remaining = $allowed;
		if ($remaining === [])
		{
			return true;
		}
		foreach ($remaining as $fileId)
		{
			$this->markFileReady($files[$fileId]);
		}
		$this->publishingFileContext = $contextId;
		try
		{
			$messageId = $this->sendFileMessage($chatId, $data->chatContext->botId, $remaining);
		}
		finally
		{
			$this->publishingFileContext = null;
		}

		if ($messageId <= 0)
		{
			return false;
		}
		$storedFiles = $this->findDeliveredFileMessages($chatId, $contextId)[$messageId] ?? [];
		$delivered = array_values(array_intersect($remaining, $storedFiles));

		return $delivered !== []
			&& $this->getMessageParamsRepository()->setGroupFileOwnerContextId($messageId, $chatId, $contextId)
			&& $record($messageId, $delivered)
			&& array_diff($remaining, $delivered) === [];
	}

	public function areFilesDelivered(int $chatId, string $contextId, array $fileIds): bool
	{
		if ($fileIds === [])
		{
			return true;
		}
		$remaining = $fileIds;
		foreach ($this->findDeliveredFileMessages($chatId, $contextId) as $messageId => $delivered)
		{
			if ($this->getMessageParamsRepository()->getGroupFileOwnerContextId($messageId) === $contextId)
			{
				$remaining = array_diff($remaining, $delivered);
			}
		}

		return $remaining === [];
	}

	public function recoverVersionedFiles(int $chatId, string $contextId, callable $record): bool
	{
		foreach ($this->findDeliveredFileMessages($chatId, $contextId) as $messageId => $fileIds)
		{
			if (!$this->getMessageParamsRepository()->setGroupFileOwnerContextId($messageId, $chatId, $contextId)
				|| !$record($messageId, $fileIds))
			{
				return false;
			}
		}

		return true;
	}

	/** @return array<int, int[]> */
	protected function findDeliveredFileMessages(int $chatId, string $contextId): array
	{
		if ($contextId === '')
		{
			return [];
		}
		$ids = array_column(MessageParamTable::query()
			->setSelect(['MESSAGE_ID'])
			->where('PARAM_NAME', self::FILE_CONTEXT_PARAM)
			->where('PARAM_VALUE', $contextId)
			->where('MESSAGE.CHAT_ID', $chatId)
			->fetchAll(), 'MESSAGE_ID');
		$result = [];
		if ($ids !== [])
		{
			foreach (MessageParamTable::query()->setSelect(['MESSAGE_ID', 'PARAM_VALUE'])
				->whereIn('MESSAGE_ID', $ids)->where('PARAM_NAME', 'FILE_ID')->fetchAll() as $row)
			{
				$result[(int)$row['MESSAGE_ID']][] = (int)$row['PARAM_VALUE'];
			}
		}

		return $result;
	}

	/** The caller owns the pending lock and has freshly verified the terminal attempt. */
	public function processVersionedCommandsWithProgress(
		CallbackDataDto $data, int $messageId, string $attemptId, callable $bind, callable $record,
	): void
	{
		$steps = $this->terminalCommands($data, $messageId, true, true);
		$copilot = $this->copilotCommandData($data, $messageId, true);
		if ($copilot !== null)
		{
			$steps[] = ['command' => 'showCopilotMessage', 'commandData' => $copilot];
		}
		$event = $this->systemEvent($data);
		if ($event !== null)
		{
			$steps[] = ['event' => $event];
		}
		$fingerprint = hash('sha256', serialize($this->canonicalize([
			$attemptId, get_object_vars($data->chatContext), $messageId, $steps,
		])));
		$progress = $bind($fingerprint, count($steps));
		if (!is_array($progress) || ($progress['fingerprint'] ?? null) !== $fingerprint
			|| ($progress['total'] ?? null) !== count($steps) || !is_int($progress['completed'] ?? null)
			|| $progress['completed'] < 0 || $progress['completed'] > count($steps))
		{
			throw new \RuntimeException('Callback post-processing plan is unavailable');
		}
		$tokens = [];
		foreach ($steps as $index => $step)
		{
			if ($index >= $progress['completed'] && ($step['command'] ?? null) === 'showSupportMessage'
				|| ($index >= $progress['completed'] && ($step['command'] ?? null) === 'showCopilotMessage'
					&& $messageId === (int)($data->sessionData['messageId'] ?? $data->chatContext->lastMessageId)))
			{
				$tokens[] = hash('sha256', $fingerprint . ':' . ($index + 1));
			}
		}
		$this->versionedProgress = [
			'fingerprint' => $fingerprint, 'completed' => $progress['completed'], 'step' => 0,
			'record' => $record, 'published' => $this->findCommandPublications($data, $tokens),
		];
		try
		{
			$this->processVersionedCommands($data, $messageId);
			if ($this->versionedProgress['step'] !== count($steps))
			{
				throw new \RuntimeException('Callback post-processing plan did not finish');
			}
		}
		finally
		{
			$this->versionedProgress = null;
		}
	}

	private function canonicalize(mixed $value): mixed
	{
		if (!is_array($value))
		{
			return $value;
		}
		if (!array_is_list($value))
		{
			ksort($value, SORT_STRING);
		}
		foreach ($value as &$entry)
		{
			$entry = $this->canonicalize($entry);
		}
		unset($entry);

		return $value;
	}

	/** @return array<string, array> */
	protected function findCommandPublications(CallbackDataDto $data, array $tokens): array
	{
		$result = [];
		foreach (array_chunk($tokens, self::DISK_READ_CHUNK_SIZE) as $chunk)
		{
			$rows = MessageParamTable::query()
				->setSelect(['MESSAGE_ID', 'PARAM_VALUE', 'MESSAGE_TEXT' => 'MESSAGE.MESSAGE',
					'CHAT_ID' => 'MESSAGE.CHAT_ID', 'AUTHOR_ID' => 'MESSAGE.AUTHOR_ID', 'NOTIFY_TYPE' => 'MESSAGE.NOTIFY_TYPE'])
				->where('PARAM_NAME', BaseCommand::PUBLICATION_PARAM)
				->whereIn('PARAM_VALUE', $chunk)
				->where('MESSAGE.CHAT_ID', $data->chatContext->chatId)
				->where('MESSAGE.AUTHOR_ID', $data->chatContext->botId)
				->setLimit(count($chunk) + 1)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$token = $row['PARAM_VALUE'];
				if (isset($result[$token]))
				{
					throw new \RuntimeException('Callback command publication is ambiguous');
				}
				$result[$token] = $row;
			}
		}

		$material = BaseCommand::readPublicationParams(array_column($result, 'MESSAGE_ID'));
		foreach ($result as &$row)
		{
			$row['MATERIAL'] = $material[(int)$row['MESSAGE_ID']] ?? [];
		}
		unset($row);

		return $result;
	}

	public function processVersionedCommands(CallbackDataDto $data, int $messageId): void
	{
		$this->reuseVersionedMessage = $messageId !== (int)($data->sessionData['messageId']
			?? $data->chatContext->lastMessageId);
		try
		{
			$this->processCommands($data, $messageId, true);
			$this->processCopilotData($data, $messageId);
			$this->processSystemEvent($data);
		}
		finally
		{
			$this->reuseVersionedMessage = false;
		}
	}

	public function processCommands(
		CallbackDataDto $callbackData,
		int $messageId,
		bool $isTerminalCallback,
	): void
	{
		foreach ($this->terminalCommands($callbackData, $messageId, $isTerminalCallback) as $entry)
		{
			$this->processCommand($callbackData, $entry['command'], $entry['commandData']);
		}
	}

	private function terminalCommands(
		CallbackDataDto $data, int $messageId, bool $terminal = true, bool $versioned = false,
	): array
	{
		$commands = $data->responseBody['commands'] ?? null;
		if (!is_array($commands) || $commands === [])
		{
			return [];
		}
		$result = [];
		foreach ($commands as $commandEntry)
		{
			if (!is_array($commandEntry) || !isset($commandEntry['command'], $commandEntry['commandData']))
			{
				continue;
			}
			if (!is_array($commandEntry['commandData']))
			{
				continue;
			}

			if ($terminal && $commandEntry['command'] === SendContextualStatus::COMMAND_NAME)
			{
				continue;
			}

			// A callback command must only target the message created for this callback.
			$commandData = [...$commandEntry['commandData'], 'messageId' => $messageId];
			unset($commandData[BaseCommand::PUBLICATION_ARGS]);
			if ($commandEntry['command'] === 'showCopilotMessage')
			{
				$commandData['reuseVersionedMessage'] = $this->reuseVersionedMessage
					|| ($versioned && $messageId !== (int)($data->sessionData['messageId']
						?? $data->chatContext->lastMessageId));
			}
			$result[] = ['command' => (string)$commandEntry['command'], 'commandData' => $commandData];
		}

		return $result;
	}

	/**
	 * @param int[]|null $tailFileIds
	 */
	protected function deliverOutboundFiles(
		CallbackDataDto $callbackData,
		?array $tailFileIds = null,
	): void
	{
		$fileIds = $this->resolveOutboundFileIds($callbackData, $tailFileIds);
		if ($fileIds === [])
		{
			return;
		}

		if (!Loader::includeModule('disk') || !Loader::includeModule('im'))
		{
			return;
		}

		$chatId = $callbackData->chatContext->chatId;
		$chatFolderId = (int)$this->resolveChatFolderId($chatId);
		if ($chatFolderId <= 0)
		{
			$this->getTracedLogger()->error(sprintf(
				'deliverOutboundFiles: chat %d has no disk folder, dropping %d file(s)',
				$chatId,
				count($fileIds),
			));

			return;
		}

		$diskFiles = $this->loadChatDiskFiles($fileIds, $chatId);

		$allowedFileIds = [];
		foreach ($fileIds as $fileId)
		{
			$diskFile = $diskFiles[$fileId] ?? null;
			if ($diskFile === null || (int)$diskFile->getParentId() !== $chatFolderId)
			{
				continue;
			}

			$this->markFileReady($diskFile);
			$allowedFileIds[] = $fileId;
		}

		$rejectedCount = count($fileIds) - count($allowedFileIds);
		if ($rejectedCount > 0)
		{
			$this->getTracedLogger()->error(sprintf(
				'deliverOutboundFiles: rejected %d file(s) outside chat %d folder %d',
				$rejectedCount,
				$chatId,
				$chatFolderId,
			));
		}

		if ($allowedFileIds === [])
		{
			return;
		}

		$this->postFileMessage(
			$chatId,
			$callbackData->chatContext->botId,
			$allowedFileIds,
			$callbackData->chatContext->contextId,
		);
	}

	protected function resolveChatFolderId(int $chatId): ?int
	{
		return Chat::getInstance($chatId)->getDiskFolderId();
	}

	/**
	 * The set is read by chunks and not by one query per file: the classification of the same answer has
	 * already read these very files and put their disk models into the preload of im, so the tail takes
	 * them from there. A chunk keeps the `WHERE ID IN (...)` of an unbounded set within what the database
	 * takes - the list is named by the AI service and nothing on the way limits it.
	 * The read filters by no chat, so every file still has to pass the folder check of the caller.
	 *
	 * @param int[] $fileIds
	 * @return array<int, File> keyed by disk file id, missing files are absent
	 */
	protected function loadChatDiskFiles(array $fileIds, int $chatId): array
	{
		$diskFiles = [];
		foreach (array_chunk($fileIds, self::DISK_READ_CHUNK_SIZE) as $chunk)
		{
			$diskFiles += $this->readDiskFiles($chunk, $chatId);
		}

		return $diskFiles;
	}

	/**
	 * @param int[] $fileIds one chunk of the set, never the whole of it
	 * @return array<int, File> keyed by disk file id, missing files are absent
	 */
	protected function readDiskFiles(array $fileIds, int $chatId): array
	{
		return FileCollection::initByDiskFilesIds($fileIds, $chatId)->getDiskFiles();
	}

	protected function markFileReady(File $diskFile): void
	{
		// Without a version bump IM renders the file as "uploading" forever (FileItem: GCV<=1 → upload state).
		$diskFile->increaseGlobalContentVersion();
	}

	/**
	 * @param int[]|null $tailFileIds
	 * @return int[]
	 */
	protected function resolveOutboundFileIds(
		CallbackDataDto $callbackData,
		?array $tailFileIds,
	): array
	{
		if ($tailFileIds !== null)
		{
			return $tailFileIds;
		}

		return $this->getOutboundFileIdCollector()->collect(
			$callbackData->responseBody['outbound_files'] ?? null,
			journalPrefix: 'deliverOutboundFiles',
		);
	}

	protected function getOutboundFileIdCollector(): OutboundFileIdCollector
	{
		return new OutboundFileIdCollector($this->getTracedLogger());
	}

	protected function postFileMessage(int $chatId, int $botId, array $fileIds, ?string $contextId): void
	{
		// File-only bubble must NOT carry COPILOT_ROLE/COMPONENT_ID: the copilot renderer
		// (AiAssistantMessageV2 / CopilotMessageLegacy) hardcodes withAttach=false and would
		// hide the file. Plain PARAMS routes the message through the default media component.
		$this->publishingFileContext = $contextId;
		try
		{
			$messageId = $this->sendFileMessage($chatId, $botId, $fileIds);
		}
		finally
		{
			$this->publishingFileContext = null;
		}
		if ($messageId <= 0)
		{
			$this->getTracedLogger()->error(sprintf(
				'deliverOutboundFiles: failed to send %d file(s) to chat %d from bot %d',
				count($fileIds),
				$chatId,
				$botId,
			));

			return;
		}

		$chat = Chat::getInstance($chatId);
		if ($chat->getType() === Chat::IM_TYPE_COPILOT)
		{
			if (!$this->getMessageParamsRepository()->setGroupFileOwnerContextId(
				$messageId,
				$chatId,
				$contextId ?? '',
			))
			{
				$this->getTracedLogger()->error(sprintf(
					'deliverOutboundFiles: failed to link file message %d in chat %d to context %s',
					$messageId,
					$chatId,
					$contextId ?? '',
				));
			}
		}
	}

	protected function sendFileMessage(int $chatId, int $botId, array $fileIds): int
	{
		return (int)\CIMMessenger::Add([
			'TO_CHAT_ID' => $chatId,
			'FROM_USER_ID' => $botId,
			'MESSAGE' => '',
			'PARAMS' => array_filter([
				'FILE_ID' => $fileIds,
				self::FILE_CONTEXT_PARAM => $this->publishingFileContext,
			], static fn($value) => $value !== null && $value !== ''),
			'SKIP_USER_CHECK' => 'Y',
		]);
	}

	protected function processCopilotData(CallbackDataDto $callbackData, int $messageId): void
	{
		$commandData = $this->copilotCommandData($callbackData, $messageId);
		if ($commandData !== null)
		{
			$this->processCommand($callbackData, 'showCopilotMessage', $commandData);
		}
	}

	private function copilotCommandData(CallbackDataDto $callbackData, int $messageId, bool $versioned = false): ?array
	{
		$copilotData = $callbackData->responseBody['copilot_data'] ?? null;
		if (!is_array($copilotData) || !isset($copilotData['original_question']))
		{
			return null;
		}

		return [
			'messageId' => $messageId,
			'reuseVersionedMessage' => $this->reuseVersionedMessage
				|| ($versioned && $messageId !== (int)($callbackData->sessionData['messageId']
					?? $callbackData->chatContext->lastMessageId)),
			'message' => $callbackData->responseBody['text'] ?? '',
			'originalQuestion' => $copilotData['original_question'],
			'contextSummary' => $copilotData['context_summary'] ?? null,
		];
	}

	protected function processSystemEvent(CallbackDataDto $callbackData): void
	{
		$systemEvent = $this->systemEvent($callbackData);
		if ($systemEvent === null)
		{
			return;
		}

		$this->runVersionedStep($callbackData, [],
			fn() => $this->dispatchSystemEvent($systemEvent, $callbackData->sessionData));
	}

	private function systemEvent(CallbackDataDto $data): mixed
	{
		$event = $data->responseBody['system_event'] ?? $data->responseBody['systemEvent'] ?? null;

		return $event === false ? null : $event;
	}

	protected function dispatchSystemEvent(mixed $systemEvent, ?array $sessionData): void
	{
		(new Event(
			'aiassistant.marta',
			'onSystemEventReceived',
			[
				'event' => $systemEvent,
				'session' => $sessionData,
			],
		))->send();
	}

	private function processCommand(
		CallbackDataDto $callbackData,
		string $command,
		array $commandData,
	): void
	{
		$this->runVersionedStep($callbackData, $commandData,
			fn(array $args) => $this->executeCommand($callbackData, $command, $args));
	}

	private function runVersionedStep(CallbackDataDto $data, array $args, callable $action): void
	{
		if ($this->versionedProgress === null)
		{
			$action($args);

			return;
		}
		$progress = &$this->versionedProgress;
		$step = ++$progress['step'];
		if ($step <= $progress['completed'])
		{
			return;
		}
		$token = hash('sha256', $progress['fingerprint'] . ':' . $step);
		$args[BaseCommand::PUBLICATION_ARGS] = [
			'token' => $token, 'published' => $progress['published'][$token] ?? null,
		];
		$action($args);
		if (!($progress['record'])($progress['fingerprint'], $step))
		{
			throw new \RuntimeException('Callback command receipt could not be saved');
		}
		$progress['completed'] = $step;
	}

	/** @internal Native command invocation seam for callback regression tests. */
	protected function executeCommand(CallbackDataDto $callbackData, string $command, array $commandData): void
	{
		ServiceLocator::getInstance()
			->get(WebhookCommandFactory::class)
			->create($callbackData->chatContext, $command, $commandData)
			->exec()
		;
	}

	protected function getTracedLogger(): TracedLogger
	{
		return ServiceLocator::getInstance()->get(TracedLogger::class);
	}

	protected function getMessageParamsRepository(): MessageParamsRepository
	{
		return $this->messageParamsRepository;
	}
}
