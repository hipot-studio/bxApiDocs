<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Bizproc;

use Bitrix\Booking\Command\Booking\AddBookingCommand;
use Bitrix\Booking\Command\Booking\ConfirmBookingCommand;
use Bitrix\Booking\Command\Booking\CreateBookingFromWaitListItemCommand;
use Bitrix\Booking\Command\Booking\RemoveBookingCommand;
use Bitrix\Booking\Command\Booking\UnconfirmBookingCommand;
use Bitrix\Booking\Command\Booking\UpdateBookingCommand;
use Bitrix\Booking\Command\WaitListItem\AddWaitListItemCommand;
use Bitrix\Booking\Command\WaitListItem\UpdateWaitListItemCommand;
use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingDeletionScenario;
use Bitrix\Booking\Entity\Client\Client;
use Bitrix\Booking\Entity\Client\ClientCollection;
use Bitrix\Booking\Entity\Client\ClientType;
use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\EntityWithClientRelationInterface;
use Bitrix\Booking\Entity\EntityWithExternalDataRelationInterface;
use Bitrix\Booking\Entity\ExternalData\ExternalDataCollection;
use Bitrix\Booking\Entity\ExternalData\ExternalDataItem;
use Bitrix\Booking\Entity\ExternalData\ItemType\CrmDealItemType;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Entity\WaitListItem\WaitListItem;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Model\BookingTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use DateTimeImmutable;
use DateTimeZone;

final class BookingActivityService
{
	public const PROPERTY_DATE_FROM = 'DateFrom';
	public const PROPERTY_DATE_TO = 'DateTo';
	public const PROPERTY_RESOURCES = 'Resources';
	public const PROPERTY_CONTACT = 'Contact';
	public const PROPERTY_COMPANY = 'Company';
	public const PROPERTY_DEAL = 'Deal';
	public const PROPERTY_NOTE = 'Note';
	public const PROPERTY_NAME = 'Name';

	private const CLIENT_MODULE_ID = 'crm';

	/** A command reports a technical phrase in English, so only the code of its error is worth translating. */
	private const ERROR_PHRASES = [
		Exception::CODE_BOOKING_CREATE => 'BOOKING_BIZPROC_ACTIVITY_ERROR_CREATE',
		Exception::CODE_BOOKING_REMOVE => 'BOOKING_BIZPROC_ACTIVITY_ERROR_REMOVE',
		Exception::CODE_BOOKING_UPDATE => 'BOOKING_BIZPROC_ACTIVITY_ERROR_UPDATE',
		Exception::CODE_BOOKING_NOT_FOUND => 'BOOKING_BIZPROC_ACTIVITY_ERROR_NOT_FOUND',
		Exception::CODE_BOOKING_INTERSECTION => 'BOOKING_BIZPROC_ACTIVITY_ERROR_INTERSECTION',
		Exception::CODE_BOOKING_CONFIRMATION_FAILED => 'BOOKING_BIZPROC_ACTIVITY_ERROR_CONFIRM',
		Exception::CODE_BOOKING_CONFIRMATION_ALREADY_CONFIRMED => 'BOOKING_BIZPROC_ACTIVITY_ERROR_ALREADY_CONFIRMED',
		Exception::CODE_BOOKING_UNCONFIRMATION_FAILED => 'BOOKING_BIZPROC_ACTIVITY_ERROR_UNCONFIRM',
		Exception::CODE_BOOKING_UNCONFIRMATION_ALREADY_UNCONFIRMED => 'BOOKING_BIZPROC_ACTIVITY_ERROR_ALREADY_UNCONFIRMED',
		Exception::CODE_WAIT_LIST_ITEM_CREATE => 'BOOKING_BIZPROC_ACTIVITY_ERROR_WAIT_LIST_CREATE',
		Exception::CODE_WAIT_LIST_ITEM_UPDATE => 'BOOKING_BIZPROC_ACTIVITY_ERROR_WAIT_LIST_UPDATE',
		Exception::CODE_BOOKING_FROM_WAIT_LIST_ITEM_CREATE => 'BOOKING_BIZPROC_ACTIVITY_ERROR_WAIT_LIST_CONVERT',
	];

	public static function makeBooking(array $properties): Booking
	{
		return self::applyProperties(new Booking(), $properties);
	}

	/**
	 * The entity selector submits a list even for a single value, and an expression resolved at run time
	 * brings whatever the variable holds, so a single-value property keeps the first id of anything it gets.
	 */
	public static function toEntityId(mixed $value): int
	{
		return self::toIdList($value)[0] ?? 0;
	}

	/**
	 * Every property of a booking action carries a date or an id, and a value none of them can be read from
	 * is dropped silently: unchecked, the action reports a change it never made.
	 */
	public static function isValueReadable(string $propertyId, mixed $value): bool
	{
		if (\CBPHelper::isEmptyValue($value))
		{
			return true;
		}

		return match ($propertyId)
		{
			self::PROPERTY_DATE_FROM, self::PROPERTY_DATE_TO => (int)\CBPHelper::makeTimestamp($value) > 0,
			self::PROPERTY_NOTE, self::PROPERTY_NAME => self::toStringValue($value) !== '',
			default => self::toIdList($value) !== [],
		};
	}

	public static function getInvalidPropertyMessage(string $propertyName): string
	{
		return Loc::getMessage(
			'BOOKING_BIZPROC_ACTIVITY_ERROR_INVALID_PROPERTY',
			['#PROPERTY#' => $propertyName],
		) ?? '';
	}

	/** An expression resolved at run time brings whatever the variable holds, list included. */
	public static function toStringValue(mixed $value): string
	{
		$first = \CBPHelper::makeArrayFlat($value)[0] ?? '';

		return is_scalar($first) ? (string)$first : '';
	}

	public static function isBookingDeleted(int $bookingId): bool|null
	{
		$row = $bookingId > 0
			? BookingTable::getRow(['select' => ['ID', 'IS_DELETED'], 'filter' => ['=ID' => $bookingId]])
			: null
		;

		return $row === null ? null : ($row['IS_DELETED'] === 'Y');
	}

	/**
	 * Overbooking follows the same policy as the manager interface and REST: intersections allowed there are
	 * allowed here too, and a portal with the overbooking feature off still rejects them in BookingService.
	 */
	public static function makeAddCommand(array $properties, int $createdBy): AddBookingCommand
	{
		return new AddBookingCommand(
			createdBy: $createdBy,
			booking: self::makeBooking($properties),
			allowOverbooking: true,
		);
	}

	/** An unfilled property leaves its part of the booking as it was read. */
	public static function applyProperties(Booking $booking, array $properties): Booking
	{
		$datePeriod = self::toDatePeriod($properties);
		if ($datePeriod !== null)
		{
			$booking->setDatePeriod($datePeriod);
		}

		$resources = self::toResources($properties[self::PROPERTY_RESOURCES] ?? null);
		if (!$resources->isEmpty())
		{
			$booking->setResourceCollection($resources);
		}

		self::applyClientProperties($booking, $properties);

		return $booking;
	}

	public static function makeWaitListItem(array $properties): WaitListItem
	{
		return self::applyWaitListItemProperties(new WaitListItem(), $properties);
	}

	/** An unfilled property leaves its part of the wait list item as it was read. */
	public static function applyWaitListItemProperties(WaitListItem $waitListItem, array $properties): WaitListItem
	{
		$note = self::toStringValue($properties[self::PROPERTY_NOTE] ?? null);
		if ($note !== '')
		{
			$waitListItem->setNote($note);
		}

		self::applyClientProperties($waitListItem, $properties);

		return $waitListItem;
	}

	/** A wait list item holds the clients of a booking to come, so both fill them the same way. */
	private static function applyClientProperties(
		EntityWithClientRelationInterface&EntityWithExternalDataRelationInterface $entity,
		array $properties,
	): void
	{
		$clients = self::toClients($properties);
		if ($clients !== [])
		{
			$entity->setClientCollection(
				new ClientCollection(...self::keepClientsOfUntouchedTypes($entity, $clients), ...$clients),
			);
		}

		$deal = self::toDealExternalData($properties[self::PROPERTY_DEAL] ?? null);
		if ($deal !== null)
		{
			$entity->setExternalDataCollection(self::replaceDeal($entity->getExternalDataCollection(), $deal));
		}
	}

	/** A booking carries external data of other types too (a calendar event, catalog items) and they stay. */
	private static function replaceDeal(ExternalDataCollection $current, ExternalDataItem $deal): ExternalDataCollection
	{
		$kept = $current->filterByType((new CrmDealItemType())->buildFilter(), exclude: true);
		$kept->add($deal);

		return $kept;
	}

	/**
	 * Contacts and companies share one collection, so an unfilled property must not drop the other type.
	 *
	 * @param list<Client> $newClients
	 * @return list<Client>
	 */
	private static function keepClientsOfUntouchedTypes(
		EntityWithClientRelationInterface $entity,
		array $newClients,
	): array
	{
		$replacedCodes = array_map(
			static fn(Client $client): string|null => $client->getType()?->getCode(),
			$newClients,
		);

		$kept = [];
		foreach ($entity->getClientCollection()->getCollectionItems() as $client)
		{
			if (!in_array($client->getType()?->getCode(), $replacedCodes, true))
			{
				$kept[] = $client;
			}
		}

		return $kept;
	}

	public static function makeUpdateCommand(Booking $booking, int $updatedBy): UpdateBookingCommand
	{
		return new UpdateBookingCommand(
			updatedBy: $updatedBy,
			booking: $booking,
			allowOverbooking: true,
		);
	}

	public static function makeConfirmCommand(int $bookingId, int $updatedBy): ConfirmBookingCommand
	{
		return new ConfirmBookingCommand(
			id: $bookingId,
			updatedBy: $updatedBy,
		);
	}

	public static function makeUnconfirmCommand(int $bookingId, int $updatedBy): UnconfirmBookingCommand
	{
		return new UnconfirmBookingCommand(
			id: $bookingId,
			updatedBy: $updatedBy,
		);
	}

	public static function makeAddWaitListItemCommand(array $properties, int $createdBy): AddWaitListItemCommand
	{
		return new AddWaitListItemCommand(
			createdBy: $createdBy,
			waitListItem: self::makeWaitListItem($properties),
		);
	}

	public static function makeUpdateWaitListItemCommand(
		WaitListItem $waitListItem,
		int $updatedBy,
	): UpdateWaitListItemCommand
	{
		return new UpdateWaitListItemCommand(
			updatedBy: $updatedBy,
			waitListItem: $waitListItem,
		);
	}

	/** Overbooking follows the policy of the manager interface, the way the booking actions do. */
	public static function makeCreateBookingFromWaitListItemCommand(
		int $waitListItemId,
		array $properties,
		int $createdBy,
	): CreateBookingFromWaitListItemCommand
	{
		$name = self::toStringValue($properties[self::PROPERTY_NAME] ?? null);

		return new CreateBookingFromWaitListItemCommand(
			waitListItemId: $waitListItemId,
			resources: self::toResourceFields($properties[self::PROPERTY_RESOURCES] ?? null),
			datePeriod: self::toDatePeriodFields($properties),
			createdBy: $createdBy,
			name: $name === '' ? null : $name,
			allowOverbooking: true,
		);
	}

	public static function makeRemoveCommand(int $bookingId, int $removedBy): RemoveBookingCommand
	{
		return new RemoveBookingCommand(
			id: $bookingId,
			removedBy: $removedBy,
			scenario: BookingDeletionScenario::Manager,
		);
	}

	public static function getAccessDeniedMessage(): string
	{
		return Loc::getMessage('BOOKING_BIZPROC_ACTIVITY_ERROR_ACCESS_DENIED') ?? '';
	}

	public static function getErrorMessage(Result|null $result): string
	{
		foreach ($result?->getErrors() ?? [] as $error)
		{
			$phraseCode = self::ERROR_PHRASES[(int)$error->getCode()] ?? null;
			if ($phraseCode !== null)
			{
				return Loc::getMessage($phraseCode) ?? '';
			}
		}

		return Loc::getMessage('BOOKING_BIZPROC_ACTIVITY_ERROR_DEFAULT') ?? '';
	}

	/**
	 * A booking without a deal of its own gets a freshly created one
	 * ({@see \Bitrix\Booking\Internals\Service\DealForBookingService::createAndLinkDeal()}),
	 * so passing a deal here is what binds the booking to an existing one instead.
	 */
	private static function toDealExternalData(mixed $value): ExternalDataItem|null
	{
		$dealId = self::toEntityId($value);

		return $dealId === 0
			? null
			: (new CrmDealItemType())->createItem()->setValue((string)$dealId)
		;
	}

	/** A period needs both bounds: one date alone leaves the period of the booking as it was. */
	private static function toDatePeriod(array $properties): DatePeriod|null
	{
		$from = (int)\CBPHelper::makeTimestamp($properties[self::PROPERTY_DATE_FROM] ?? null);
		$to = (int)\CBPHelper::makeTimestamp($properties[self::PROPERTY_DATE_TO] ?? null);

		if ($from <= 0 || $to <= 0)
		{
			return null;
		}

		$timezone = new DateTimeZone(date_default_timezone_get());

		return new DatePeriod(
			(new DateTimeImmutable('@' . $from))->setTimezone($timezone),
			(new DateTimeImmutable('@' . $to))->setTimezone($timezone),
		);
	}

	private static function toResources(mixed $value): ResourceCollection
	{
		return new ResourceCollection(...array_map(
			static fn(int $id): Resource => (new Resource())->setId($id),
			self::toIdList($value),
		));
	}

	/** {@see \Bitrix\Booking\Internals\Service\BookingService::buildFromWaitListItem()} maps them from arrays. */
	private static function toResourceFields(mixed $value): array
	{
		return array_map(
			static fn(int $id): array => ['id' => $id],
			self::toIdList($value),
		);
	}

	private static function toDatePeriodFields(array $properties): array
	{
		$datePeriod = self::toDatePeriod($properties);
		if ($datePeriod === null)
		{
			return [];
		}

		$bound = static fn(DateTimeImmutable $date): array => [
			'timestamp' => $date->getTimestamp(),
			'timezone' => $date->getTimezone()->getName(),
		];

		return [
			'from' => $bound($datePeriod->getDateFrom()),
			'to' => $bound($datePeriod->getDateTo()),
		];
	}

	/**
	 * A booking holds one contact and one company, the way the client popup of a booking fills them.
	 *
	 * @return list<Client>
	 */
	private static function toClients(array $properties): array
	{
		$companyId = self::toEntityId($properties[self::PROPERTY_COMPANY] ?? null);
		$contactId = self::toEntityId($properties[self::PROPERTY_CONTACT] ?? null)
			?: Container::getCrmClientDataProvider()->getLinkedContactId($companyId)
		;

		$idByType = [
			ClientType::CODE_CONTACT => $contactId,
			ClientType::CODE_COMPANY => $companyId,
		];

		$clients = [];
		foreach ($idByType as $code => $id)
		{
			if ($id > 0)
			{
				$clients[] = (new Client())
					->setId($id)
					->setType((new ClientType())->setModuleId(self::CLIENT_MODULE_ID)->setCode($code))
				;
			}
		}

		return $clients;
	}

	/**
	 * @return list<int>
	 */
	private static function toIdList(mixed $value): array
	{
		if (\CBPHelper::isEmptyValue($value))
		{
			return [];
		}

		$ids = [];

		foreach (\CBPHelper::makeArrayFlat($value) as $item)
		{
			if (!is_scalar($item))
			{
				continue;
			}

			foreach (explode(',', (string)$item) as $part)
			{
				$id = (int)trim($part);
				if ($id > 0)
				{
					$ids[$id] = $id;
				}
			}
		}

		return array_values($ids);
	}
}
