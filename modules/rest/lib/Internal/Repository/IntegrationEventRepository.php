<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Repository;

use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\EventTable;
use Bitrix\Rest\Internal\Entity\Event;
use Bitrix\Rest\Internal\Repository\Mapper\IntegrationEventMapper;

class IntegrationEventRepository
{
	private const BOT_EVENT_PREFIX = 'ONIMBOT';
	private const BOT_APP_ID_PREFIX = 'custom';
	private const BOT_USER_ID = 0;
	private const UPDATED_FIELDS = ['EVENT_HANDLER', 'USER_ID', 'TITLE', 'APPLICATION_TOKEN', 'INTEGRATION_ID'];

	public function __construct(
		private readonly IntegrationEventMapper $mapper = new IntegrationEventMapper(),
	)
	{
	}

	/**
	 * @return Event[]
	 */
	public function getBotEvents(int $integrationId): array
	{
		return array_values(
			array_filter(
				$this->getByIntegrationId($integrationId),
				fn(Event $event): bool => $this->isBotEvent($event),
			),
		);
	}

	/**
	 * @return Event[]
	 */
	public function getOutgoingEvents(int $integrationId): array
	{
		return array_values(
			array_filter(
				$this->getByIntegrationId($integrationId),
				fn(Event $event): bool => !$this->isBotEvent($event),
			),
		);
	}

	/**
	 * @return Event[]
	 */
	public function getLegacyBotEvents(string $botAppId): array
	{
		if ($botAppId === '')
		{
			return [];
		}

		$tokens = [$botAppId];
		if (mb_stripos($botAppId, self::BOT_APP_ID_PREFIX) === 0)
		{
			$clientId = mb_substr($botAppId, mb_strlen(self::BOT_APP_ID_PREFIX));
			if ($clientId !== '')
			{
				$tokens[] = $clientId;
			}
		}

		$query = EventTable::query()
			->setSelect(['*'])
			->whereIn('APPLICATION_TOKEN', $tokens)
			->whereLike('EVENT_NAME', self::BOT_EVENT_PREFIX . '%')
			->where('USER_ID', self::BOT_USER_ID)
			->where(Query::filter()->logic('or')->whereNull('APP_ID')->where('APP_ID', 0))
			->where(Query::filter()->logic('or')->whereNull('INTEGRATION_ID')->where('INTEGRATION_ID', 0))
			->setOrder(['ID' => 'ASC'])
		;

		return $this->fetchEvents($query);
	}

	public function save(Event $event): void
	{
		$fields = $this->mapper->convertToFields($event);
		$eventId = $event->getId();

		try
		{
			if ($eventId === null)
			{
				$result = EventTable::add($fields);
			}
			else
			{
				$result = EventTable::update($eventId, array_intersect_key($fields, array_flip(self::UPDATED_FIELDS)));
			}
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Unable to save integration event: ' . implode(', ', $result->getErrorMessages()),
			);
		}

		if ($eventId === null)
		{
			$event->setId((int)$result->getId());
		}
	}

	public function delete(int $eventId): void
	{
		try
		{
			$result = EventTable::delete($eventId);
		}
		catch (\Exception $e)
		{
			throw new PersistenceException($e->getMessage(), previous: $e);
		}

		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Unable to delete integration event: ' . implode(', ', $result->getErrorMessages()),
			);
		}
	}

	/**
	 * @return Event[]
	 */
	private function getByIntegrationId(int $integrationId): array
	{
		$query = EventTable::query()
			->setSelect(['*'])
			->where('INTEGRATION_ID', $integrationId)
			->setOrder(['ID' => 'ASC'])
		;

		return $this->fetchEvents($query);
	}

	/**
	 * @return Event[]
	 */
	private function fetchEvents(Query $query): array
	{
		$events = [];
		foreach ($query->fetchCollection() as $ormModel)
		{
			$events[] = $this->mapper->convertFromOrm($ormModel);
		}

		return $events;
	}

	private function isBotEvent(Event $event): bool
	{
		return empty($event->getAppId())
			&& (int)$event->getUserId() === self::BOT_USER_ID
			&& str_starts_with(mb_strtoupper($event->getName()), self::BOT_EVENT_PREFIX)
		;
	}
}
