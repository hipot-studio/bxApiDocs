<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Service\File\File;
use Bitrix\Main\Diag\LoggerFactory;
use CFile;

class ResourceAvatarService
{
	private const LOGGER_ID = 'booking.resource.avatar';
	private const MODULE_ID = 'booking';

	public function handleAvatarCreate(Entity\Resource\Resource $resource): void
	{
		$loadedFile = $resource->getAvatar()?->getEncodedFile();
		if (!$loadedFile)
		{
			return;
		}

		$avatarId = $this->createAvatarFromBase64($loadedFile);
		if ($avatarId)
		{
			$resource->setAvatar(
				new Entity\File\File(id: $avatarId)
			);
		}
	}

	public function handleAvatarCopy(
		Entity\Resource\Resource $resource,
		Entity\Resource\Resource $sourceResource,
	): void
	{
		$sourceAvatarId = $sourceResource->getAvatar()?->getId();
		if (!$sourceAvatarId)
		{
			return;
		}

		if (!$this->isImageOfTheModule($sourceAvatarId))
		{
			$this->logFailedCopy(
				'Booking: the avatar of the source resource is not an image of the module',
				$sourceResource->getId(),
				$sourceAvatarId,
			);

			return;
		}

		$avatarId = (int)CFile::CopyFile($sourceAvatarId);
		if ($avatarId <= 0)
		{
			$this->logFailedCopy(
				'Booking: could not copy the avatar of the source resource',
				$sourceResource->getId(),
				$sourceAvatarId,
			);

			return;
		}

		$resource->setAvatar(
			new Entity\File\File(id: $avatarId)
		);
	}

	public function deleteAvatar(int|null $avatarId): void
	{
		if ($avatarId)
		{
			CFile::Delete($avatarId);
		}
	}

	public function handleAvatarUpdate(Entity\Resource\Resource $newResource, int|null $currentAvatarId): void
	{
		$newAvatarId = $newResource->getAvatar()?->getId();
		$loadedFile = $newResource->getAvatar()?->getEncodedFile();

		if (!$loadedFile && ($currentAvatarId === $newAvatarId))
		{
			return;
		}

		if ($currentAvatarId)
		{
			CFile::Delete($currentAvatarId);
		}

		if (!$loadedFile)
		{
			return;
		}

		$avatarId = $this->createAvatarFromBase64($loadedFile);
		if ($avatarId)
		{
			$newResource->setAvatar(
				new Entity\File\File(id: $avatarId)
			);
		}
	}

	private function isImageOfTheModule(int $fileId): bool
	{
		$file = CFile::GetFileArray($fileId);
		if (!is_array($file))
		{
			return false;
		}

		return ($file['MODULE_ID'] ?? '') === self::MODULE_ID
			&& CFile::IsImage($file['FILE_NAME'] ?? '', $file['CONTENT_TYPE'] ?? false);
	}

	public function logFailedCopy(string $message, int|null $sourceResourceId, int|null $sourceAvatarId = null): void
	{
		(new LoggerFactory())->createById(self::LOGGER_ID, isCheckEnabledFromRegistry: false)?->error(
			$message,
			[
				'sourceResourceId' => $sourceResourceId,
				'sourceAvatarId' => $sourceAvatarId,
			],
		);
	}

	private function createAvatarFromBase64(string $encodedFile): ?int
	{
		$avatar = File::createImageFromBase64($encodedFile);
		CFile::ResizeImage($avatar, ['width' => 240, 'height' => 240], BX_RESIZE_IMAGE_EXACT);

		$avatar['MODULE_ID'] = self::MODULE_ID;
		if (CFile::CheckImageFile($avatar))
		{
			return null;
		}

		$avatarId = CFile::SaveFile($avatar, 'booking', true);

		return is_int($avatarId) ? $avatarId : null;
	}
}
