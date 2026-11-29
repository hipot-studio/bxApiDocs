<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Result\HandOut\IssuedFileDownloadResult;
use Bitrix\Sign\Service;
use Bitrix\Sign\Service\HandOut\OperationArchiveService;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;

final class CreateSelectedArchive implements Contract\Operation
{
	public const ERROR_NOT_FOUND = 'SIGN_HAND_OUT_SELECTED_ARCHIVE_NOT_FOUND';
	public const ERROR_SELECTION_INVALID = 'SIGN_HAND_OUT_SELECTED_ARCHIVE_SELECTION_INVALID';
	public const ERROR_ARCHIVE_UNAVAILABLE = 'SIGN_HAND_OUT_SELECTED_ARCHIVE_UNAVAILABLE';

	private const MAX_ITEM_COUNT = 1000;

	private readonly HandOutRepository $handOutRepository;
	private readonly OperationArchiveService $archiveService;

	/** @param list<mixed> $itemIds */
	public function __construct(
		private readonly int $operationId,
		private readonly array $itemIds,
		private readonly int $userId,
	)
	{
		$container = Service\Container::instance();
		$this->handOutRepository = $container->getHandOutRepository();
		$this->archiveService = $container->getHandOutOperationArchiveService();
	}

	public function launch(): Main\Result|IssuedFileDownloadResult
	{
		$itemIds = $this->normalizeItemIds($this->itemIds);
		if ($this->operationId < 1 || $this->userId < 1 || $itemIds === null)
		{
			return $this->refuse(self::ERROR_SELECTION_INVALID, 'Invalid archive selection');
		}

		$handOut = $this->handOutRepository->getById($this->operationId);
		if ($handOut === null || $handOut->createdById !== $this->userId)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Hand-out operation not found');
		}

		if (
			!in_array(DeliveryMethod::Archive, $handOut->deliveryMethods, true)
			|| $handOut->archiveStatus !== ArchiveStatus::Ready
			|| $handOut->archiveFileId === null
		)
		{
			return $this->refuse(self::ERROR_ARCHIVE_UNAVAILABLE, 'Archive of the operation is not ready');
		}

		$items = $this->handOutRepository->listItemsByIds($handOut->getId(), $itemIds);
		$loadedIds = [];
		foreach ($items as $item)
		{
			$loadedIds[] = $item->getId();
			if ($item->status !== HandOutItemStatus::Issued)
			{
				return $this->refuse(self::ERROR_SELECTION_INVALID, 'Selection contains an unavailable position');
			}
		}

		if ($loadedIds !== $itemIds)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'One or more hand-out positions were not found');
		}

		return $this->archiveService->createForItems($handOut, $items);
	}

	/**
	 * @param list<mixed> $itemIds
	 *
	 * @return list<int>|null
	 */
	private function normalizeItemIds(array $itemIds): ?array
	{
		if ($itemIds === [] || count($itemIds) > self::MAX_ITEM_COUNT)
		{
			return null;
		}

		$normalized = [];
		foreach ($itemIds as $itemId)
		{
			if (is_int($itemId))
			{
				$value = $itemId;
			}
			elseif (
				is_string($itemId)
				&& preg_match('/^[1-9][0-9]*$/D', $itemId) === 1
				&& $this->fitsPositiveInteger($itemId)
			)
			{
				$value = (int)$itemId;
			}
			else
			{
				return null;
			}

			if ($value < 1)
			{
				return null;
			}

			$normalized[$value] = $value;
		}

		$normalized = array_values($normalized);
		sort($normalized, SORT_NUMERIC);

		return $normalized;
	}

	private function fitsPositiveInteger(string $value): bool
	{
		$maximum = (string)PHP_INT_MAX;

		return strlen($value) < strlen($maximum)
			|| (strlen($value) === strlen($maximum) && strcmp($value, $maximum) <= 0)
		;
	}

	private function refuse(string $code, string $message): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error($message, $code));
	}
}
