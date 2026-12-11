<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Calendar;

use Bitrix\Calendar\Core\Event\Tools\Dictionary;
use Bitrix\Calendar\Core\Mappers;
use Bitrix\Calendar\Core\Section\Section;
use Bitrix\Calendar\Public\Provider\UserSectionProvider;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class CalendarSectionProvider
{
	public function getSectionForUser(int $userId): array
	{
		if (!Loader::includeModule('calendar'))
		{
			return [];
		}

		// Temporary fallback: remove once booking requires calendar with UserSectionProvider.
		if (!class_exists(UserSectionProvider::class))
		{
			$meetingSectionId = (int)\CCalendar::GetMeetingSection($userId, true);
			$sectionId = $this->findSectionId($userId, $meetingSectionId) ?? $this->createDefaultSection($userId);

			return ['sectionId' => $sectionId];
		}

		$provider = ServiceLocator::getInstance()->get(UserSectionProvider::class);

		return ['sectionId' => $provider->getSectionIdForEvent($userId)];
	}

	private function findSectionId(int $userId, int $meetingSectionId): int|null
	{
		$sections = (new Mappers\Section())->getMap(
			[
				'=CAL_TYPE' => Dictionary::CALENDAR_TYPE['user'],
				'=OWNER_ID' => $userId,
				'=ACTIVE' => 'Y',
			],
			null,
			['ID' => 'ASC'],
		);

		$firstSectionId = null;
		/** @var Section $section */
		foreach ($sections as $section)
		{
			if ($this->isVirtualGoogle($section))
			{
				continue;
			}

			$sectionId = (int)$section->getId();
			if ($sectionId === $meetingSectionId)
			{
				return $sectionId;
			}

			$firstSectionId ??= $sectionId;
		}

		return $firstSectionId;
	}

	private function createDefaultSection(int $userId): int
	{
		$section = \CCalendarSect::CreateDefault([
			'type' => Dictionary::CALENDAR_TYPE['user'],
			'ownerId' => $userId,
		]);

		return (int)($section['ID'] ?? 0);
	}

	private function isVirtualGoogle(Section $section): bool
	{
		if ($section->isVirtual())
		{
			return true;
		}

		$googleId = (string)$section->getGoogleId();

		return
			$googleId !== ''
			&& \CCalendarSect::CheckGoogleVirtualSection($googleId, (string)$section->getExternalType())
		;
	}
}
