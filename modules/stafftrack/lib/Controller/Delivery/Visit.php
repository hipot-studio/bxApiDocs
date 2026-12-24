<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Public\Command\Delivery\Visit\CreateVisit;
use Bitrix\StaffTrack\Public\Command\Delivery\Visit\UpdateVisit;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitProvider;
use Bitrix\StaffTrack\Public\Provider\Delivery\VisitSlotProvider;

/**
 * The form of a visit of a deal: stafftrack.Delivery.Visit.* (contract API-VISIT). The defaults of the base
 * controller (Authentication, Csrf) stay, the section filter is appended to them, and the actions that change state
 * are bound to POST.
 *
 * Except for product options in the dispatcher panel, actions require permission to change the deal in CRM.
 *
 * The form sends its parameters as a JSON body: the engine binds such a body to the arguments of an action only
 * through the content type filter, which keeps the form data of other callers as well. A JSON body keeps an empty
 * list, which the form data drops (an edit that removes every product).
 *
 * @phpstan-import-type VisitView from VisitProvider
 * @phpstan-import-type FormProduct from VisitProvider
 */
class Visit extends Controller
{
	private const CONTENT_TYPES = [
		ActionFilter\ContentType::JSON,
		'application/x-www-form-urlencoded',
		'multipart/form-data',
	];

	private const LATITUDE_LIMIT = 90;
	private const LONGITUDE_LIMIT = 180;

	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\ContentType(self::CONTENT_TYPES),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * What the form of a visit of the deal starts with, and the slots of the time it offers: the slots of the
	 * deliveries section, so the manager of the deal needs no access to the section.
	 *
	 * @return array|null as {@see VisitProvider::formDefaults()} gives it, with `visitSlots` — list<{from, to}> in
	 *     minutes from midnight
	 */
	#[CloseSession]
	public function getFormAction(int $dealId): ?array
	{
		if (!$this->canUpdateDeal($dealId))
		{
			return null;
		}

		return $this->visitProvider()->formDefaults($dealId) + ['visitSlots' => $this->visitSlotProvider()->list()];
	}

	/**
	 * @return array{products: list<FormProduct>}
	 */
	#[CloseSession]
	public function getProductOptionsAction(int $dealId): array
	{
		return ['products' => $this->visitProvider()->dealProductOptions($dealId)];
	}

	/**
	 * @return array{visit: VisitView}|null
	 */
	#[CloseSession]
	public function getAction(int $visitId): ?array
	{
		$visit = $this->readVisit($visitId);
		if ($visit === null)
		{
			return null;
		}

		return ['visit' => $visit];
	}

	/**
	 * The address of the place of a point moved on the map of the form: only the OSM source is asked, whatever map
	 * source the portal has chosen for CRM.
	 *
	 * @return array{address: ?string}|null `address` is null when the place is not found or the source does not answer
	 */
	#[CloseSession]
	public function addressAtAction(int $dealId, float $latitude, float $longitude): ?array
	{
		if (!$this->canUpdateDeal($dealId))
		{
			return null;
		}

		if (!$this->isOnMap($latitude, $longitude))
		{
			$this->addError(new Error('The point is off the map', self::ERROR_REQUIRED_PARAMETER));

			return null;
		}

		return ['address' => $this->visitProvider()->addressAt($latitude, $longitude)];
	}

	/**
	 * @param array $fields `{date: 'Y-m-d', window: {from, to}, address: {text, latitude, longitude}, comment,
	 *     products: list<{productRowId, quantity}>}`
	 * @return array{visit: VisitView}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function createAction(int $dealId, array $fields = []): ?array
	{
		if (!$this->canUpdateDeal($dealId))
		{
			return null;
		}

		return $this->answerWithVisitOf($this->createVisitCommand()->execute($dealId, $fields));
	}

	/**
	 * @param array $changes the changed groups `date`, `window`, `address`, `comment`, `products`
	 * @param array $expected the values of the changed groups the user saw
	 * @return array{visit: VisitView}|null the refusal {@see DeliveryErrorCode::STOP_CHANGED} carries the current
	 *     visit in `customData.visit`
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function updateAction(int $visitId, array $changes = [], array $expected = []): ?array
	{
		if ($this->readVisit($visitId) === null)
		{
			return null;
		}

		return $this->answerWithVisitOf($this->updateVisitCommand()->execute($visitId, $changes, $expected));
	}

	protected function visitProvider(): VisitProvider
	{
		return new VisitProvider($this->userId);
	}

	protected function visitSlotProvider(): VisitSlotProvider
	{
		return new VisitSlotProvider();
	}

	protected function createVisitCommand(): CreateVisit
	{
		return new CreateVisit($this->userId);
	}

	protected function updateVisitCommand(): UpdateVisit
	{
		return new UpdateVisit($this->userId);
	}

	/**
	 * @return VisitView|null null, with the error added, when there is no visit or its deal may not be changed
	 */
	private function readVisit(int $visitId): ?array
	{
		$visit = $visitId > 0 ? $this->visitProvider()->get($visitId) : null;
		if ($visit === null)
		{
			$this->addError(new Error('The visit is not found', DeliveryErrorCode::VISIT_NOT_FOUND));

			return null;
		}

		return $this->canUpdateDeal($visit['dealId']) ? $visit : null;
	}

	/**
	 * @return bool false, with the error added, when the user may not change the deal
	 */
	private function canUpdateDeal(int $dealId): bool
	{
		if ($dealId > 0 && $this->visitProvider()->canUpdateDeal($dealId))
		{
			return true;
		}

		$this->addError(new Error('The deal may not be changed', DeliveryErrorCode::ACCESS_DENIED));

		return false;
	}

	// NAN and the infinities fail the comparisons as well
	private function isOnMap(float $latitude, float $longitude): bool
	{
		return abs($latitude) <= self::LATITUDE_LIMIT && abs($longitude) <= self::LONGITUDE_LIMIT;
	}

	/**
	 * @param Result $result data `visit`
	 * @return array{visit: VisitView}|null
	 */
	private function answerWithVisitOf(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['visit' => $result->getData()['visit']];
	}
}
