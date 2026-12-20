<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Entity\Thumbnail;

use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\Type\DateTime;

/**
 * A b_file of a version waiting for its background thumbnail, or sent to a build.
 * Statuses and priorities are the constants of ThumbnailQueueTable.
 */
final class ThumbnailQueueItem implements EntityInterface
{
	private ?int $id = null;
	private ?int $fileId = null;
	private ?int $objectId = null;
	private ?ThumbnailKind $kind = null;
	private ?int $priority = null;
	private ?int $status = null;
	private int $attempts = 0;
	private ?DateTime $notBefore = null;
	private ?DateTime $sentAt = null;
	private ?int $errorCode = null;

	public function getId(): ?int
	{
		return $this->id;
	}

	public function setId(?int $id): self
	{
		$this->id = $id;

		return $this;
	}

	public function getFileId(): ?int
	{
		return $this->fileId;
	}

	public function setFileId(?int $fileId): self
	{
		$this->fileId = $fileId;

		return $this;
	}

	public function getObjectId(): ?int
	{
		return $this->objectId;
	}

	public function setObjectId(?int $objectId): self
	{
		$this->objectId = $objectId;

		return $this;
	}

	public function getKind(): ?ThumbnailKind
	{
		return $this->kind;
	}

	public function setKind(?ThumbnailKind $kind): self
	{
		$this->kind = $kind;

		return $this;
	}

	public function getPriority(): ?int
	{
		return $this->priority;
	}

	public function setPriority(?int $priority): self
	{
		$this->priority = $priority;

		return $this;
	}

	public function getStatus(): ?int
	{
		return $this->status;
	}

	public function setStatus(?int $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function getAttempts(): int
	{
		return $this->attempts;
	}

	public function setAttempts(int $attempts): self
	{
		$this->attempts = $attempts;

		return $this;
	}

	public function getNotBefore(): ?DateTime
	{
		return $this->notBefore;
	}

	public function setNotBefore(?DateTime $notBefore): self
	{
		$this->notBefore = $notBefore;

		return $this;
	}

	public function getSentAt(): ?DateTime
	{
		return $this->sentAt;
	}

	public function setSentAt(?DateTime $sentAt): self
	{
		$this->sentAt = $sentAt;

		return $this;
	}

	public function getErrorCode(): ?int
	{
		return $this->errorCode;
	}

	public function setErrorCode(?int $errorCode): self
	{
		$this->errorCode = $errorCode;

		return $this;
	}
}
