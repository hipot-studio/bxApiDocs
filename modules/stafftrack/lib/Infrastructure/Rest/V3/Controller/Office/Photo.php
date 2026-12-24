<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestNotFoundException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\AbstractOfficeRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficePhotoDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficeResultErrorMap;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\AddOfficePhotoRequest;
use Bitrix\StaffTrack\Item\OfficePhoto;
use Bitrix\StaffTrack\Public\Command\Office\AddPhotoFromFile;
use Bitrix\StaffTrack\Public\Provider\OfficeProvider;

class Photo extends AbstractOfficeRestController
{
	private const FILE_FIELD = 'file';

	protected ?string $dtoClass = OfficePhotoDto::class;

	private ?OfficeProvider $officeProvider = null;

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function addAction(AddOfficePhotoRequest $request): ListResponse
	{
		$userId = $this->getCurrentUserId();
		$officeId = $request->officeId;

		$data = $request->getUploadData();
		if ($data === null)
		{
			$this->refuseUploadWithoutData($userId, $officeId);
		}

		$result = $this->createAddPhotoCommand($userId)->execute($officeId, $request->getUploadName(), $data);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_UPDATE,
			$officeId,
		);

		$items = new DtoCollection(OfficePhotoDto::class);
		/** @var OfficePhoto $photo */
		foreach ($result->getData()['photos'] as $photo)
		{
			$items->add(OfficePhotoDto::fromPhoto($photo));
		}

		return new ListResponse($items);
	}

	protected function getOfficeProvider(): OfficeProvider
	{
		return $this->officeProvider ??= new OfficeProvider();
	}

	protected function createAddPhotoCommand(int $userId): AddPhotoFromFile
	{
		return new AddPhotoFromFile($userId);
	}

	/**
	 * @throws RestException
	 */
	private function refuseUploadWithoutData(int $userId, int $officeId): never
	{
		if (!$this->getOfficeProvider()->exists($officeId))
		{
			throw new RestNotFoundException($officeId);
		}

		if (!$this->getOfficeProvider()->canUpdateOffice($userId, $officeId))
		{
			throw new RestAccessDeniedException(OfficeResultErrorMap::REASON_UPDATE);
		}

		throw new RequestValidationException([
			new Error((string)Loc::getMessage('STAFFTRACK_REST_PHOTO_UPLOAD_DATA_REQUIRED'), self::FILE_FIELD),
		]);
	}
}
