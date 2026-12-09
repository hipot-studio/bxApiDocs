<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Infrastructure\Rest\Dto\StoreDto;
use Bitrix\Catalog\Infrastructure\Rest\Repository\CatalogOrmRepository;
use Bitrix\Catalog\Infrastructure\Rest\Support\ApplicationErrors;
use Bitrix\Catalog\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Catalog\Infrastructure\Rest\Support\FilterStructureSupport;
use Bitrix\Catalog\StoreTable;
use Bitrix\Catalog\UI\FileUploader\StoreController;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Objectify\Collection;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\Validation\InvalidFileException;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Realisation\Dto\FileDto;
use Bitrix\Rest\V3\Realisation\FileDtoProcessor;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\UI\FileUploader\PendingFileCollection;
use CCatalogStore;
use CFile;

/**
 * Writes go through the legacy domain facade (field checks, image handling, events, balance
 * recalculation), so errors arrive as a global application exception instead of a structured Result.
 */
final readonly class StoreService
{
	use ApplicationErrors;

	private const IMAGE_ID_COLUMN = 'IMAGE_ID';

	private const GPS_COLUMNS = ['GPS_N', 'GPS_S'];

	/** Column name the write-only StoreDto::$image property converts to; has no storage of its own. */
	private const IMAGE_COLUMN = 'IMAGE';

	/** Domain columns holding a character flag, mapped to the DTO property they come from. */
	private const FLAG_COLUMNS = [
		'ACTIVE' => 'active',
		'ISSUING_CENTER' => 'issuingCenter',
	];

	private CatalogOrmRepository $repository;

	public function __construct(
		private AccessSupport $accessSupport,
	)
	{
		$this->repository = new CatalogOrmRepository(StoreDto::class);
	}

	public function get(int $id, ?SelectStructure $select = null): Result
	{
		$access = $this->accessSupport->ensureEntityRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$visible = $this->repository->getCollectionWithExtraFilters(
			$this->buildOrmSelect($select),
			(new FilterStructure())->where('id', $id),
			null,
			PaginationStructure::create(['limit' => 1]),
			$this->accessSupport->buildStoreListAccessFilters(),
		);

		foreach ($visible as $entity)
		{
			// The list filter cannot express the creator rule on its own, so the instance
			// check runs on top of it.
			if (!$this->accessSupport->canReadStore($id))
			{
				return ServiceResult::accessDenied();
			}

			return ServiceResult::success(['item' => $this->mapEntity($entity, $select)]);
		}

		if ($this->findRawEntity($id) === null)
		{
			return ServiceResult::notFound($id);
		}

		return ServiceResult::accessDenied();
	}

	public function list(
		?SelectStructure $select,
		?FilterStructure $filter,
		?OrderStructure $order,
		?PaginationStructure $pagination,
	): Result
	{
		$access = $this->accessSupport->ensureEntityRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$unsupportedFilter = FilterStructureSupport::findUnsupportedSemantics($filter);
		if ($unsupportedFilter !== null)
		{
			return ServiceResult::validation($unsupportedFilter);
		}

		$collection = $this->repository->getCollectionWithExtraFilters(
			$this->buildOrmSelect($select),
			$filter,
			$order,
			$pagination,
			$this->accessSupport->buildStoreListAccessFilters(),
		);

		return ServiceResult::success(['items' => $this->mapCollection($collection, $select)]);
	}

	public function add(StoreDto $dto): Result
	{
		if (!$this->accessSupport->canAddStore())
		{
			return ServiceResult::accessDenied();
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);

		$checkResult = $this->checkFields($fields);
		if (!$checkResult->isSuccess())
		{
			return ServiceResult::validation($checkResult->getErrors());
		}

		[$fields, $pendingImage, $imageProcessor] = $this->resolveImage($fields);

		$id = 0;
		try
		{
			$this->resetApplicationException();
			$id = (int)CCatalogStore::Add($this->toDomainFields($fields));
		}
		finally
		{
			$this->settleImage($pendingImage, $id > 0);
			// Released only now: a released processor makes its upload persistent.
			unset($imageProcessor);
		}

		if ($id <= 0)
		{
			return ServiceResult::validation([
				$this->getLastApplicationError() ?? new Error('Error adding store'),
			]);
		}

		return $this->readWrittenEntity($id);
	}

	public function update(int $id, StoreDto $dto): Result
	{
		if (!$this->accessSupport->hasStoreModifyPermission())
		{
			return ServiceResult::accessDenied();
		}

		// Existence comes next: for a holder of the blanket right a missing store must not be
		// reported as an access denial, so the instance check runs after the probe.
		if ($this->findRawEntity($id) === null)
		{
			return ServiceResult::notFound($id);
		}

		if (!$this->accessSupport->canModifyStore($id))
		{
			return ServiceResult::accessDenied();
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);
		if ($fields === [])
		{
			return ServiceResult::validation(
				new Error('At least one field to update must be provided', 'fields'),
			);
		}

		$checkResult = $this->checkFields($fields);
		if (!$checkResult->isSuccess())
		{
			return ServiceResult::validation($checkResult->getErrors());
		}

		[$fields, $pendingImage, $imageProcessor] = $this->resolveImage($fields);

		$written = false;
		try
		{
			$this->resetApplicationException();
			$written = (bool)CCatalogStore::Update($id, $this->toDomainFields($fields));
		}
		finally
		{
			$this->settleImage($pendingImage, $written);
			// Released only now: a released processor makes its upload persistent.
			unset($imageProcessor);
		}

		if (!$written)
		{
			return ServiceResult::validation([
				$this->getLastApplicationError() ?? new Error('Error updating store'),
			]);
		}

		return $this->readWrittenEntity($id);
	}

	public function delete(int $id): Result
	{
		// Same order as update(): the blanket right first, so ids cannot be enumerated without it.
		if (!$this->accessSupport->hasStoreModifyPermission())
		{
			return ServiceResult::accessDenied();
		}

		if ($this->findRawEntity($id) === null)
		{
			return ServiceResult::notFound($id);
		}

		if (!$this->accessSupport->canModifyStore($id))
		{
			return ServiceResult::accessDenied();
		}

		$this->resetApplicationException();
		if (!CCatalogStore::Delete($id))
		{
			// A store referenced by a movement document is refused by the domain, and its own
			// message is the only description of the refusal.
			return ServiceResult::validation([
				$this->getLastApplicationError() ?? new Error('Error deleting store'),
			]);
		}

		return ServiceResult::success(['result' => true]);
	}

	/**
	 * Reads back a store the caller has just written. The read gate and the list access filter of
	 * {@see get()} are skipped on purpose: the right to modify this very store is already proven,
	 * and on creation the caller is its author as well, so a denial here would only hide a change
	 * that has already happened.
	 */
	private function readWrittenEntity(int $id): Result
	{
		$entity = $this->repository->getEntityById($id, $this->buildOrmSelect(null));
		if ($entity === null)
		{
			return ServiceResult::notFound($id);
		}

		return ServiceResult::success(['item' => $this->mapEntity($entity, null)]);
	}

	/**
	 * Both flags are booleans in the contract, and an explicit null is neither: the domain reads it
	 * as "on" while adding and drops it while updating, either way answering success to a request it
	 * did not carry out. The remaining writable fields need no check here, because the domain
	 * answers an empty address with an error of its own.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function checkFields(array $fields): Result
	{
		$result = new Result();

		foreach (self::FLAG_COLUMNS as $column => $property)
		{
			if (array_key_exists($column, $fields) && $fields[$column] === null)
			{
				$result->addError(new Error('The field ' . $property . ' must be true or false', $property));
			}
		}

		return $result;
	}

	/**
	 * The image is written by content, not by id: the file is uploaded here and only its id reaches
	 * the domain. A field that was not sent leaves the stored image alone, an explicit null clears it.
	 * An upload stays temporary until the outcome of the write is known, so the pending file and the
	 * processor that uploaded it are returned next to the fields; clearing uploads nothing and returns
	 * neither.
	 *
	 * @param array<string, mixed> $fields
	 * @return array{array<string, mixed>, ?PendingFileCollection, ?FileDtoProcessor}
	 */
	private function resolveImage(array $fields): array
	{
		if (!array_key_exists(self::IMAGE_COLUMN, $fields))
		{
			return [$fields, null, null];
		}

		$image = $fields[self::IMAGE_COLUMN];
		unset($fields[self::IMAGE_COLUMN]);

		if (!$image instanceof FileDto)
		{
			$fields[self::IMAGE_ID_COLUMN] = null;

			return [$fields, null, null];
		}

		[$pendingImage, $processor] = $this->uploadImage($image);
		$fields[self::IMAGE_ID_COLUMN] = $pendingImage->getFileIds()[0];

		return [$fields, $pendingImage, $processor];
	}

	/**
	 * The uploader controller decides who may upload and which file types are accepted. The uploaded
	 * file is temporary and a cleanup agent deletes it within a day, so the pending file behind the
	 * upload token is resolved here and only a caller that knows the outcome of the write may commit
	 * or drop it. The returned collection holds exactly the reserved file.
	 *
	 * The processor makes its uploads persistent once released, so it is returned too: the caller
	 * keeps it until the pending file is settled, and the processor then finds nothing left to commit.
	 *
	 * @return array{PendingFileCollection, FileDtoProcessor}
	 */
	private function uploadImage(FileDto $image): array
	{
		$processor = new FileDtoProcessor(new StoreController());
		$processor->processDto($image);

		// The processor leaves the file id unset when it has nothing to upload, and a write that
		// silently keeps the previous image answers success to a request it did not carry out.
		$fileId = (int)($image->id ?? 0);
		if (!isset($image->upload) || $fileId <= 0)
		{
			throw new InvalidFileException([new Error('The image could not be uploaded')]);
		}

		$token = $image->upload->getResult()?->getToken();
		$pendingFile = $token === null
			? null
			: $processor->uploader->getPendingFiles([$token])->getByFileId($fileId)
		;
		if ($pendingFile === null)
		{
			// Nothing can keep the file, and a store pointing at a file the cleanup agent will take
			// away is worse than a refused write.
			throw new InvalidFileException([new Error('The uploaded image could not be reserved')]);
		}

		$pendingImage = new PendingFileCollection();
		$pendingImage->add($pendingFile);

		return [$pendingImage, $processor];
	}

	/**
	 * A write that took the image commits it; any other outcome drops it, so no file outlives a store
	 * that does not reference it. A write that threw is checked by the stored reference: the domain fires
	 * its events and recalculates balances after the row is written and does not roll the row back.
	 */
	private function settleImage(?PendingFileCollection $pendingImage, bool $written): void
	{
		if ($pendingImage === null)
		{
			return;
		}

		if ($written || $this->isImageReferenced($pendingImage->getFileIds()[0]))
		{
			$pendingImage->makePersistent();
		}
		else
		{
			$pendingImage->remove();
		}
	}

	private function isImageReferenced(int $fileId): bool
	{
		return StoreTable::getCount(['=IMAGE_ID' => $fileId]) > 0;
	}

	/**
	 * The domain stores the flags as character values: on add anything but a literal 'N' becomes 'Y',
	 * on update anything but 'Y' or 'N' is dropped and the previous value survives.
	 * A boolean would therefore be misread, so it is converted here; an unset field stays unset.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function toDomainFields(array $fields): array
	{
		foreach (array_keys(self::FLAG_COLUMNS) as $column)
		{
			if (array_key_exists($column, $fields))
			{
				$fields[$column] = $fields[$column] ? 'Y' : 'N';
			}
		}

		return $fields;
	}

	/**
	 * The domain never clears the global application exception before throwing its own, while
	 * {@see ApplicationErrors} clears it only when a failing call reads it. A message left behind
	 * by earlier code would therefore be reported as the error of this call.
	 */
	private function resetApplicationException(): void
	{
		global $APPLICATION;

		$APPLICATION->ResetException();
	}

	/**
	 * Existence probe for the 404 / 403 split: runs without ACL filters and selects the id alone.
	 */
	private function findRawEntity(int $id): ?EntityObject
	{
		return $this->repository->getEntityById($id, $this->createSelect(['id']));
	}

	/**
	 * imageUrl has no storage column, so it never reaches the ORM select; imageId is added
	 * whenever the link is requested, because the link is built from it.
	 */
	private function buildOrmSelect(?SelectStructure $select): SelectStructure
	{
		$requestedFields = $select?->getList() ?? SelectStructure::getScalarFieldNames(StoreDto::class);

		$ormFields = array_values(array_filter(
			$requestedFields,
			static fn(string $field): bool => $field !== StoreDto::IMAGE_URL_PROPERTY,
		));

		if (
			in_array(StoreDto::IMAGE_URL_PROPERTY, $requestedFields, true)
			&& !in_array(StoreDto::IMAGE_ID_PROPERTY, $ormFields, true)
		)
		{
			$ormFields[] = StoreDto::IMAGE_ID_PROPERTY;
		}

		return $this->createSelect($ormFields);
	}

	/**
	 * @param list<string> $fields
	 */
	private function createSelect(array $fields): SelectStructure
	{
		// SelectStructure reads DTO metadata from a registry that only the request pipeline fills.
		if (SelectStructure::getDto(StoreDto::class) === null)
		{
			SelectStructure::addDto(StoreDto::create());
		}

		return SelectStructure::create($fields, StoreDto::class, new ListRequest(StoreDto::class));
	}

	private function mapEntity(EntityObject $entity, ?SelectStructure $select): StoreDto
	{
		$this->normalizeEntity($entity);

		/** @var StoreDto $dto */
		$dto = $this->repository->mapEntity($entity);
		[$urlRequested, $imageIdRequested] = $this->resolveImageSelectFlags($select);
		$this->fillImageUrl($dto, $urlRequested, $imageIdRequested);

		return $dto;
	}

	private function mapCollection(Collection $collection, ?SelectStructure $select): DtoCollection
	{
		foreach ($collection as $entity)
		{
			$this->normalizeEntity($entity);
		}

		$dtoCollection = $this->repository->mapCollection($collection);
		[$urlRequested, $imageIdRequested] = $this->resolveImageSelectFlags($select);
		/** @var StoreDto $dto */
		foreach ($dtoCollection as $dto)
		{
			$this->fillImageUrl($dto, $urlRequested, $imageIdRequested);
		}

		return $dtoCollection;
	}

	/**
	 * The select is the same for every row, so both answers are taken once per request.
	 *
	 * @return array{bool, bool} whether the link is requested and whether imageId belongs in the answer
	 */
	private function resolveImageSelectFlags(?SelectStructure $select): array
	{
		$requestedFields = $select?->getList();
		if ($requestedFields === null)
		{
			return [true, true];
		}

		return [
			in_array(StoreDto::IMAGE_URL_PROPERTY, $requestedFields, true),
			in_array(StoreDto::IMAGE_ID_PROPERTY, $requestedFields, true),
		];
	}

	/**
	 * Every entity passes here before the generic ORM mapper assigns its values to the typed DTO
	 * properties. The changes stay in memory and are never saved.
	 */
	private function normalizeEntity(EntityObject $entity): void
	{
		$this->normalizeImageId($entity);
		$this->normalizeCoordinates($entity);
	}

	/**
	 * IMAGE_ID is a non-nullable string column, so a store without an image comes back as an empty
	 * string, which the generic ORM mapper cannot assign to the int-typed DTO property. Empty means
	 * "no image", so the value is normalized to 0 before mapping, to match the empty imageUrl.
	 */
	private function normalizeImageId(EntityObject $entity): void
	{
		if (!$entity->has(self::IMAGE_ID_COLUMN))
		{
			return;
		}

		if ((string)$entity->get(self::IMAGE_ID_COLUMN) === '')
		{
			$entity->set(self::IMAGE_ID_COLUMN, 0);
		}
	}

	/**
	 * The coordinates are free text in storage: the store card saves an empty field as an empty string
	 * and takes any other text unchecked, and neither fits the float-typed DTO property. A value that is
	 * not a number carries no coordinate, so it is reported as null. The ORM field is not nullable and
	 * set() would cast null back to an empty string, so the loaded value itself is replaced.
	 */
	private function normalizeCoordinates(EntityObject $entity): void
	{
		foreach (self::GPS_COLUMNS as $column)
		{
			if ($entity->has($column) && !is_numeric($entity->get($column)))
			{
				$entity->sysSetActual($column, null);
			}
		}
	}

	private function fillImageUrl(StoreDto $dto, bool $urlRequested, bool $imageIdRequested): void
	{
		if (!$urlRequested)
		{
			return;
		}

		$imageId = $dto->imageId ?? 0;
		$dto->imageUrl = $imageId > 0 ? (string)CFile::GetPath($imageId) : '';

		if (!$imageIdRequested)
		{
			// imageId was pulled only to build the link, so it does not belong in the response.
			unset($dto->imageId);
		}
	}
}
