<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Conversation;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internal\Repository\MessageConversationListRepository;
use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationSummary;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

class ConversationPlacementStateService
{
	public const MAX_PLACEMENTS = 100;
	public const ERROR_INVALID_PLACEMENTS = 'INVALID_PLACEMENTS';

	public function __construct(
		private readonly MessageConversationListRepository $repository = new MessageConversationListRepository(),
		private readonly ConversationMailboxAccessService $mailboxAccess = new ConversationMailboxAccessService(),
	)
	{
	}

	/**
	 * @param list<array{rowId: string, dirMd5: string}> $placements
	 * @return Result Data: states by rowId (isRead, matched), missing rowIds
	 */
	public function read(
		int $userId,
		int $mailboxId,
		string $conversationId,
		array $placements,
		array $filter = [],
	): Result
	{
		$result = new Result();
		$expected = [];
		$uidIds = [];
		if (count($placements) > self::MAX_PLACEMENTS)
		{
			return $result->addError($this->invalidPlacements());
		}
		foreach ($placements as $placement)
		{
			if (
				!is_array($placement)
				|| !is_string($placement['rowId'] ?? null)
				|| !is_string($placement['dirMd5'] ?? null)
				|| preg_match('/^[a-f0-9]{32}$/D', $placement['dirMd5']) !== 1
			)
			{
				return $result->addError($this->invalidPlacements());
			}
			$rowId = $placement['rowId'];
			$rowParts = MessageIdentity::parseRowId($rowId);
			if (
				$rowParts === null
				|| (isset($expected[$rowId]) && $expected[$rowId] !== $placement['dirMd5'])
			)
			{
				return $result->addError($this->invalidPlacements());
			}
			$expected[$rowId] = $placement['dirMd5'];
			if ($rowParts['mailboxId'] === (string)$mailboxId)
			{
				$uidIds[$rowId] = $rowParts['uidId'];
			}
		}

		$access = $this->mailboxAccess->check($mailboxId, $userId);
		if (!$access->isSuccess())
		{
			return $result->addErrors($access->getErrors());
		}
		$folders = Feature::isMessageConversationGridAvailable()
			? $this->repository->findSyncFoldersIfReady($mailboxId)
			: null;
		if ($folders === null)
		{
			return $result->addError(new Error(
				'The conversation projection is not available.', ConversationItemsService::ERROR_STALE_CONVERSATION,
			));
		}

		$id = ConversationSummary::readConversationId($conversationId);
		if ($id === null)
		{
			return $result->addError(new Error(
				'The conversation identifier is malformed.', ConversationItemsService::ERROR_CONVERSATION_NOT_FOUND,
			));
		}
		if ($this->repository->findConversationMailboxId($id) !== $mailboxId)
		{
			return $result->addError(new Error(
				'The conversation is no longer available in the mailbox.',
				ConversationItemsService::ERROR_STALE_CONVERSATION,
			));
		}

		$folders = array_filter(
			$folders,
			static fn(array $folder): bool => !$folder['isSpam'] && !$folder['isTrash'] && !$folder['isDraft'],
		);
		$dirs = array_values(array_column($folders, 'md5'));
		$rows = $this->repository->readPlacementStates($mailboxId, $id, array_values($uidIds), $dirs);
		$matchedFilter = ConversationFilter::forSearch(
			$mailboxId, $userId, ConversationFilter::supportedOnly($filter), $dirs,
		);
		$matched = $matchedFilter === null ? null : $this->repository->findMatchedMessageIds(
			$mailboxId, array_values(array_unique(array_column($rows, 'messageId'))), $matchedFilter,
		);
		$states = [];
		$missing = [];
		foreach ($expected as $rowId => $dirMd5)
		{
			$row = isset($uidIds[$rowId]) ? ($rows[$uidIds[$rowId]] ?? null) : null;
			if ($row === null || $row['dirMd5'] !== $dirMd5)
			{
				$missing[] = $rowId;
				continue;
			}
			$states[$rowId] = [
				'isRead' => $row['isRead'],
				'matched' => $matched === null || isset($matched[$row['messageId']]),
			];
		}

		return $result->setData(['states' => $states, 'missing' => $missing]);
	}

	private function invalidPlacements(): Error
	{
		return new Error('Expected at most 100 placements with rowId and dirMd5.', self::ERROR_INVALID_PLACEMENTS);
	}
}
