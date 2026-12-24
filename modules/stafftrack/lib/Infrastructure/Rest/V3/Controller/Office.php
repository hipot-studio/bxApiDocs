<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\UnknownDtoPropertyException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Response\AddResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Interaction\Response\UpdateResponse;
use Bitrix\Rest\V3\Schema\Scope;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestNotFoundException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\AbstractOfficeRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\ActionFilter\OfficeCreateAccess;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficeItemDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficeRestMapper;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficeResultErrorMap;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\AddOfficeRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\DeleteOfficeRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\OfficeListRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\UpdateOfficeRequest;
use Bitrix\StaffTrack\Public\Command\Office\Add;
use Bitrix\StaffTrack\Public\Command\Office\Delete;
use Bitrix\StaffTrack\Public\Command\Office\OfficeDto;
use Bitrix\StaffTrack\Public\Command\Office\Update;
use Bitrix\StaffTrack\Public\Provider\OfficeProvider;

class Office extends AbstractOfficeRestController
{
	private const ADDRESS_FIELD = 'address';
	private const ADDRESS_VALUE_FIELD = 'value';
	private const OFFICE_MANAGER_FIELD = 'officeManager';
	private const NO_OFFICE_MANAGER_ID = 0;
	private const TARGET_OFFICE_FIELD = 'targetOfficeId';
	private const GRANTED_ENTITY_NAME = 'office';

	protected ?string $dtoClass = OfficeItemDto::class;

	private ?OfficeProvider $officeProvider = null;
	private ?OfficeRestMapper $officeRestMapper = null;

	public function configureActions(): array
	{
		return [
			'add' => [
				'+prefilters' => [
					new OfficeCreateAccess(),
				],
			],
		];
	}

	#[Hidden]
	public function listAction(OfficeListRequest $request): ListResponse
	{
		$pagination = $request->pagination ?? PaginationStructure::create([]);
		$offices = $this->getOfficeProvider()->getPage(
			$this->getCurrentUserId(),
			$pagination->getLimit(),
			$pagination->getOffset(),
			(string)$request->search,
		);

		$items = new DtoCollection(OfficeItemDto::class);
		foreach ($offices as $office)
		{
			$items->add($this->narrow($this->getOfficeRestMapper()->toItemDto($office), $request->select));
		}

		return new ListResponse($items);
	}

	/**
	 * @throws RestNotFoundException
	 */
	#[Hidden]
	public function getAction(GetRequest $request): GetResponse
	{
		return new GetResponse($this->narrow($this->getItem((int)$request->id), $request->select));
	}

	/**
	 * @throws RestException
	 */
	#[Hidden]
	#[Idempotent]
	public function addAction(AddOfficeRequest $request): AddResponse
	{
		$this->assertFieldsGranted($request);

		$officeDto = $this->getOfficeRestMapper()->toCommandDto($request->fields);

		$result = $this->createAddCommand($this->getCurrentUserId())->execute(
			$officeDto,
			[],
			$request->confirmGeoOverlap,
			null,
			$this->isAddressGiven($request->fields),
		);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_CREATE,
		);

		return new AddResponse((int)($result->getData()['id'] ?? 0));
	}

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function updateAction(UpdateOfficeRequest $request): UpdateResponse
	{
		$userId = $this->getCurrentUserId();
		$office = $this->getOfficeProvider()->getSummaryById($request->id, $userId);
		if ($office === null)
		{
			throw new RestNotFoundException($request->id);
		}

		if (!$this->getOfficeProvider()->canUpdateOffice($userId, $request->id))
		{
			throw new RestAccessDeniedException(OfficeResultErrorMap::REASON_UPDATE);
		}

		$this->assertFieldsGranted($request);

		$mapper = $this->getOfficeRestMapper();
		$officeDto = $mapper->toCommandDto(array_replace($mapper->toEditableFields($office), $request->fields));
		$officeDto->id = $request->id;
		$isOfficeManagerGiven = array_key_exists(self::OFFICE_MANAGER_FIELD, $request->fields);
		if ($isOfficeManagerGiven && $request->fields[self::OFFICE_MANAGER_FIELD] === null)
		{
			$officeDto->officeManagerId = self::NO_OFFICE_MANAGER_ID;
		}

		$result = $this->createUpdateCommand($userId)->execute(
			$officeDto,
			$office->version,
			bin2hex(random_bytes(16)),
			[],
			[],
			$request->confirmGeoOverlap,
			null,
			$this->isAddressGiven($request->fields),
			$isOfficeManagerGiven,
		);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_UPDATE,
		);

		return new UpdateResponse(true);
	}

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function deleteAction(DeleteOfficeRequest $request): DeleteResponse
	{
		$userId = $this->getCurrentUserId();
		if ($this->getOfficeProvider()->getSummaryById($request->id, $userId) === null)
		{
			throw new RestNotFoundException($request->id);
		}

		if (!$this->getOfficeProvider()->canDeleteOffice($userId, $request->id))
		{
			throw new RestAccessDeniedException(OfficeResultErrorMap::REASON_DELETE);
		}

		if ($request->targetOfficeId === $request->id)
		{
			throw new RequestValidationException([
				new Error(
					(string)Loc::getMessage('STAFFTRACK_REST_OFFICE_DELETE_TARGET_IS_SAME'),
					self::TARGET_OFFICE_FIELD,
				),
			]);
		}

		$result = $this->createDeleteCommand($userId)->execute(
			OfficeDto::createFromArray(['id' => $request->id, 'targetOfficeId' => $request->targetOfficeId ?? 0]),
		);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_DELETE,
		);

		return new DeleteResponse(true);
	}

	/**
	 * @throws UnknownDtoPropertyException
	 */
	private function assertFieldsGranted(AddOfficeRequest|UpdateOfficeRequest $request): void
	{
		$scope = $request->getOptions()['scope'] ?? null;
		$grantedFields = $scope instanceof Scope ? $scope->fields : [];
		if ($grantedFields === [])
		{
			return;
		}

		foreach (array_keys($request->fields) as $name)
		{
			if (!in_array((string)$name, $grantedFields, true))
			{
				throw new UnknownDtoPropertyException(self::GRANTED_ENTITY_NAME, (string)$name);
			}
		}
	}

	private function narrow(OfficeItemDto $item, ?SelectStructure $select): OfficeItemDto
	{
		if ($select === null || $select->isEmpty())
		{
			return $item;
		}

		$selected = [];
		foreach ($select->getList() as $field)
		{
			$selected[explode('.', (string)$field, 2)[0]] = true;
		}

		foreach ((new \ReflectionObject($item))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property)
		{
			$name = $property->getName();
			if (!$property->isStatic() && !isset($selected[$name]))
			{
				unset($item->{$name});
			}
		}

		return $item;
	}

	protected function getOfficeProvider(): OfficeProvider
	{
		return $this->officeProvider ??= new OfficeProvider();
	}

	protected function createAddCommand(int $userId): Add
	{
		return new Add($userId);
	}

	protected function createUpdateCommand(int $userId): Update
	{
		return new Update($userId);
	}

	protected function createDeleteCommand(int $userId): Delete
	{
		return new Delete($userId);
	}

	/**
	 * @throws RestNotFoundException
	 */
	private function getItem(int $officeId): OfficeItemDto
	{
		$office = $this->getOfficeProvider()->getSummaryById($officeId, $this->getCurrentUserId());
		if ($office === null)
		{
			throw new RestNotFoundException($officeId);
		}

		return $this->getOfficeRestMapper()->toItemDto($office);
	}

	private function isAddressGiven(array $fields): bool
	{
		$address = $fields[self::ADDRESS_FIELD][self::ADDRESS_VALUE_FIELD] ?? null;

		return is_string($address) && trim($address) !== '';
	}

	private function getOfficeRestMapper(): OfficeRestMapper
	{
		return $this->officeRestMapper ??= new OfficeRestMapper();
	}
}
