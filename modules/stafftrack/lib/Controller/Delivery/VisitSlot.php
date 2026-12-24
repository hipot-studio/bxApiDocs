<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\ContentType;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Command\Delivery\SaveVisitSlots;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitSlotProvider;

/**
 * The slots of the time of a visit of the deliveries section: stafftrack.Delivery.VisitSlot.*. The defaults of the
 * base controller (Authentication, Csrf) stay, the section filter is appended to them, and the save is bound to POST.
 *
 * The save takes the list as a JSON body: the engine binds such a body to the arguments of an action only through
 * the content type filter, which keeps the form data as well.
 */
class VisitSlot extends Controller
{
	private const CONTENT_TYPES = [
		ActionFilter\ContentType::JSON,
		'application/x-www-form-urlencoded',
		'multipart/form-data',
	];

	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * @return array{slots: list<array{from: int, to: int}>}
	 */
	#[CloseSession]
	public function listAction(): array
	{
		return ['slots' => $this->visitSlotProvider()->list()];
	}

	/**
	 * @param array $slots a list of {from, to} in minutes from midnight
	 * @return array{slots: list<array{from: int, to: int}>}|null the saved list, sorted; a wrong list is refused by
	 *     {@see DeliveryErrorCode::FIELD_INVALID} with `customData.field` `slots`
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function saveAction(array $slots = []): ?array
	{
		$result = $this->saveVisitSlotsCommand()->execute($slots);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['slots' => $result->getData()['slots']];
	}

	protected function visitSlotProvider(): VisitSlotProvider
	{
		return new VisitSlotProvider();
	}

	protected function saveVisitSlotsCommand(): SaveVisitSlots
	{
		return new SaveVisitSlots($this->userId);
	}
}
