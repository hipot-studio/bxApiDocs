<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Operation\HandOut\GetIssuedFileUrl;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Service\UserService;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;

class ResultService
{
	public const ERROR_NOT_FOUND = 'SIGN_HAND_OUT_RESULT_NOT_FOUND';
	public const ERROR_PAGE_INVALID = 'SIGN_HAND_OUT_RESULT_PAGE_INVALID';

	private const DATE_FORMAT = \DateTimeInterface::ATOM;

	public function __construct(
		private readonly HandOutRepository $handOutRepository,
		private readonly CompositionService $compositionService,
		private readonly KitMetadataService $metadataService,
		private readonly UserService $userService,
	)
	{
	}

	public function getForOwner(int $operationId, int $userId, int $page, int $pageSize): Main\Result
	{
		$result = new Main\Result();
		$handOut = $this->handOutRepository->getById($operationId);
		if ($handOut === null || $handOut->createdById !== $userId)
		{
			return $result->addError(new Main\Error('Hand-out result not found', self::ERROR_NOT_FOUND));
		}

		if ($page < 1 || $pageSize < 1)
		{
			return $result->addError(new Main\Error('Invalid result page', self::ERROR_PAGE_INVALID));
		}

		$composition = $this->compositionService->readPage($handOut, $page, $pageSize);
		$users = $this->userService->listByIds(array_map(
			static fn(HandOutItem $item): int => $item->userId,
			$composition->items->toArray(),
		));

		$items = [];
		foreach ($composition->items as $item)
		{
			$user = $users->getByIdMap($item->userId);
			$items[] = $this->presentItem($item, $user, $userId);
		}

		$metadata = $this->metadataService->get($handOut);

		return $result->setData([
			'operation' => [
				'id' => $handOut->getId(),
				'status' => $handOut->status->value,
				'kitName' => $metadata['title'],
				'dateIssued' => $composition->lastIssuedAt?->format(self::DATE_FORMAT),
				'recipientCount' => $handOut->recipientCount,
				'documentCount' => $handOut->documentCount,
				'issuedCount' => $composition->issuedCount,
				'failedCount' => $composition->failedCount,
				'isSingleRecipient' => $handOut->recipientCount === 1,
				'archiveStatus' => $handOut->archiveStatus?->value,
				'archiveUrl' => $handOut->archiveStatus === ArchiveStatus::Ready
					? $this->makeFileUrl(IssuedFileSubject::Operation, $handOut->getId(), $userId)
					: null
				,
			],
			'items' => $items,
			'page' => $composition->page,
			'pageSize' => $composition->pageSize,
			'totalCount' => $composition->totalCount,
		]);
	}

	/**
	 * @return array{itemId: int, userId: int, employeeName: string, avatarUrl: ?string,
	 *     result: string, failureReason: ?string, dateIssued: ?string, fileUrl: ?string}
	 */
	private function presentItem(HandOutItem $item, ?Item\User $user, int $ownerId): array
	{
		return [
			'itemId' => $item->getId(),
			'userId' => $item->userId,
			'employeeName' => $user === null ? '' : $this->userService->getUserName($user),
			'avatarUrl' => $user === null ? null : $this->userService->getUserAvatar($user),
			'result' => $item->status->value,
			'failureReason' => $item->failureReason?->value,
			'dateIssued' => $item->dateIssued?->format(self::DATE_FORMAT),
			'fileUrl' => $item->status === HandOutItemStatus::Issued
				? $this->makeFileUrl(IssuedFileSubject::OperationItem, $item->getId(), $ownerId)
				: null
			,
		];
	}

	private function makeFileUrl(IssuedFileSubject $subject, int $subjectId, int $userId): ?string
	{
		$urlResult = (new GetIssuedFileUrl($subject, $subjectId, $userId))->launch();
		if (!$urlResult->isSuccess())
		{
			return null;
		}

		$url = (string)($urlResult->getData()['url'] ?? '');

		return $url === '' ? null : $url;
	}
}
