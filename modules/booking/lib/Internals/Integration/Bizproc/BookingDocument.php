<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Bizproc;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Service\TestRun\TestRunService;
use Bitrix\Booking\Command\Booking\BookingResult;
use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingDeletionScenario;
use Bitrix\Booking\Entity\Booking\BookingVisitStatus;
use Bitrix\Booking\Entity\Client\ClientType;
use Bitrix\Booking\Entity\ExternalData\ItemType\CrmDealItemType;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Intranet\IntranetUser;
use Bitrix\Booking\Internals\Model\BookingTable;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\Booking\BookingSelect;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\Type\DateTime;

if (!Loader::includeModule('bizproc'))
{
	return;
}

/**
 * Field codes below are a published contract: a template stores them by name, so a rename after
 * the first release breaks templates already published on a portal.
 */
class BookingDocument implements \IBPWorkflowDocument
{
	public const MODULE_ID = 'booking';
	public const DOCUMENT_TYPE = 'BOOKING';

	public const FIELD_ID = 'ID';
	public const FIELD_DATE_FROM = 'DATE_FROM';
	public const FIELD_DATE_TO = 'DATE_TO';
	public const FIELD_RESOURCES = 'RESOURCES';
	public const FIELD_CONTACT = 'CONTACT';
	public const FIELD_IS_CONFIRMED = 'IS_CONFIRMED';
	public const FIELD_VISIT_STATUS = 'VISIT_STATUS';
	public const FIELD_IS_CANCELED_BY_CLIENT = 'IS_CANCELED_BY_CLIENT';
	public const FIELD_DEAL_ID = 'DEAL_ID';

	// Authoring and debugging act on templates of the whole portal, not on one booking.
	private const ADMIN_ONLY_OPERATIONS = [
		\CBPCanUserOperateOperation::CreateWorkflow,
		\CBPCanUserOperateOperation::CreateAutomation,
		\CBPCanUserOperateOperation::WriteDocument,
		\CBPCanUserOperateOperation::DebugAutomation,
	];

	public static function getEntityName(): string
	{
		return Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_ENTITY_NAME') ?? '';
	}

	public static function getComplexType(): array
	{
		return [self::MODULE_ID, static::class, self::DOCUMENT_TYPE];
	}

	public static function getComplexId(int $bookingId): array
	{
		return [self::MODULE_ID, static::class, (string)$bookingId];
	}

	public static function getDocumentType($documentId): string
	{
		return self::DOCUMENT_TYPE;
	}

	public static function getDocumentFields($documentType): array
	{
		return [
			self::FIELD_ID => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_ID') ?? '',
				'Type' => FieldType::INT,
			],
			self::FIELD_DATE_FROM => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_DATE_FROM') ?? '',
				'Type' => FieldType::DATETIME,
			],
			self::FIELD_DATE_TO => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_DATE_TO') ?? '',
				'Type' => FieldType::DATETIME,
			],
			self::FIELD_RESOURCES => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_RESOURCES') ?? '',
				'Type' => FieldType::INT,
				'Multiple' => true,
			],
			self::FIELD_CONTACT => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_CONTACT') ?? '',
				'Type' => FieldType::ENTITYSELECTOR,
				'Settings' => self::getContactSelectorSettings(),
			],
			self::FIELD_IS_CONFIRMED => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_IS_CONFIRMED') ?? '',
				'Type' => FieldType::BOOL,
			],
			self::FIELD_VISIT_STATUS => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_VISIT_STATUS') ?? '',
				'Type' => FieldType::SELECT,
				'Options' => self::getVisitStatusOptions(),
			],
			self::FIELD_IS_CANCELED_BY_CLIENT => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_IS_CANCELED_BY_CLIENT') ?? '',
				'Type' => FieldType::BOOL,
			],
			self::FIELD_DEAL_ID => [
				'Name' => Loc::getMessage('BOOKING_BIZPROC_DOCUMENT_FIELD_DEAL_ID') ?? '',
				'Type' => FieldType::INT,
			],
		];
	}

	public static function getDocument($documentId): array
	{
		$booking = self::readBooking(Container::getBookingRepository(), (int)$documentId);

		return $booking === null ? [] : self::getDocumentValues($booking);
	}

	/**
	 * Deleted bookings are read too: a workflow started by the cancellation trigger outlives the
	 * booking it runs for, and an empty document reads as a missing one.
	 */
	public static function readBooking(BookingRepositoryInterface $repository, int $bookingId): Booking|null
	{
		$collection = $repository->getList(
			limit: 1,
			filter: new BookingFilter(['ID' => $bookingId, 'INCLUDE_DELETED' => true]),
			select: (new BookingSelect(['CLIENTS', 'RESOURCES', 'EXTERNAL_DATA']))->prepareSelect(),
		);

		return $collection->getFirstCollectionItem();
	}

	public static function getDocumentValues(Booking $booking): array
	{
		$datePeriod = $booking->getDatePeriod();

		return [
			self::FIELD_ID => $booking->getId(),
			self::FIELD_DATE_FROM => self::formatDateTime($datePeriod?->getDateFrom()?->getTimestamp()),
			self::FIELD_DATE_TO => self::formatDateTime($datePeriod?->getDateTo()?->getTimestamp()),
			self::FIELD_RESOURCES => array_values($booking->getResourceCollection()->getEntityIds()),
			self::FIELD_CONTACT => self::getContactId($booking),
			self::FIELD_IS_CONFIRMED => self::formatBool($booking->isConfirmed()),
			self::FIELD_VISIT_STATUS => $booking->getVisitStatus()->value,
			self::FIELD_IS_CANCELED_BY_CLIENT => self::formatBool(
				BookingDeletionScenario::isClientDeletion($booking->getDeletionScenario()),
			),
			self::FIELD_DEAL_ID => self::getDealId($booking),
		];
	}

	public static function getContactSelectorSettings(): array
	{
		return [
			'entity' => ['id' => 'contact', 'dynamicLoad' => true, 'dynamicSearch' => true],
			'enableSearch' => true,
		];
	}

	private static function getContactId(Booking $booking): string|null
	{
		$client = $booking->getPrimaryClient();

		return $client?->getType()?->getCode() === ClientType::CODE_CONTACT ? (string)$client->getId() : null;
	}

	private static function getDealId(Booking $booking): int
	{
		$deal = $booking
			->getExternalDataCollection()
			->filterByType((new CrmDealItemType())->buildFilter())
			->getFirstCollectionItem()
		;

		return (int)$deal?->getValue();
	}

	/**
	 * Lists of processes and of their tasks read the name row by row, so it is a narrow read of its own
	 * and never goes through {@see self::getDocument()}.
	 */
	public static function getDocumentName($documentId): string
	{
		$row = BookingTable::getRow([
			'select' => ['NAME', 'DATE_FROM'],
			'filter' => ['=ID' => (int)$documentId],
		]);

		if ($row === null)
		{
			return '';
		}

		$name = trim((string)$row['NAME']);
		if ($name !== '')
		{
			return $name;
		}

		return Loc::getMessage(
			'BOOKING_BIZPROC_DOCUMENT_NAME',
			['#DATE#' => (string)self::formatDateTime((int)$row['DATE_FROM'])],
		) ?? '';
	}

	/**
	 * The booking of a test run is made the way the add-booking action makes it, from the values of its form.
	 *
	 * @param array<string, mixed> $fields properties of the add-booking action by their names
	 */
	public static function createTestDocument(string $documentType, array $fields, int $createdById): string
	{
		if (!self::canUserManageBookings($createdById))
		{
			throw new \Exception(BookingActivityService::getAccessDeniedMessage());
		}

		$result = BookingActivityService::makeAddCommand($fields, $createdById)->run();
		$booking = ($result instanceof BookingResult && $result->isSuccess()) ? $result->getBooking() : null;

		if ($booking === null)
		{
			throw new \Exception(BookingActivityService::getErrorMessage($result));
		}

		return (string)$booking->getId();
	}

	public static function getTestRunDeclaration(): ?array
	{
		if (!static::isTestRunDocumentSupported())
		{
			return null;
		}

		return [
			'createActivity' => 'BookingAddActivity',
			'documentSelector' => ['entityId' => 'booking'],
		];
	}

	protected static function isTestRunDocumentSupported(): bool
	{
		return method_exists(TestRunService::class, 'supportsNewDocumentAutomationSuppression');
	}

	public static function createDocument($parentDocumentId, $arFields)
	{
		throw new NotImplementedException('Currently unavailable.');
	}

	public static function updateDocument($documentId, $arFields)
	{
		throw new NotImplementedException('Currently unavailable.');
	}

	public static function deleteDocument($documentId)
	{
		throw new NotImplementedException('Currently unavailable.');
	}

	public static function publishDocument($documentId): bool
	{
		return true;
	}

	public static function unpublishDocument($documentId): bool
	{
		return true;
	}

	public static function lockDocument($documentId, $workflowId): bool
	{
		return true;
	}

	public static function unlockDocument($documentId, $workflowId): bool
	{
		return true;
	}

	public static function isDocumentLocked($documentId, $workflowId): bool
	{
		return false;
	}

	public static function canUserOperateDocument($operation, $userId, $documentId, $arParameters = []): bool
	{
		if (!self::canUserOperate($operation, (int)$userId))
		{
			return false;
		}

		return self::documentExists((int)$documentId);
	}

	public static function canUserOperateDocumentType($operation, $userId, $documentType, $arParameters = []): bool
	{
		return self::canUserOperate($operation, (int)$userId);
	}

	/**
	 * A deleted booking stays operable: a workflow started by the cancellation trigger outlives the
	 * booking it runs for.
	 */
	private static function documentExists(int $documentId): bool
	{
		return $documentId > 0 && BookingTable::getRow([
			'select' => ['ID'],
			'filter' => ['=ID' => $documentId],
		]) !== null;
	}

	/**
	 * The module has no permissions of its own per booking, so the boundary of the document is the one
	 * its controllers keep: an intranet user operates every booking, and a booking carries personal data
	 * of its clients, so a user from outside the intranet operates none.
	 */
	public static function canUserManageBookings(int $userId): bool
	{
		return IntranetUser::isFromIntranet($userId);
	}

	private static function canUserOperate($operation, int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if ((new \CBPWorkflowTemplateUser($userId))->isAdmin())
		{
			return true;
		}

		if (in_array((int)$operation, self::ADMIN_ONLY_OPERATIONS, true))
		{
			return false;
		}

		return self::canUserManageBookings($userId);
	}

	public static function getDocumentAdminPage($documentId): string
	{
		return '/booking/detail/' . (int)$documentId . '/';
	}

	public static function getDocumentForHistory($documentId, $historyIndex)
	{
		throw new NotImplementedException('Currently unavailable.');
	}

	public static function recoverDocumentFromHistory($documentId, $arDocument): bool
	{
		return true;
	}

	public static function getAllowableOperations($documentType): array
	{
		return [];
	}

	public static function getAllowableUserGroups($documentType): array
	{
		return [];
	}

	public static function getUsersFromUserGroup($group, $documentId): array
	{
		return [];
	}

	private static function getVisitStatusOptions(): array
	{
		$options = [];

		foreach (BookingVisitStatus::cases() as $visitStatus)
		{
			$options[$visitStatus->value] = Loc::getMessage(
				'BOOKING_BIZPROC_DOCUMENT_VISIT_STATUS_' . mb_strtoupper($visitStatus->name),
			) ?? '';
		}

		return $options;
	}

	private static function formatDateTime(int|null $timestamp): string|null
	{
		return $timestamp === null
			? null
			: DateTime::createFromTimestamp($timestamp)->format(DateTime::getFormat())
		;
	}

	private static function formatBool(bool|null $value): string
	{
		return $value === true ? 'Y' : 'N';
	}
}
