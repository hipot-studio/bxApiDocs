<?php

declare(strict_types=1);

namespace Bitrix\Disk\Analytics;

use Bitrix\Disk\Analytics\Context\ContextForCreateFile;
use Bitrix\Disk\Analytics\Context\ContextForUnattachedObject;
use Bitrix\Disk\Analytics\Context\ContextForUploadFileToAttach;
use Bitrix\Disk\Analytics\Context\ContextForUploadFileToIm;
use Bitrix\Disk\Analytics\Context\ElementStrategyInterface;
use Bitrix\Disk\Analytics\Context\SectionStrategyInterface;
use Bitrix\Disk\Analytics\Enum\DocumentHandlerType;
use Bitrix\Disk\Analytics\Enum\Event;
use Bitrix\Disk\Analytics\Enum\ImSection;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\Folder;
use Bitrix\Disk\File;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\NotImplementedException;

class DiskAnalytics
{
	public const TOOL = 'files';
	public const CATEGORY = 'file_operations';
	/** @internal The caller records a final refusal after the write returns. */
	public const DEFER_BLOCKED_UPLOAD_EVENT_OPTION = 'deferBlockedUploadEvent';

	public static function sendUploadFileDirectlyToDiskByIdEvent(int $fileId): void
	{
		$file = File::loadById($fileId);
		$context = new ContextForUnattachedObject($file);

		self::sendFileEvent($file, $context, Event::FileUploaded);
	}

	public static function sendDockedUploadFileEvent(File $file, int $userId): void
	{
		$context = new ContextForUnattachedObject($file);
		(new FileEvent($file, $context))->buildAnalyticsEvent(Event::FileUploaded, $userId)
			->setUserId($userId)
			->setElement('docked_uploader')
			->send()
		;
	}

	public static function sendUploadFileToAttachEvent(File $file, AttachedObject $attachedObject): void
	{
		$context = new ContextForUploadFileToAttach($attachedObject);

		self::sendFileEvent($file, $context, Event::FileUploaded);
	}

	/**
	 * Sends the label of a file uploaded to a chat.
	 *
	 * @param File $file
	 * @param ImSection $imSection
	 * @param int|null $userId User of the label if greater than 0, otherwise the current user.
	 * @return void
	 */
	public static function sendUploadFileToImEvent(File $file, ImSection $imSection, ?int $userId = null): void
	{
		$context = new ContextForUploadFileToIm($imSection);

		self::sendFileEvent($file, $context, Event::FileUploaded, $userId);
	}

	public static function sendCreationFileThroughExternalServicesEvent(File $file, DocumentHandler $documentHandler): void
	{
		try
		{
			$service = $documentHandler::getCode();
		}
		catch (NotImplementedException)
		{
			$service = 'unknown_service';
		}

		$context = new ContextForCreateFile($file, $service);

		self::sendFileEvent($file, $context, Event::FileCreated);
	}

	public static function sendCreationFileEvent(File $file, DocumentHandlerType $documentHandlerType): void
	{
		$context = new ContextForCreateFile($file, $documentHandlerType->value);

		self::sendFileEvent($file, $context, Event::FileCreated);
	}

	public static function sendAddFolderEvent(Folder $folder): void
	{
		$context = new ContextForUnattachedObject($folder);

		$analyticsEvent = new AnalyticsEvent(Event::FolderAdded->value, self::TOOL, self::CATEGORY);
		$analyticsEvent
			->setSection($context->getSection())
			->setSubSection($context->getSubSection())
			->send()
		;
	}

	public static function sendBlockedUploadEvent(string $code, int $userId, array $writeOptions = []): void
	{
		if ($userId <= 0 || !empty($writeOptions[self::DEFER_BLOCKED_UPLOAD_EVENT_OPTION]))
		{
			return;
		}

		$type = match ($code)
		{
			File::ERROR_PERSONAL_QUOTA_EXCEEDED => 'personal_quota',
			File::ERROR_FORMAT_RESTRICTED => 'upload_format',
			default => null,
		};
		if ($type === null)
		{
			return;
		}

		try
		{
			(new AnalyticsEvent('block_upload', self::TOOL, 'restrictions'))
				->setType($type)
				->setStatus(AnalyticsEvent::STATUS_ERROR)
				->setUserId($userId)
				->send()
			;
		}
		catch (\Throwable)
		{
			// A collector error must not replace the original write refusal.
		}
	}

	private static function sendFileEvent(
		File $file,
		SectionStrategyInterface|ElementStrategyInterface $context,
		Event $eventType,
		?int $userId = null,
	): void
	{
		$analyticsEvent = (new FileEvent($file, $context))->buildAnalyticsEvent($eventType);
		if ($userId !== null && $userId > 0)
		{
			$analyticsEvent->setUserId($userId);
		}

		$analyticsEvent->send();
	}
}
