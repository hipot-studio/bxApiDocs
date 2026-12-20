<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\Search;

use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\Model\MessageTable;
use Bitrix\Im\Model\RelationTable;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Async\Promise\BackgroundJobPromise;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Tree\ChatAncestorNavigator;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Entity\User\UserFactory;
use Bitrix\Im\V2\Integration\Search\Access\CodeCarrierResolver;
use Bitrix\Im\V2\Integration\Search\Access\OpenCodeReachResolver;
use Bitrix\Im\V2\Logger;
use Bitrix\Im\V2\Message;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ORM\Fields\Relations\Reference;

/**
 * Domain facade over the search index: the only write path of the module.
 * Obtain it through ServiceLocator only - the deindexing buffer lives in the instance
 * and a burst of deletions within one hit has to reach the adapter as a single call.
 */
class IndexService
{
	private const DELETION_PORTION_OPTION = 'message_search_deletion_portion';
	private const DEFAULT_DELETION_PORTION = 500;
	private const METADATA_CHUNK = 300;
	private const LOG_TAG = 'message-search-index';

	private array $deleteBuffer = [];
	private bool $isFlushScheduled = false;

	public function __construct(
		private readonly SearchAdapter $adapter,
		private readonly ContentBuilder $contentBuilder,
		private readonly HygieneRegistry $hygieneRegistry,
		private readonly PermissionBuilder $permissionBuilder,
		private readonly CodeCarrierResolver $codeCarrierResolver,
		private readonly OpenCodeReachResolver $openCodeReachResolver,
		private readonly OpenCodeSynchronizer $openCodeSynchronizer,
	)
	{}

	/**
	 * The row is read inside the job by identifier and not carried into it by the object of the write
	 * path: a deletion of this very message may reach the index while the job waits, and the object
	 * would then write the text back into an index the deletion has already cleaned. Nothing comes
	 * after that - the deletion has already reported itself, and no second event of it is due.
	 */
	public function onMessageSend(Message $message, Chat $chat): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$messageId = $message->getMessageId() ?? 0;
		if ($messageId <= 0)
		{
			return;
		}

		$this->defer(fn () => $this->indexStoredMessage($messageId, $chat));
	}

	/**
	 * Read inside the job for the same reason a send is: the object of the write path carries the text
	 * of the moment it was built, and a deletion that overtakes the job would find its entry written
	 * back by it.
	 */
	public function onMessageUpdate(Message $message, Chat $chat): void
	{
		$this->onMessageUpdatedById($message->getMessageId() ?? 0, $chat);
	}

	/**
	 * The same as onMessageUpdate, entered by the identifier of the message: the wide message row is
	 * read inside the job that writes the entry, so a portal with the pipeline off never pays for it.
	 * A caller that deferred the read on its own would nest a job in a job.
	 */
	public function onMessageUpdatedById(int $messageId, Chat $chat): void
	{
		if (!Features::isMessageSearchIndexingEnabled() || $messageId <= 0)
		{
			return;
		}

		$this->defer(fn () => $this->indexStoredMessage($messageId, $chat));
	}

	public function onMessageDelete(array $messageIds): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$this->pushToDeleteBuffer($messageIds);
	}

	public function onMessageDisappear(int $messageId): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$this->pushToDeleteBuffer([$messageId]);
	}

	/** @param int[] $userIds */
	public function onUsersAdded(Chat $chat, array $userIds): void
	{
		if (!Features::isMessageSearchIndexingEnabled() || $this->isAddressedByParentChat($chat))
		{
			return;
		}

		$this->deferPermissions([(int)$chat->getId()], $userIds, revoke: false);
	}

	public function onUserDeleted(Chat $chat, int $userId): void
	{
		if (!Features::isMessageSearchIndexingEnabled() || $this->isAddressedByParentChat($chat))
		{
			return;
		}

		$this->deferPermissions([(int)$chat->getId()], [$userId], revoke: true);
	}

	public function onHistoryCleaned(int $chatId, int $userId, int $startId): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$this->deferPermissions([$chatId], [$userId], revoke: true);
	}

	/** @param DeletionAddress[]|null $addresses Anchors captured before physical history deletion. */
	public function onHistoryRemoved(int $chatId, int $boundaryMessageId, ?array $addresses = null): void
	{
		if (!Features::isMessageSearchIndexingEnabled() || $chatId <= 0 || $boundaryMessageId <= 0)
		{
			return;
		}

		$this->deferDeletion($addresses ?? $this->captureHistoryAddresses($chatId, $boundaryMessageId));
	}

	/**
	 * Captures the exclusive history boundary and prototype threads before physical deletion.
	 *
	 * @return DeletionAddress[]
	 */
	public function captureHistoryAddresses(int $chatId, int $boundaryMessageId): array
	{
		if (!Features::isMessageSearchIndexingEnabled() || $chatId <= 0 || $boundaryMessageId <= 0)
		{
			return [];
		}

		return [
			DeletionAddress::ofHistoryBelow($chatId, ContentBuilder::buildMessageKey($boundaryMessageId)),
			...$this->captureCommentChatAddresses([$chatId], boundaryMessageId: $boundaryMessageId),
		];
	}

	/**
	 * Messages taken out of the database directly, past the deletion service and its transition.
	 *
	 * @param int[] $messageIds
	 */
	public function onMessagesRemoved(array $messageIds): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		if ($messageIds === [])
		{
			return;
		}

		$this->pushToDeleteBuffer($messageIds);
	}

	public function onChatConverted(Chat $chat, bool $becameOpen): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$this->deferPermissions([(int)$chat->getId()]);
	}

	/** @param int[] $chatIds */
	public function onChatReparented(array $chatIds): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$this->deferPermissions($chatIds);
	}

	/** Captures revocation anchors; grants are resolved again when the request-end job runs. */
	private function deferPermissions(array $chatIds, ?array $userIds = null, bool $revoke = true): void
	{
		$chatIds = self::positiveIds($chatIds);
		$userIds = $userIds === null ? null : self::positiveIds($userIds);
		if ($chatIds === [] || $userIds === [])
		{
			return;
		}

		$anchors = $userIds !== null && $revoke === false
			? []
			: $this->readPermissionSurfaces($chatIds, $userIds);
		$this->permissionBuilder->forgetAllChats();
		$this->defer(fn () => $this->applyPermissions($chatIds, $anchors, $userIds, $revoke));
	}

	/**
	 * Reads only chat metadata. Every dependent child is captured, including prototype thread addresses.
	 *
	 * @return array<int, array{metadata: array, codes: array<string, true>, parentCodes: array<string, true>}>
	 */
	private function readPermissionSurfaces(array $chatIds, ?array $userIds): array
	{
		$metadata = $this->readPermissionMetadata($chatIds);
		$parents = array_keys($metadata);
		while ($parents !== [])
		{
			$next = [];
			foreach (array_chunk($parents, self::METADATA_CHUNK) as $chunk)
			{
				$cursor = 0;
				do
				{
					$rows = ChatTable::query()
						->setSelect(['ID', 'TYPE', 'ENTITY_TYPE', 'PARENT_ID', 'PARENT_MID'])
						->whereIn('PARENT_ID', $chunk)
						->where('ID', '>', $cursor)
						->setOrder(['ID' => 'ASC'])
						->setLimit(self::METADATA_CHUNK)
						->fetchAll()
					;
					foreach ($rows as $row)
					{
						$cursor = (int)$row['ID'];
						if (isset($metadata[$cursor]))
						{
							continue;
						}
						$chat = Chat\ChatFactory::getInstance()->initChat($row);
						if (!$chat->requiresParentMembership() && !$chat instanceof Chat\CommentChat)
						{
							continue;
						}
						$metadata[$cursor] = $row;
						$next[] = $cursor;
					}
				}
				while (count($rows) === self::METADATA_CHUNK);
			}
			$parents = $next;
		}

		$relationChatIds = array_keys($metadata);
		foreach ($metadata as $row)
		{
			if ($row['TYPE'] === Chat::IM_TYPE_COMMENT)
			{
				$relationChatIds[] = (int)$row['PARENT_ID'];
			}
		}
		$codesByChatId = $userIds === null ? $this->readRawPermissionCodes($relationChatIds) : [];
		$eventCodes = $userIds === null ? [] : array_fill_keys(
			array_map(PermissionBuilder::buildUserCode(...), $userIds), true,
		);
		$surfaces = [];
		foreach ($metadata as $chatId => $row)
		{
			$surfaces[$chatId] = [
				'metadata' => $row,
				'codes' => $userIds === null ? ($codesByChatId[$chatId] ?? []) : $eventCodes,
				'parentCodes' => $userIds === null && $row['TYPE'] === Chat::IM_TYPE_COMMENT
					? ($codesByChatId[(int)$row['PARENT_ID']] ?? []) : [],
			];
		}

		return $surfaces;
	}

	/** @return array<int, array<string, true>> Unfiltered membership, shared by dependent surfaces. */
	private function readRawPermissionCodes(array $chatIds): array
	{
		$codes = [];
		foreach (array_chunk(self::positiveIds($chatIds), self::METADATA_CHUNK) as $chunk)
		{
			$rows = RelationTable::query()->setSelect(['CHAT_ID', 'USER_ID'])->whereIn('CHAT_ID', $chunk)->exec();
			while ($row = $rows->fetch())
			{
				$userId = (int)$row['USER_ID'];
				if ($userId > 0)
				{
					$codes[(int)$row['CHAT_ID']][PermissionBuilder::buildUserCode($userId)] = true;
				}
			}
		}

		return $codes;
	}

	/** @return array<int, array> */
	private function readPermissionMetadata(array $chatIds): array
	{
		$metadata = [];
		foreach (array_chunk(self::positiveIds($chatIds), self::METADATA_CHUNK) as $chunk)
		{
			$rows = ChatTable::query()
				->setSelect(['ID', 'TYPE', 'ENTITY_TYPE', 'PARENT_ID', 'PARENT_MID'])
				->whereIn('ID', $chunk)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$metadata[(int)$row['ID']] = $row;
			}
		}

		return $metadata;
	}

	/** @return array<int, Chat> Fresh chat objects independent of the write-path caches. */
	private function readPermissionChats(array $chatIds): array
	{
		$chats = [];
		foreach ($this->readPermissionMetadata($chatIds) as $chatId => $row)
		{
			$chats[$chatId] = Chat\ChatFactory::getInstance()->initChat($row);
		}

		return $chats;
	}

	/** Reads the ancestors of one portion; missing parents stay absent rather than using cached objects. */
	private function readPermissionAncestors(array $chats, ?array $preparedChats = null): array
	{
		$level = $chats;
		for ($depth = 0; $level !== [] && $depth < ChatAncestorNavigator::DEFAULT_DEPTH; $depth++)
		{
			$parentIds = [];
			foreach ($level as $chat)
			{
				if ($chat->hasParent() && $chat->requiresParentMembership())
				{
					$parentIds[] = $chat->getParentChatId();
				}
			}
			$parentIds = self::positiveIds($parentIds);
			$missingIds = array_diff($parentIds, array_keys($chats));
			$chats += $preparedChats === null
				? $this->readPermissionChats($missingIds)
				: array_intersect_key($preparedChats, array_fill_keys($missingIds, true))
			;
			foreach ($missingIds as $chatId)
			{
				$chats[$chatId] ??= new Chat\NullChat();
			}
			$level = array_intersect_key($chats, array_fill_keys($parentIds, true));
		}

		return $chats;
	}

	private function applyPermissions(array $chatIds, array $anchors, ?array $userIds, bool $revoke): void
	{
		$this->permissionBuilder->forgetAllChats();
		$current = $this->readPermissionSurfaces($chatIds, $userIds);
		$anchors += $current;
		$permissions = [
			'chats' => [],
			'access' => [],
		];
		foreach (array_chunk($anchors, self::METADATA_CHUNK, true) as $portion)
		{
			$this->permissionBuilder->forgetAllChats();
			$chats = [];
			$parentIds = [];
			foreach ($portion as $chatId => $anchor)
			{
				if (!isset($current[$chatId]))
				{
					continue;
				}
				$chat = Chat\ChatFactory::getInstance()->initChat($current[$chatId]['metadata']);
				$chats[$chatId] = $chat;
				if ($chat instanceof Chat\CommentChat)
				{
					$parentIds[] = $chat->getParentChatId();
				}
			}
			$chats += $this->readPermissionChats(array_diff($parentIds, array_keys($chats)));
			$accessChats = [];
			foreach ($portion as $chatId => $anchor)
			{
				$chat = $chats[$chatId] ?? null;
				$accessChat = $chat instanceof Chat\CommentChat ? ($chats[$chat->getParentChatId()] ?? null) : $chat;
				if ($accessChat !== null)
				{
					$accessChats[(int)$accessChat->getId()] = $accessChat;
				}
			}
			$chats = $this->readPermissionAncestors($chats);
			$this->openCodeReachResolver->rememberChainOf($accessChats);
			$openChats = array_filter($accessChats, $this->openCodeReachResolver->isReached(...));
			if ($userIds === null && $openChats !== [])
			{
				$this->permissionBuilder->rememberMembershipOf(array_keys($openChats), $chats);
			}
			foreach ($portion as $chatId => $anchor)
			{
				$chat = isset($current[$chatId]) ? ($chats[$chatId] ?? null) : null;
				$accessChat = $chat instanceof Chat\CommentChat ? ($chats[$chat->getParentChatId()] ?? null) : $chat;
				if ($accessChat === null)
				{
					continue;
				}
				$accessId = (int)$accessChat->getId();
				$permissions['chats'][$chatId] = [
					'accessId' => $accessId,
					'parentMessageId' => $chat instanceof Chat\CommentChat ? $chat->getParentMessageId() : null,
				];
				$permissions['access'][$accessId] ??= [
					'isOpen' => $this->openCodeReachResolver->isReached($accessChat),
					'boundaries' => [],
				];
				if ($userIds === null && isset($openChats[$accessId]))
				{
					$codes = $this->getPermissionCandidates($anchor, $current[$chatId] ?? []);
					$members = array_map(PermissionBuilder::parseUserCode(...), array_keys($codes));
					$permissions['access'][$accessId]['boundaries'] +=
						$this->permissionBuilder->getHistoryBoundaries($accessChat, $members)
					;
				}
			}

			$this->permissionBuilder->forgetAllChats();
			unset($chats, $accessChats);
		}

		$refused = [
			'chats' => [],
			'codeSets' => [],
		];
		$revokeRecords = [];
		foreach ($anchors as $chatId => $anchor)
		{
			$revokeRecords[$chatId]['chat'] = $this->captureRevokeRecord($anchor['metadata'], false);
			if ($anchor['metadata']['TYPE'] === Chat::IM_TYPE_COMMENT)
			{
				$revokeRecords[$chatId]['product'] = $this->captureRevokeRecord($anchor['metadata'], true);
			}
		}
		$coveredRecords = [];
		foreach ($revokeRecords as $chatId => $records)
		{
			if (isset($records['product']))
			{
				$coveredRecords[$records['product']['old']['addressChatId']][$chatId] = $records['product'];
			}
		}
		$revocation = [
			'anchors' => $anchors,
			'current' => $current,
			'permissions' => $permissions,
			'userIds' => $userIds,
			'revoke' => $revoke,
			'covered' => $coveredRecords,
		];
		$method = 'deletePermission';
		foreach (array_chunk($anchors, self::METADATA_CHUNK, true) as $portion)
		{
			$groups = [];
			foreach ($portion as $chatId => $anchor)
			{
				$codes = $this->getPermissionCandidates($anchor, $current[$chatId] ?? []);
				if ($userIds === null)
				{
					$codes[PermissionBuilder::OPEN_ACCESS_CODE] = true;
				}
				foreach (array_keys($codes) as $code)
				{
					$startId = $this->getPermissionCommandBoundary(
						$method, $code, $chatId, $permissions, $userIds, $revoke,
					);
					if ($startId === false)
					{
						continue;
					}
					$includePost = !$this->isPermissionPostCovered(
						$method, $code, $anchor['metadata'], $anchors, $current, $permissions, $userIds, $revoke,
					);
					$this->collectPermissionCommand(
						$groups, $code, $anchor['metadata'], $startId, $includePost, $revokeRecords[$chatId],
					);
				}
			}
			$this->executePermissionCommands($method, $groups, $revocation, $refused);
			unset($groups, $codes);
		}
		$this->applySelectedGrants($anchors, $current, $userIds, $refused);
	}

	private function applySelectedGrants(array $anchors, array $current, ?array $userIds, array &$refused): void
	{
		$covering = [];
		$parentIds = [];
		foreach ($current as $surface)
		{
			if ($surface['metadata']['TYPE'] === Chat::IM_TYPE_COMMENT)
			{
				$parentIds[(int)$surface['metadata']['PARENT_ID']] = true;
			}
		}
		foreach (array_chunk($anchors, self::METADATA_CHUNK, true) as $portion)
		{
			$codes = [];
			foreach ($portion as $chatId => $anchor)
			{
				$codes += $this->getPermissionCandidates($anchor, $current[$chatId] ?? []);
			}
			unset($codes[PermissionBuilder::OPEN_ACCESS_CODE]);
			$batches = array_chunk(array_keys($codes), self::METADATA_CHUNK);
			if ($userIds === null)
			{
				$batches[] = [PermissionBuilder::OPEN_ACCESS_CODE];
			}
			foreach ($batches as $batch)
			{
				$sources = [];
				$selectedUserIds = [];
				foreach ($batch as $code)
				{
					foreach ($this->getSelectedSources($portion, $current, $code, $refused) as $source)
					{
						$sources[$source['chatId']] = $source;
					}
					$userId = PermissionBuilder::parseUserCode($code);
					if ($userId !== null)
					{
						$selectedUserIds[] = $userId;
					}
				}
				if ($sources === [])
				{
					continue;
				}
				$this->permissionBuilder->forgetAllChats();
				try
				{
					$prepared = $this->prepareSelectedBatch(array_values($sources), $selectedUserIds);
					foreach ($batch as $code)
					{
						$eligible = $this->getSelectedSources($portion, $current, $code, $refused);
						if ($eligible === [])
						{
							continue;
						}
						$resolution = $this->resolvePreparedSelectedCode($eligible, $code, $prepared);
						if ($resolution['error'] !== null)
						{
							(new Logger(self::LOG_TAG))->log('Could not resolve current search permissions');

							continue;
						}
						$this->applyResolvedGrants($resolution['grants'], $code, $parentIds, $covering, $refused);
						unset($resolution);
					}
				}
				finally
				{
					$this->permissionBuilder->forgetAllChats();
					unset($prepared);
				}
			}
		}
	}

	/** @return list<array{chatId: int}> */
	private function getSelectedSources(array $portion, array $current, string $code, array $refused): array
	{
		$sources = [];
		foreach ($portion as $chatId => $anchor)
		{
			$candidates = $this->getPermissionCandidates($anchor, $current[$chatId] ?? []);
			$refusedKey = $refused['chats'][$chatId] ?? null;
			if (
				($code === PermissionBuilder::OPEN_ACCESS_CODE || isset($candidates[$code]))
				&& !isset($refused['codeSets'][$refusedKey]['codes'][$code])
			)
			{
				$sources[] = ['chatId' => $chatId];
			}
		}

		return $sources;
	}

	private function applyResolvedGrants(
		array $grants,
		string $code,
		array $parentIds,
		array &$covering,
		array &$refused,
	): void
	{
		foreach ($grants as $grant)
		{
			$filter = $grant['filter'];
			if (!isset($filter['=PARAM2']) && isset($parentIds[$filter['=PARAM1']]))
			{
				$covering[$code][$filter['=PARAM1']] = $filter['>=PARAM2'] ?? '';
			}
		}
		$groups = [];
		foreach ($grants as $grant)
		{
			$filter = $grant['filter'];
			$chatId = $filter['=PARAM1'];
			if (
				isset($filter['=PARAM2'], $covering[$code][$chatId])
				&& $covering[$code][$chatId] <= $filter['=PARAM2']
			)
			{
				continue;
			}
			unset($filter['=PARAM1']);
			$key = serialize($filter);
			$groups[$key] ??= ['code' => $code, 'filter' => $filter, 'chatIds' => []];
			$groups[$key]['chatIds'][$chatId] = true;
		}
		$this->executePermissionCommands('addPermission', $groups, [], $refused);
	}

	/** Fresh inputs live only until the last Add of this selected batch. */
	private function prepareSelectedBatch(array $sources, array $selectedUserIds): array
	{
		$prepared = ['gate' => false, 'error' => null, 'carriers' => [], 'userErrors' => [], 'relations' => []];
		try
		{
			$sourceIds = self::positiveIds(array_column($sources, 'chatId'));
			sort($sourceIds, SORT_NUMERIC);
			if (count($sourceIds) > self::METADATA_CHUNK || count($selectedUserIds) > self::METADATA_CHUNK)
			{
				$prepared['error'] = 'Invalid selected permission batch';

				return $prepared;
			}
			$prepared['gate'] = Features::isMessageSearchIndexingEnabled();
			if (!$prepared['gate'])
			{
				return $prepared;
			}
			$chats = $this->readPermissionChats($sourceIds);
			$parentIds = [];
			foreach ($chats as $chat)
			{
				if ($chat instanceof Chat\CommentChat)
				{
					$parentIds[] = $chat->getParentChatId();
				}
			}
			$chats += $this->readPermissionChats(array_diff($parentIds, array_keys($chats)));
			$chats = $this->readPermissionAncestors($chats);
			ksort($chats, SORT_NUMERIC);
			$prepared['chats'] = $chats;
			$accessChats = [];
			foreach ($sourceIds as $chatId)
			{
				$chat = $chats[$chatId] ?? null;
				$accessChat = $chat instanceof Chat\CommentChat ? ($chats[$chat->getParentChatId()] ?? null) : $chat;
				if ($accessChat !== null && $accessChat->getId() > 0)
				{
					$accessChats[(int)$accessChat->getId()] = $accessChat;
				}
			}
			$prepared['accessChats'] = $accessChats;
			$clearedUserIds = [];
			foreach ($selectedUserIds as $userId)
			{
				try
				{
					User::clearCache($userId);
					$clearedUserIds[] = $userId;
				}
				catch (\Throwable $exception)
				{
					$prepared['userErrors'][$userId] = get_class($exception);
				}
			}
			if ($clearedUserIds !== [])
			{
				try
				{
					UserFactory::getInstance()->preloadUsers($clearedUserIds);
				}
				catch (\Throwable)
				{
					// Fall back to individual user resolution below.
				}
			}
			foreach ($clearedUserIds as $userId)
			{
				try
				{
					$prepared['carriers'][$userId] = $this->codeCarrierResolver->isCarrier($userId);
				}
				catch (\Throwable $exception)
				{
					$prepared['userErrors'][$userId] = get_class($exception);
				}
			}
			if ($selectedUserIds !== [])
			{
				$this->permissionBuilder->rememberMembershipOf(array_keys($accessChats), $chats, $selectedUserIds);
				$prepared['relations'] = $this->permissionBuilder->getSelectedReadInputs();
			}
			foreach (array_chunk($accessChats, self::METADATA_CHUNK, true) as $portion)
			{
				$this->openCodeReachResolver->rememberChainOf($portion);
			}
		}
		catch (\Throwable $exception)
		{
			$prepared['error'] = get_class($exception);
		}

		return $prepared;
	}

	/** @return array{grants: list<array{sourceId: int, filter: array}>, signature: string, error: ?string} */
	private function resolvePreparedSelectedCode(array $sources, string $code, array $prepared): array
	{
		try
		{
			$sourceIds = self::positiveIds(array_column($sources, 'chatId'));
			sort($sourceIds, SORT_NUMERIC);
			$userId = PermissionBuilder::parseUserCode($code);
			if (
				count($sourceIds) > self::METADATA_CHUNK
				|| ($code !== PermissionBuilder::OPEN_ACCESS_CODE
					&& ($userId === null || PermissionBuilder::buildUserCode($userId) !== $code))
			)
			{
				return ['grants' => [], 'signature' => '', 'error' => 'Invalid selected permission sources or code'];
			}
			$error = $prepared['error'] ?? ($prepared['userErrors'][$userId] ?? null);
			if ($error !== null)
			{
				return ['grants' => [], 'signature' => '', 'error' => $error];
			}
			$state = ['gate' => $prepared['gate'], 'sources' => $sourceIds, 'code' => $code];
			if (!$state['gate'])
			{
				return ['grants' => [], 'signature' => hash('sha256', serialize($state)), 'error' => null];
			}
			$chats = $this->selectPreparedChats($sourceIds, $prepared['chats']);
			$accessChats = $prepared['accessChats'];
			if ($userId !== null)
			{
				$state['carrier'] = $prepared['carriers'][$userId];
				$state['relations'] = [];
				foreach ($prepared['relations'] as $kind => $inputs)
				{
					foreach ($inputs as $chatId => $users)
					{
						if (isset($chats[$chatId]) && array_key_exists($userId, $users))
						{
							$state['relations'][$kind][$chatId] = [$userId => $users[$userId]];
						}
					}
				}
			}
			foreach ($chats as $chatId => $chat)
			{
				$state['chats'][$chatId] = [
					'exists' => $chat->getId() > 0,
					'type' => $chat->getType(),
					'entityType' => $chat->getEntityType(),
					'parentId' => $chat->getParentChatId(),
					'parentMid' => $chat->getParentMessageId(),
					'requiresParentMembership' => $chat->requiresParentMembership(),
				];
			}
			$permissions = ['chats' => [], 'access' => []];
			foreach ($sourceIds as $chatId)
			{
				$chat = $chats[$chatId] ?? null;
				$accessId = $chat instanceof Chat\CommentChat ? $chat->getParentChatId() : $chatId;
				$accessChat = $accessChats[$accessId] ?? null;
				if ($chat === null || $accessChat === null)
				{
					continue;
				}
				$permissions['chats'][$chatId] = [
					'accessId' => $accessId,
					'parentMessageId' => $chat instanceof Chat\CommentChat ? $chat->getParentMessageId() : null,
				];
				$permissions['access'][$accessId] ??= [
					'isOpen' => $this->openCodeReachResolver->isReached($accessChat),
					'boundaries' => $userId === null ? []
						: $this->permissionBuilder->getHistoryBoundaries($accessChat, [$userId]),
				];
			}
			$state['access'] = $permissions['access'];
			$grants = [];
			foreach ($sourceIds as $chatId)
			{
				if (!isset($permissions['chats'][$chatId]))
				{
					continue;
				}
				$startId = $this->getPermissionCommandBoundary(
					'addPermission', $code, $chatId, $permissions, $userId === null ? null : [$userId], false,
				);
				if ($startId === false)
				{
					continue;
				}
				$chat = $chats[$chatId];
				$groups = [];
				$this->collectPermissionCommand($groups, $code, [
					'ID' => $chatId,
					'TYPE' => $chat->getType(),
					'PARENT_ID' => $chat->getParentChatId(),
					'PARENT_MID' => $chat->getParentMessageId(),
				], $startId);
				foreach ($groups as $group)
				{
					foreach (array_keys($group['chatIds']) as $addressId)
					{
						$grants[] = ['sourceId' => $chatId, 'filter' => $group['filter'] + ['=PARAM1' => $addressId]];
					}
				}
			}

			return ['grants' => $grants, 'signature' => hash('sha256', serialize($state)), 'error' => null];
		}
		catch (\Throwable $exception)
		{
			return ['grants' => [], 'signature' => '', 'error' => get_class($exception)];
		}
	}

	/** Select the same dependency graph as a fresh single-code read, without another query. */
	private function selectPreparedChats(array $sourceIds, array $preparedChats): array
	{
		$chats = [];
		foreach ($sourceIds as $chatId)
		{
			$chat = $preparedChats[$chatId] ?? null;
			if ($chat !== null && $chat->getId() > 0)
			{
				$chats[$chatId] = $chat;
			}
		}
		foreach ($chats as $chat)
		{
			if ($chat instanceof Chat\CommentChat)
			{
				$parentId = $chat->getParentChatId();
				$parent = $preparedChats[$parentId] ?? null;
				if ($parent !== null && $parent->getId() > 0)
				{
					$chats[$parentId] = $parent;
				}
			}
		}
		$chats = $this->readPermissionAncestors($chats, $preparedChats);
		ksort($chats, SORT_NUMERIC);

		return $chats;
	}

	private function getPermissionCandidates(array $anchor, array $current): array
	{
		return $anchor['codes'] + $anchor['parentCodes'] + ($current['codes'] ?? [])
			+ ($current['parentCodes'] ?? [])
		;
	}

	/** False means no command; null means the whole address; an integer is the grant boundary. */
	private function getPermissionCommandBoundary(
		string $method,
		string $code,
		int $chatId,
		array $permissions,
		?array $userIds,
		bool $revoke,
	): int|false|null
	{
		$chat = $permissions['chats'][$chatId] ?? [];
		$access = $permissions['access'][$chat['accessId'] ?? 0] ?? [];
		$isOpen = $access['isOpen'] ?? false;
		if ($code === PermissionBuilder::OPEN_ACCESS_CODE)
		{
			return $userIds === null && $method === ($isOpen ? 'addPermission' : 'deletePermission') ? null : false;
		}
		$userId = PermissionBuilder::parseUserCode($code);
		$startId = $access['boundaries'][$userId] ?? null;
		$isAllowed = $startId !== null
			&& (($chat['parentMessageId'] ?? null) === null || $chat['parentMessageId'] >= $startId)
		;
		if ($method === 'deletePermission')
		{
			return $revoke && ($userIds !== null || !$isOpen || !$isAllowed) ? null : false;
		}

		return $isAllowed && (!$isOpen || !$this->codeCarrierResolver->isCarrier($userId)) ? $startId : false;
	}

	/** Check a covering parent command before allocating its product-thread address. */
	private function isPermissionPostCovered(
		string $method,
		string $code,
		array $metadata,
		array $anchors,
		array $current,
		array $permissions,
		?array $userIds,
		bool $revoke,
	): bool
	{
		if ($metadata['TYPE'] !== Chat::IM_TYPE_COMMENT)
		{
			return false;
		}
		$parentId = (int)$metadata['PARENT_ID'];
		$anchor = $anchors[$parentId] ?? null;
		if ($anchor === null)
		{
			return false;
		}
		$parent = $method === 'addPermission' && $code !== PermissionBuilder::OPEN_ACCESS_CODE
			? ($current[$parentId] ?? null) : $anchor
		;
		if ($parent === null || $parent['metadata']['TYPE'] === Chat::IM_TYPE_COMMENT)
		{
			return false;
		}
		if (
			$code !== PermissionBuilder::OPEN_ACCESS_CODE
			&& !isset($anchor['codes'][$code]) && !isset($anchor['parentCodes'][$code])
			&& !isset($current[$parentId]['codes'][$code]) && !isset($current[$parentId]['parentCodes'][$code])
		)
		{
			return false;
		}
		$boundary = $this->getPermissionCommandBoundary($method, $code, $parentId, $permissions, $userIds, $revoke);

		return $boundary !== false && ($boundary === null || $boundary <= (int)$metadata['PARENT_MID']);
	}

	private function executePermissionCommands(
		string $method,
		array $groups,
		array $revocation,
		array &$refused,
	): void
	{
		foreach ($groups as $group)
		{
			foreach (array_chunk(array_keys($group['chatIds']), self::METADATA_CHUNK) as $chunk)
			{
				if ($method === 'addPermission')
				{
					$chunk = array_values(array_filter(
						$chunk,
						static function (int $chatId) use ($refused, $group): bool {
							$key = $refused['chats'][$chatId] ?? null;

							return !isset($refused['codeSets'][$key]['codes'][$group['code']]);
						},
					));
				}
				if ($chunk === [])
				{
					continue;
				}
				$filter = $group['filter'] + (
					count($chunk) === 1 ? ['=PARAM1' => $chunk[0]] : ['@PARAM1' => $chunk]
				);
				$isAccepted = $this->executePermissionCommand($method, $group['code'], $filter)['accepted'];
				if (!$isAccepted)
				{
					if ($method === 'deletePermission')
					{
						$transitions = [];
						foreach ($chunk as $chatId)
						{
							$this->rememberRefusedCode($chatId, $group['code'], $refused, $transitions);
						}
						foreach ($this->iterateRefusedRecords($group, $chunk, $revocation) as $record)
						{
							$this->rememberRefusedCode(
								$record['source']['chatId'], $group['code'], $refused, $transitions,
							);
						}
						unset($transitions);
					}
					(new Logger(self::LOG_TAG))->log('The index refused ' . $method);
				}
			}
		}
	}

	/** Covered product provenance is expanded for only the selected refused command. */
	private function iterateRefusedRecords(array $group, array $chunk, array $revocation): \Generator
	{
		foreach ($chunk as $addressId)
		{
			yield from $group['records'][$addressId] ?? [];
			if ($group['filter'] !== [])
			{
				continue;
			}
			foreach ($revocation['covered'][$addressId] ?? [] as $chatId => $record)
			{
				$anchor = $revocation['anchors'][$chatId];
				$code = $group['code'];
				$current = $revocation['current'][$chatId] ?? [];
				if ($code !== PermissionBuilder::OPEN_ACCESS_CODE
					&& !isset($anchor['codes'][$code]) && !isset($anchor['parentCodes'][$code])
					&& !isset($current['codes'][$code]) && !isset($current['parentCodes'][$code]))
				{
					continue;
				}
				if ($this->getPermissionCommandBoundary(
					'deletePermission', $code, $chatId, $revocation['permissions'],
					$revocation['userIds'], $revocation['revoke'],
				) === false || !$this->isPermissionPostCovered(
					'deletePermission', $code, $anchor['metadata'], $revocation['anchors'],
					$revocation['current'], $revocation['permissions'], $revocation['userIds'], $revocation['revoke'],
				))
				{
					continue;
				}

				yield $record;
			}
		}
	}

	/** Shares each refusal code set immediately, without a source-by-code intermediate table. */
	private function rememberRefusedCode(int $chatId, string $code, array &$refused, array &$transitions): void
	{
		$oldKey = $refused['chats'][$chatId] ?? null;
		if (isset($refused['codeSets'][$oldKey]['codes'][$code]))
		{
			return;
		}
		$key = $transitions[$oldKey ?? ''] ?? null;
		if ($key === null)
		{
			$codes = $refused['codeSets'][$oldKey]['codes'] ?? [];
			$codes[$code] = true;
			ksort($codes, SORT_STRING);
			$key = implode(':', array_keys($codes));
			$refused['codeSets'][$key] ??= ['codes' => $codes, 'references' => 0, 'key' => $key];
			$transitions[$oldKey ?? ''] = $key;
		}
		if ($oldKey !== null && --$refused['codeSets'][$oldKey]['references'] === 0)
		{
			unset($refused['codeSets'][$oldKey]);
		}
		$refused['codeSets'][$key]['references']++;
		$refused['chats'][$chatId] = $refused['codeSets'][$key]['key'];
	}

	/** Groups equal code/range commands over bounded lists of domain addresses. */
	private function collectPermissionCommand(
		array &$groups,
		string $code,
		array $metadata,
		?int $startId = null,
		bool $includePost = true,
		array $revokeRecords = [],
	): void
	{
		$filter = [];
		if ($startId !== null && $metadata['TYPE'] !== Chat::IM_TYPE_COMMENT)
		{
			$filter['>=PARAM2'] = ContentBuilder::buildMessageKey($startId);
		}
		$key = $code . ':' . serialize($filter);
		$groups[$key] ??= ['code' => $code, 'filter' => $filter, 'chatIds' => []];
		$groups[$key]['chatIds'][(int)$metadata['ID']] = true;
		if ($revokeRecords !== [])
		{
			$groups[$key]['records'][(int)$metadata['ID']][] = $revokeRecords['chat'];
		}
		if (
			$includePost && $metadata['TYPE'] === Chat::IM_TYPE_COMMENT
			&& (int)$metadata['PARENT_ID'] > 0 && (int)$metadata['PARENT_MID'] > 0
		)
		{
			$filter = [
				'=PARAM2' => ContentBuilder::buildMessageKey((int)$metadata['PARENT_MID']),
				'!=ITEM_ID' => (int)$metadata['PARENT_MID'],
			];
			$key = $code . ':' . serialize($filter);
			$groups[$key] ??= ['code' => $code, 'filter' => $filter, 'chatIds' => []];
			$groups[$key]['chatIds'][(int)$metadata['PARENT_ID']] = true;
			if ($revokeRecords !== [])
			{
				$groups[$key]['records'][(int)$metadata['PARENT_ID']][] = $revokeRecords['product'];
			}
		}
	}

	/** Captures the source before any grouping or loss of its old address. */
	private function captureRevokeRecord(array $metadata, bool $product): array
	{
		$isComment = $metadata['TYPE'] === Chat::IM_TYPE_COMMENT;

		return [
			'source' => [
				'chatId' => (int)$metadata['ID'],
				'type' => $metadata['TYPE'],
				'entityType' => $metadata['ENTITY_TYPE'] ?? null,
				'parentId' => (int)($metadata['PARENT_ID'] ?? 0),
				'parentMid' => (int)($metadata['PARENT_MID'] ?? 0),
			],
			'old' => [
				'kind' => $product ? 'product_comments' : ($isComment ? 'legacy_thread' : 'chat'),
				'addressChatId' => (int)$metadata[$product ? 'PARENT_ID' : 'ID'],
				'postId' => $product ? (int)$metadata['PARENT_MID'] : 0,
			],
		];
	}

	/** @return array{accepted: bool, error: ?string} */
	private function executePermissionCommand(string $method, string $code, array $filter): array
	{
		try
		{
			return ['accepted' => $this->adapter->$method($code, $filter), 'error' => null];
		}
		catch (\Throwable $exception)
		{
			return ['accepted' => false, 'error' => get_class($exception)];
		}
	}

	/** @return int[] */
	private static function positiveIds(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids), static fn (int $id): bool => $id > 0,
		)));
	}

	/** Captures both comment schemas while the chat still carries its original parent pair. */
	public function onChatDeleted(Chat $chat): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		$chatId = $chat->getId() ?? 0;
		if ($chat instanceof Chat\CommentChat)
		{
			$postId = $chat->getParentMessageId();
			$this->deferDeletion([
				$postId > 0 ? DeletionAddress::ofPost(
					$chat->getParentChatId() ?? 0,
					ContentBuilder::buildMessageKey($postId),
				) : null,
				DeletionAddress::ofChat($chatId),
			]);

			return;
		}

		$this->deferDeletion($this->captureChatDeletionAddresses([$chatId]));
	}

	/**
	 * Auto-deletion switched on makes every message of the chat non-indexable by the rule of the
	 * registry, and the facade never re-reads that rule: what the chat already has in the index goes off
	 * it whole, the same address a deleted chat is taken off by.
	 *
	 * Switching the setting back off brings nothing back: the messages of the time it stood are simply
	 * not indexed, and an undershow is the direction the domain allows.
	 */
	public function onMessagesAutoDeleteEnabled(int $chatId): void
	{
		if (!Features::isMessageSearchIndexingEnabled() || $chatId <= 0)
		{
			return;
		}

		$this->deferDeletion($this->captureChatDeletionAddresses([$chatId]));
	}

	/**
	 * Deletion of a portal user: what he authored anywhere on the portal, and the chats erased together
	 * with him. Those chats matter on their own - they are erased whole, messages of the other party
	 * included, and nothing walks their entries by author.
	 *
	 * @param int[] $chatIds Chats deleted along with the user.
	 * @param DeletionAddress[] $postAddresses Anchors captured before successful authored-message deletion.
	 */
	public function onPortalUserDeleted(int $userId, array $chatIds = [], array $postAddresses = []): void
	{
		if (!Features::isMessageSearchIndexingEnabled() || $userId <= 0)
		{
			return;
		}

		$this->deferDeletion([
			DeletionAddress::ofAuthor($userId),
			...$this->captureChatDeletionAddresses($chatIds),
			...$postAddresses,
		]);
	}

	/**
	 * Captures related post and thread metadata before the legacy authored-message SQL removes the posts.
	 *
	 * @return DeletionAddress[]
	 */
	public function captureAuthorPostAddresses(int $userId): array
	{
		if (!Features::isMessageSearchIndexingEnabled() || $userId <= 0)
		{
			return [];
		}

		$addresses = [];
		$lastId = 0;
		do
		{
			$rows = ChatTable::query()
				->setSelect(['ID', 'PARENT_ID', 'PARENT_MID'])
				->registerRuntimeField('AUTHOR_POST', new Reference(
					'AUTHOR_POST',
					MessageTable::class,
					[
						'=this.PARENT_MID' => 'ref.ID',
						'=this.PARENT_ID' => 'ref.CHAT_ID',
					],
					['join_type' => 'INNER'],
				))
				->where('TYPE', Chat::IM_TYPE_COMMENT)
				->where('AUTHOR_POST.AUTHOR_ID', $userId)
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit(self::METADATA_CHUNK)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];
				$post = DeletionAddress::ofPost(
					(int)$row['PARENT_ID'],
					ContentBuilder::buildMessageKey((int)$row['PARENT_MID']),
				);
				if ($post !== null)
				{
					$addresses[$post->getKey()] = $post;
				}
				$thread = DeletionAddress::ofChat($lastId);
				$addresses[$thread->getKey()] = $thread;
			}
		}
		while (count($rows) === self::METADATA_CHUNK);

		return array_values($addresses);
	}

	/**
	 * Entry of the one-off walks: the very same registry, builder and adapter the online pipeline
	 * writes through, and the entry is replaced whole, so a repeated walk creates no duplicate.
	 *
	 * Synchronous on purpose. The core stores the cursor of the stepper only after execute() has
	 * returned, so a deferred write would let the cursor pass records whose write is still queued.
	 *
	 * @return bool Whether the entry of the message stands as the rule of the domain says it should. A
	 *              walk may not carry its cursor past a message that answered false: the index would
	 *              then be missing an entry nothing comes back for.
	 */
	public function reindexMessage(Message $message, Chat $chat): bool
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return true;
		}

		return $this->index($message, $chat, true);
	}

	private function defer(callable $work): void
	{
		if (!Features::isMessageSearchIndexingEnabled())
		{
			return;
		}

		BackgroundJobPromise::deferJob($work);
	}

	/**
	 * @return bool Whether the entry now stands as the rule says it should.
	 */
	private function index(Message $message, Chat $chat, bool $overwrite): bool
	{
		$messageId = $message->getMessageId();
		if ($messageId === null)
		{
			return true;
		}

		// a rewrite is the only moment the pipeline learns that the rule has turned against a message the
		// index already holds, and the facade never re-reads the registry: an entry left standing here
		// goes on being found by the text the rule has just forbidden
		if (!$this->hygieneRegistry->isIndexable($message, $chat))
		{
			return $this->takeEntryOff($messageId);
		}

		$entry = $this->contentBuilder->build($message, $chat);
		if ($entry === [])
		{
			return true;
		}

		// an entry no code reaches is not written at all, and a rewrite takes off the one already
		// standing: the core replaces the codes of an entry only when the new set is not empty, so
		// the names the chat no longer holds would stay on it
		if ($entry['PERMISSIONS'] === [])
		{
			return $this->takeEntryOff($messageId);
		}

		return $this->adapter->index($messageId, $entry, $overwrite);
	}

	/** Removes the domain item without scheduling IM recovery after a refused command. */
	private function takeEntryOff(int $messageId): bool
	{
		return $this->adapter->deleteByMessageIds([$messageId]);
	}

	/**
	 * Entries of a comment live on its channel, addressed by the key of the post, and a relation of a
	 * comment chat is a subscription to the thread. A command by such a chat would miss every entry it
	 * means to reach and, on an archive collected before the comments were readdressed, would hand out
	 * findability by subscription instead.
	 */
	private function isAddressedByParentChat(Chat $chat): bool
	{
		return $chat instanceof Chat\CommentChat;
	}

	/**
	 * Captures post and thread anchors before deletion strategies can remove their metadata.
	 *
	 * @param int[] $postIds
	 * @return DeletionAddress[]
	 */
	public function capturePostAddresses(int $chatId, array $postIds): array
	{
		$postIds = self::positiveIds($postIds);
		if (!Features::isMessageSearchIndexingEnabled() || $chatId <= 0 || $postIds === [])
		{
			return [];
		}

		$addresses = [];
		foreach ($postIds as $postId)
		{
			$addresses[] = DeletionAddress::ofPost($chatId, ContentBuilder::buildMessageKey($postId));
		}

		return [...$addresses, ...$this->captureCommentChatAddresses([$chatId], $postIds)];
	}

	/** @param DeletionAddress[] $addresses Anchors of successfully deleted posts. */
	public function onPostsDeleted(array $addresses): void
	{
		$this->deferDeletion($addresses);
	}

	/** @return DeletionAddress[] */
	private function captureChatDeletionAddresses(array $chatIds): array
	{
		$chatIds = self::positiveIds($chatIds);
		$addresses = [];
		foreach ($chatIds as $chatId)
		{
			$addresses[] = DeletionAddress::ofChat($chatId);
		}

		return [...$addresses, ...$this->captureCommentChatAddresses($chatIds)];
	}

	/** @return DeletionAddress[] */
	private function captureCommentChatAddresses(
		array $chatIds,
		?array $postIds = null,
		?int $boundaryMessageId = null,
	): array
	{
		$addresses = [];
		$postChunks = $postIds === null ? [null] : array_chunk($postIds, self::METADATA_CHUNK);
		foreach (array_chunk($chatIds, self::METADATA_CHUNK) as $chatChunk)
		{
			foreach ($postChunks as $postChunk)
			{
				$addresses = [
					...$addresses,
					...$this->captureCommentChatChunk($chatChunk, $postChunk, $boundaryMessageId),
				];
			}
		}

		return $addresses;
	}

	/** @return DeletionAddress[] */
	private function captureCommentChatChunk(
		array $chatIds,
		?array $postIds,
		?int $boundaryMessageId,
	): array
	{
		$addresses = [];
		$lastId = 0;
		do
		{
			$query = ChatTable::query()
				->setSelect(['ID'])
				->where('TYPE', Chat::IM_TYPE_COMMENT)
				->whereIn('PARENT_ID', $chatIds)
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit(self::METADATA_CHUNK)
			;
			if ($postIds !== null)
			{
				$query->whereIn('PARENT_MID', $postIds);
			}
			if ($boundaryMessageId !== null)
			{
				$query->where('PARENT_MID', '<', $boundaryMessageId);
			}
			$rows = $query->fetchAll();
			foreach ($rows as $row)
			{
				$lastId = (int)$row['ID'];
				$addresses[] = DeletionAddress::ofChat($lastId);
			}
		}
		while (count($rows) === self::METADATA_CHUNK);

		return $addresses;
	}

	/** @param array<DeletionAddress|null> $addresses */
	private function deferDeletion(array $addresses): void
	{
		$unique = [];
		foreach ($addresses as $address)
		{
			if ($address !== null)
			{
				$unique[$address->getKey()] = $address;
			}
		}
		if ($unique === [])
		{
			return;
		}

		$this->defer(fn () => $this->takeAddressesOff(array_values($unique)));
	}

	/** @param DeletionAddress[] $addresses */
	private function takeAddressesOff(array $addresses): void
	{
		$chatIds = [];
		foreach ($addresses as $address)
		{
			if ($address->type === DeletionAddress::CHAT)
			{
				$chatIds[] = (string)$address->id;
			}
			else
			{
				$this->adapter->deleteByFilter($address->toFilter());
			}
		}
		foreach (array_chunk($chatIds, self::METADATA_CHUNK) as $chunk)
		{
			$this->adapter->deleteByFilter(['=PARAM1' => $chunk]);
		}
	}

	private static function getDeletionPortion(): int
	{
		return max(1, (int)Option::get('im', self::DELETION_PORTION_OPTION, self::DEFAULT_DELETION_PORTION));
	}

	/** Reads current message content and membership when the request-end job runs. */
	protected function indexStoredMessage(int $messageId, Chat $chat, bool $overwrite = true): void
	{
		$message = new Message($messageId);
		if ($message->getMessageId() === null)
		{
			if (!$this->takeEntryOff($messageId))
			{
				(new Logger(self::LOG_TAG))->log('The index refused deletion of missing message ' . $messageId);
			}

			return;
		}

		$addressedChatId = $chat instanceof Chat\CommentChat ? $chat->getParentChatId() : $chat->getId();
		$this->permissionBuilder->forgetChat($addressedChatId ?? 0);
		if (!$this->index($message, $chat, $overwrite))
		{
			(new Logger(self::LOG_TAG))->log('The current message entry was refused for message ' . $messageId);
		}
	}

	private function pushToDeleteBuffer(array $messageIds): void
	{
		$messageIds = array_filter(array_map('intval', $messageIds), static fn (int $messageId): bool => $messageId > 0);
		if ($messageIds === [])
		{
			return;
		}

		if (!$this->isFlushScheduled)
		{
			$this->isFlushScheduled = true;
			$this->defer(fn () => $this->flushDeleteBuffer());
		}

		foreach ($messageIds as $messageId)
		{
			$this->deleteBuffer[] = (int)$messageId;
		}
	}

	/** Sends every buffered domain ID once in bounded commands, including after a refused chunk. */
	private function flushDeleteBuffer(): void
	{
		$this->isFlushScheduled = false;
		$portion = self::getDeletionPortion();

		while ($this->deleteBuffer !== [])
		{
			$messageIds = array_slice($this->deleteBuffer, 0, $portion);
			if (!$this->adapter->deleteByMessageIds($messageIds))
			{
				(new Logger(self::LOG_TAG))->log(
					'The index refused a deletion of ' . count($messageIds) . ' message entries'
				);
			}

			$this->deleteBuffer = array_slice($this->deleteBuffer, count($messageIds));
		}
	}
}
