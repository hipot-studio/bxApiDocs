<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Regeneration\Service;

use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Regeneration\Repository\AnswerVersionRepository;
use Bitrix\AiAssistant\Core\Service\MessageParser;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\AiAssistant\DataProviders\History\BbCode\SignatureResolver;
use Bitrix\AiAssistant\DataProviders\History\MessageTextConverter;
use Bitrix\Disk\File;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Im\V2;
use Bitrix\Main\Loader;

class AnswerVersionPromptContext
{
	private const UNAVAILABLE_TEXT = '[Selected answer content unavailable]';

	public function __construct(
		private readonly AnswerVersionRepository $repository,
		private readonly MessageParser $messageParser,
	)
	{
	}

	public function getPromptSnapshot(int $chatId, int $viewerUserId, int $turnMessageId, bool $regenerate): array
	{
		$snapshot = ['mode' => $regenerate ? 'regenerate' : 'continuation', 'choices' => []];
		if ($chatId <= 0 || $viewerUserId <= 0 || $turnMessageId <= 0 || !Loader::includeModule('im'))
		{
			return $snapshot;
		}
		$chat = V2\Chat::getInstance($chatId)->withContextUser($viewerUserId);
		if ($chat->getRelationByUserId($viewerUserId) === null || !$chat->checkAccess($viewerUserId)->isSuccess())
		{
			return $snapshot;
		}
		$turn = new V2\Message($turnMessageId);
		if (!$this->canReadMessage($turn, $chatId, $viewerUserId))
		{
			return $snapshot;
		}

		$groups = [];
		if ($regenerate)
		{
			$chain = $this->repository->getChain($turnMessageId);
			if ($chain === null)
			{
				return $snapshot;
			}
			$groups['choices'] = [['triggerMessageId' => $turnMessageId,
				'version' => 1, 'revision' => $chain['revision']]];
			$priorChoices = $this->repository->getContinuation($turnMessageId)['promptChoices'] ?? [];
			if ($priorChoices !== [])
			{
				$groups['priorChoices'] = $priorChoices;
			}
		}
		else
		{
			$groups['choices'] = $this->repository->getContinuation($turnMessageId)['promptChoices'] ?? [];
		}
		$refs = [];
		foreach ($groups as $group => $choices)
		{
			$groups[$group] = $this->normalizeRefs($choices);
			foreach ($groups[$group] as $triggerId => $ref)
			{
				$refs[$triggerId . ':' . $ref['version']] ??= $ref;
			}
		}
		if ($refs === [])
		{
			return $snapshot;
		}
		$triggerIds = array_values(array_unique(array_column($refs, 'triggerMessageId')));
		$chains = $this->repository->getByMessageIds($triggerIds);
		$outputIds = $triggerIds;
		foreach ($refs as $refKey => $ref)
		{
			$triggerId = $ref['triggerMessageId'];
			$result = $chains[$triggerId]['v' . $ref['version']] ?? null;
			if (is_array($result) && ($result['status'] ?? null) === 'success')
			{
				$outputIds = [...$outputIds, ...$result['outputMessageIds']];
			}
		}
		$messages = new V2\MessageCollection(array_values(array_unique($outputIds)));
		$messages->fillParams();
		$readableResults = [];
		$resultComplete = [];
		$fileMessages = new V2\MessageCollection();
		foreach ($refs as $refKey => $ref)
		{
			$triggerId = $ref['triggerMessageId'];
			$chain = $chains[$triggerId] ?? null;
			$trigger = $messages[$triggerId] ?? null;
			if ($chain === null || $chain['chatId'] !== $chatId || $trigger === null
				|| !$this->canReadMessage($trigger, $chatId, $viewerUserId))
			{
				continue;
			}
			$result = $chain['v' . $ref['version']] ?? null;
			$readableResults[$refKey] = [];
			$resultComplete[$refKey] = is_array($result) && ($result['status'] ?? null) === 'success'
				&& ($result['outputMessageIds'] ?? []) !== [];
			if (is_array($result) && ($result['status'] ?? null) === 'success')
			{
				foreach (array_unique($result['outputMessageIds']) as $messageId)
				{
					$message = $messages[$messageId] ?? null;
					if ($message === null || !$this->canReadMessage($message, $chatId, $viewerUserId))
					{
						$resultComplete[$refKey] = false;

						continue;
					}
					$readableResults[$refKey][] = $message;
					if ($message->hasFiles())
					{
						$fileMessages->add($message);
					}
				}
			}
		}
		$filesAvailable = true;
		try
		{
			$fileMessages->fillFiles();
		}
		catch (\Throwable)
		{
			$filesAvailable = false;
		}
		$converter = new MessageTextConverter($this->messageParser,
			new IdPreservingDecoder(new SignatureResolver($viewerUserId)));
		$quotedResults = [];
		foreach ($readableResults as $refKey => $outputs)
		{
			$texts = [];
			$files = [];
			$complete = $resultComplete[$refKey];
			foreach ($outputs as $message)
			{
				$text = $converter->normalizeMessageText((string)$message->getMessage(), $message->getAuthorId());
				if ($text !== '')
				{
					$texts[] = $text;
				}
				$attachments = $filesAvailable
					? $this->getReadableAttachments($message, $viewerUserId)
					: ['files' => [], 'complete' => !$message->hasFiles()];
				$complete = $complete && $attachments['complete'];
				foreach ($attachments['files'] as $file)
				{
					$files[$file['disk_file_id']] = $file;
				}
			}
			$unavailable = $texts === [] && $files === [];
			$choice = [
				'text' => $unavailable ? self::UNAVAILABLE_TEXT : implode("\n\n", $texts),
				'availability' => $unavailable ? 'unavailable' : ($complete ? 'available' : 'partial'),
			];
			if ($files !== [])
			{
				$choice['files'] = array_values($files);
			}
			$quotedResults[$refKey] = $choice;
		}

		foreach ($groups as $group => $choices)
		{
			$snapshot[$group] = [];
			foreach ($choices as $triggerId => $ref)
			{
				$quoted = $quotedResults[$triggerId . ':' . $ref['version']] ?? null;
				if ($quoted !== null)
				{
					$snapshot[$group][] = $ref + $quoted;
				}
			}
		}

		return $snapshot;
	}

	private function canReadMessage(V2\Message $message, int $chatId, int $viewerUserId): bool
	{
		return $message->getId() > 0 && $message->getChatId() === $chatId
			&& !$message->getParams()->isSet(V2\Message\Params::IS_DELETED)
			&& !$message->isSystem() && $message->checkAccess($viewerUserId)->isSuccess();
	}

	private function normalizeRefs(mixed $refs): array
	{
		if (!is_array($refs) || !array_is_list($refs))
		{
			throw new \RuntimeException('Invalid saved answer version choices');
		}
		$normalized = [];
		foreach ($refs as $ref)
		{
			if (!is_array($ref) || !is_int($ref['triggerMessageId'] ?? null) || $ref['triggerMessageId'] <= 0
				|| !in_array($ref['version'] ?? null, [1, 2], true)
				|| !is_int($ref['revision'] ?? null) || $ref['revision'] < 0)
			{
				throw new \RuntimeException('Invalid saved answer version choice');
			}
			$normalized[$ref['triggerMessageId']] ??= array_intersect_key($ref,
				array_flip(['triggerMessageId', 'version', 'revision']));
		}

		return $normalized;
	}

	private function getReadableAttachments(V2\Message $message, int $viewerUserId): array
	{
		if (!$message->hasFiles())
		{
			return ['files' => [], 'complete' => true];
		}
		if (!Loader::includeModule('disk'))
		{
			return ['files' => [], 'complete' => false];
		}
		try
		{
			$filesByStorage = [];
			foreach ($message->getFiles()->getDiskFiles() as $file)
			{
				if ($file instanceof File && (int)$file->getStorageId() > 0)
				{
					$filesByStorage[(int)$file->getStorageId()][] = $file;
				}
			}
			$readable = [];
			foreach ($filesByStorage as $files)
			{
				$security = $files[0]->getStorage()?->getSecurityContext($viewerUserId);
				if (!$security instanceof SecurityContext)
				{
					continue;
				}
				if ($security instanceof DiskSecurityContext)
				{
					$security->preloadOperationsForObjects($files);
				}
				foreach ($files as $file)
				{
					if ($file->canRead($security))
					{
						$readable[(int)$file->getId()] = true;
					}
				}
			}
			if ($readable === [])
			{
				return ['files' => [], 'complete' => false];
			}
			$message->getFiles()->fillTranscriptions();

			$attachments = array_values(array_filter(ImBot::buildAttachments($message),
				static fn(array $file): bool => isset($readable[(int)($file['disk_file_id'] ?? 0)])));

			return [
				'files' => $attachments,
				'complete' => array_diff($message->getFileIds(), array_column($attachments, 'disk_file_id')) === [],
			];
		}
		catch (\Throwable)
		{
			return ['files' => [], 'complete' => false];
		}
	}
}
