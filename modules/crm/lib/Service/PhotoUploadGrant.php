<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\Item;
use Bitrix\Main\Application;
use Bitrix\Main\Result;

/** A server-only receipt; every adoption repeats the signed stage proof for the actual target. */
final class PhotoUploadGrant
{
	private ?array $verifiedStage = null;
	private ?array $verifiedTarget = null;
	private ?array $reservation = null;

	private function __construct(
		private readonly string $token,
		private readonly array $context,
		private readonly int $fileId,
	)
	{
	}

	public static function verify(string $token, array $context, mixed $id, array $target): Result
	{
		$result = Container::getInstance()->getFileUploader()->verifyPhotoStage($token, $context, $id, $target);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return (new Result())->setData(['grant' => new self($token, $context, $result->getData()['fileId'])]);
	}

	public function verifyFor(Item $item, int $userId): Result
	{
		$result = Container::getInstance()->getFileUploader()->verifyPhotoStage($this->token, $this->context, $this->fileId, [
			'userId' => $userId, 'fieldName' => 'PHOTO', 'entityTypeId' => $item->getEntityTypeId(),
			'entityId' => $item->getId(), 'categoryId' => (int)$item->getCategoryId(),
		]);
		$this->verifiedStage = $result->isSuccess() ? $result->getData()['stage'] : null;
		$this->verifiedTarget = $result->isSuccess() ? $result->getData()['target'] : null;

		return $result;
	}

	/** Called only after successful verification, before preparing the independent Disk resource. */
	public function consume(): void
	{
		$session = Application::getInstance()->getSession();
		$stages = $session->get(FileUploader::PHOTO_STAGE_SESSION_KEY) ?? [];
		if ($this->verifiedStage === null || $this->verifiedTarget === null || $this->reservation !== null
			|| ($stages[$this->context['cid']][$this->fileId] ?? null) !== $this->verifiedStage)
		{
			throw new \Bitrix\Main\InvalidOperationException('PHOTO_FILE_NOT_ALLOWED');
		}
		$this->reservation = ['stage' => $this->verifiedStage, 'target' => $this->verifiedTarget];
		unset($stages[$this->context['cid']][$this->fileId]);
		if (($stages[$this->context['cid']] ?? []) === [])
		{
			unset($stages[$this->context['cid']]);
		}
		$session->set(FileUploader::PHOTO_STAGE_SESSION_KEY, $stages);
	}

	/** Called only for a definite pre-root failure or a confirmed rollback. */
	public function restore(): void
	{
		if ($this->reservation === null)
		{
			return;
		}
		try
		{
			$restored = Container::getInstance()->getFileUploader()->restorePhotoStage(
				$this->token, $this->context, $this->fileId,
				$this->reservation['target'], $this->reservation['stage'],
			);
			if ($restored)
			{
				$this->reservation = null;
			}
		}
		catch (\Throwable)
		{
			// Invalid or unavailable context leaves the source to native temporary-file GC.
		}
	}

	/** A committed owner has its own Disk copy; remove only the reserved native source. */
	public function removeCommittedSource(): void
	{
		if ($this->reservation === null)
		{
			return;
		}
		try
		{
			$pending = Container::getInstance()->getFileUploader()
				->getPhotoPendingFile($this->reservation['stage'], $this->fileId)
			;
			$pending?->remove();
		}
		catch (\Throwable)
		{
			// Keep the native pending receipt for regular GC if immediate cleanup fails.
		}
		$this->reservation = null;
	}
}
