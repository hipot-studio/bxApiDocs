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
use Bitrix\StaffTrack\Public\Command\Delivery\AddBase;
use Bitrix\StaffTrack\Public\Command\Delivery\DeleteBase;
use Bitrix\StaffTrack\Public\Command\Delivery\UpdateBase;
use Bitrix\StaffTrack\Public\Provider\Delivery\BaseProvider;

/**
 * Bases of the deliveries section the zones start from: stafftrack.Delivery.Base.*. The defaults of the base
 * controller (Authentication, Csrf) stay, the section filter is appended to them, and the actions that change state
 * are bound to POST.
 *
 * The zones page sends a JSON body: the engine binds it to the arguments of an action only through the content type
 * filter, which keeps the form data as well.
 */
class Base extends Controller
{
	private const CONTENT_TYPES = [
		null,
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
	 * @return array{bases: list<array>}
	 */
	#[CloseSession]
	public function listAction(): array
	{
		return ['bases' => (new BaseProvider($this->userId))->list()];
	}

	/**
	 * What the deletion of the base touches ({@see BaseProvider::deleteCheck()}); none when there is no such base.
	 *
	 * @return array{routes: int, dates: int}|null
	 */
	#[CloseSession]
	#[ContentType(self::CONTENT_TYPES)]
	public function checkDeleteAction(int $id): ?array
	{
		return (new BaseProvider($this->userId))->deleteCheck($id);
	}

	/**
	 * @param array $base {title, address?, latitude, longitude, mode?, zoneIds?}
	 * @return array{base: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function addAction(array $base): ?array
	{
		$result = (new AddBase($this->userId))->execute($base);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['base' => $result->getData()['base']];
	}

	/**
	 * @param array $base the keys of the addition; the ones that did not come are left as stored
	 * @return array{base: array}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function updateAction(int $id, array $base): ?array
	{
		$result = (new UpdateBase($this->userId))->execute($id, $base);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['base' => $result->getData()['base']];
	}

	/**
	 * @return array{baseId: int}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	#[ContentType(self::CONTENT_TYPES)]
	public function deleteAction(int $id): ?array
	{
		$result = (new DeleteBase($this->userId))->execute($id);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['baseId' => $result->getData()['baseId']];
	}
}
