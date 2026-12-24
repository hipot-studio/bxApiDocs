<?php

namespace Bitrix\Calendar\Sharing;

use Bitrix\Calendar\Core\Event\Tools\Dictionary;
use Bitrix\Calendar\Sharing\Link\EventLink;
use Bitrix\Calendar\Sharing\Link\EventLinkMapper;
use Bitrix\Main\Loader;
use Bitrix\Calendar\Internal\Integration\Call\ConferenceGateway;

class SharingConference
{
	private const CONFERENCE_PATH = 'video/';
	private const CONFERENCE_TYPE = 'VIDEOCONF';
	/** @var EventLink  */
	private EventLink $eventLink;

	/**
	 * @param EventLink $eventLink
	 */
	public function __construct(EventLink $eventLink)
	{
		$this->eventLink = $eventLink;
	}

	/**
	 * @return int|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function getConferenceChatId(): ?int
	{
		if (!$this->checkPossibilityOfCreatingLink())
		{
			return null;
		}

		if ($this->eventLink->getConferenceId())
		{
			return $this->getConferenceChatIdByAlias($this->eventLink->getConferenceId());
		}

		$conference = $this->createAndRegisterConference(Analytics::MANAGER_STARTED);

		if (!$conference)
		{
			return null;
		}

		return $conference->getData()['CHAT_ID'];
	}

	/**
	 * @return string|null
	 * @throws \Bitrix\Calendar\Core\Base\BaseException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\LoaderException
	 */
	public function getConferenceLink(): ?string
	{
		if (!$this->checkPossibilityOfCreatingLink())
		{
			return null;
		}

		if ($this->eventLink->getConferenceId())
		{
			return $this->getConferenceUrl($this->eventLink->getConferenceId());
		}

		$conference = $this->createAndRegisterConference(Analytics::CLIENT_STARTED);

		if (!$conference)
		{
			return null;
		}

		return $this->getConferenceUrl($this->eventLink->getConferenceId());
	}

	private function createAndRegisterConference(string $analyticsStartedBy)
	{
		$conference = $this->createConference();

		if (!$conference)
		{
			return null;
		}

		Analytics::getInstance()->sendChatCreated($this->eventLink, $analyticsStartedBy);

		$this->eventLink->setConferenceId($conference->getData()['ALIAS_DATA']['ALIAS']);

		(new EventLinkMapper())->update($this->eventLink);

		return $conference;
	}

	private function createConference()
	{
		$event = \CCalendarEvent::GetList([
			'arFilter' => [
				'ID' => $this->eventLink->getObjectId(),
			],
			'fetchAttendees' => true,
			'checkPermissions' => false,
		]);

		$event = $event[0] ?? false;
		if (
			!$event
			|| !in_array(
				$event['EVENT_TYPE'] ?? null,
				[Dictionary::EVENT_TYPE['shared_crm'], Dictionary::EVENT_TYPE['shared']],
				true
			)
		)
		{
			return false;
		}

		$attendeesId = [];
		$attendeesCodes = $event['ATTENDEE_LIST'] ?? [];
		foreach ($attendeesCodes as $attendee)
		{
			if (
				isset($attendee['id'])
				&& in_array($attendee['status'] ?? null, Dictionary::MEETING_STATUS, true)
				&& $attendee['status'] !== Dictionary::MEETING_STATUS['No']
				&& $attendee['status'] !== Dictionary::MEETING_STATUS['Host']
			)
			{
				$attendeesId[] = $attendee['id'];
			}
		}

		if (empty($attendeesId))
		{
			return null;
		}

		$contextUserId = null;
		$authorId = $attendeesId[0];
		if (ConferenceGateway::isSyncEnabled())
		{
			// The booking link supplies the employee principal; the visitor never owns the scheduled room.
			$authorId = (int)$this->eventLink->getOwnerId();
			if ($authorId <= 0)
			{
				return null;
			}
			$attendeesId[] = $authorId;
			$attendeesId = array_values(array_unique($attendeesId));
			$contextUserId = $authorId;
		}

		$conference = ConferenceGateway::create([
			'USERS' => $attendeesId,
			'TITLE' => $event['NAME'],
			'AUTHOR_ID' => $authorId,
		], $contextUserId);

		if ($conference->getErrors())
		{
			return null;
		}

		return $conference;
	}

	/**
	 * @param string $alias
	 * @return int|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function getConferenceChatIdByAlias(string $alias): ?int
	{
		$aliasInfo = \Bitrix\Im\Model\AliasTable::query()
			->setSelect(['*'])
			->where('ALIAS', $alias)
			->where('ENTITY_TYPE', self::CONFERENCE_TYPE)
			->exec()->fetch()
		;

		if (!$aliasInfo)
		{
			return null;
		}

		return (int)$aliasInfo['ENTITY_ID'];
	}

	/**
	 * @return bool
	 * @throws \Bitrix\Main\LoaderException
	 */
	private function checkPossibilityOfCreatingLink(): bool
	{
		return Loader::includeModule('im') && Loader::includeModule('call');
	}

	/**
	 * @param $conferenceId
	 * @return string|null
	 */
	private function getConferenceUrl($conferenceId): ?string
	{
		return ConferenceGateway::getLink(
			(string)$conferenceId,
			(int)$this->eventLink->getOwnerId(),
			\CCalendar::GetServerPath() . '/' . self::CONFERENCE_PATH . $conferenceId,
		);
	}
}
