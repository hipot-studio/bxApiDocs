<?php

declare(strict_types=1);

namespace Bitrix\Disk\Analytics;

use Bitrix\Disk\Analytics\Context\SectionStrategyInterface;
use Bitrix\Disk\Analytics\Context\ElementStrategyInterface;
use Bitrix\Disk\Analytics\Enum\Event;
use Bitrix\Disk\File;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\User;
use Bitrix\Main\Analytics\AnalyticsEvent;

class FileEvent
{
	private DiskObject $diskObject;

	public function __construct(
		private readonly File $file,
		private readonly SectionStrategyInterface|ElementStrategyInterface $contextStrategy,
	)
	{
		$this->diskObject = new DiskObject($this->file);
	}

	public function buildAnalyticsEvent(Event $event, ?int $userId = null): AnalyticsEvent
	{
		$analyticsEvent = new AnalyticsEvent($event->value, DiskAnalytics::TOOL, DiskAnalytics::CATEGORY);
		$analyticsEvent
			->setType($this->getFileType())
			->setP1('size_' . $this->getSize())
			->setP5('ext_' . $this->getExtension())
		;

		$userType = $this->getUserType($userId);
		if ($userType !== null)
		{
			$analyticsEvent->setP2($userType);
		}

		if ($this->contextStrategy instanceof SectionStrategyInterface)
		{
			$analyticsEvent->setSection($this->contextStrategy->getSection());
			$analyticsEvent->setSubSection($this->contextStrategy->getSubSection());
		}

		if ($this->contextStrategy instanceof ElementStrategyInterface)
		{
			$analyticsEvent->setElement($this->contextStrategy->getElement());
		}

		if ($this->diskObject->isInCollab())
		{
			$analyticsEvent->setP4('collabId_' . $this->diskObject->getCollabId());
		}

		return $analyticsEvent;
	}

	private function getSize(): int
	{
		return (int)$this->file->getSize();
	}

	private function getExtension(): string
	{
		return mb_strtolower($this->file->getExtension());
	}

	private function getUserType(?int $userId): ?string
	{
		$user = $userId === null ? $this->file->getCreateUser() : User::loadById($userId);
		if ($user?->getId() === null)
		{
			return null;
		}

		return match (true)
		{
			$user->isCollaber() => 'user_collaber',
			$user->isExtranetUser() => 'user_extranet',
			$user->isIntranetUser() => 'user_intranet',
			default => null,
		};
	}

	private function getFileType(): string
	{
		return match ((int)$this->file->getTypeFile()) {
			TypeFile::DOCUMENT => 'document',
			TypeFile::IMAGE => 'image',
			TypeFile::VIDEO => 'video',
			TypeFile::AUDIO => 'audio',
			TypeFile::ARCHIVE => 'archive',
			TypeFile::SCRIPT => 'script',
			TypeFile::KNOWN => 'known',
			TypeFile::VECTOR_IMAGE => 'vector_image',
			TypeFile::PDF => 'pdf',
			default => 'unknown',
		};
	}
}
