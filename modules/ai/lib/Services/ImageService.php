<?php declare(strict_types=1);

namespace Bitrix\AI\Services;

use Bitrix\AI\Controller\ImageController;
use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Engine\Response\BFile;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\ObjectNotFoundException;

class ImageService
{
	private const MODULE_ID = 'ai';

	protected ImageController $imageController;

	public function getImg(int $id, string $hashId): ?BFile
	{
		try
		{
			$file = BFile::createByFileId($id)->showInline(true);
		}
		catch (ObjectNotFoundException)
		{
			return null;
		}

		$fileData = $file->getFile();
		if (
			($fileData['MODULE_ID'] ?? null) === self::MODULE_ID
			&& isset($fileData['EXTERNAL_ID'])
			&& $fileData['EXTERNAL_ID'] === $hashId
		)
		{
			return $file;
		}

		return null;
	}

	/**
	 * @throws ArgumentNullException
	 * @throws ArgumentOutOfRangeException
	 */
	public function getUrlOnImgFile(int $fileId, string $externalId): string
	{
		return (string)UrlManager::getInstance()
			->createByController(
				$this->getImageController(),
				'getImg', /**@see ImageController::getImgAction() */
				[
					'id' => $fileId,
					'hashId' => $externalId,
				],
				true
			)
		;
	}

	protected function getImageController(): ImageController
	{
		if (!isset($this->imageController))
		{
			$this->imageController = new ImageController();
		}

		return $this->imageController;
	}
}
