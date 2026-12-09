<?php

declare(strict_types=1);

namespace Bitrix\Catalog\UI\FileUploader;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\UploadRequest;
use Bitrix\UI\FileUploader\UploaderController;

/**
 * Owner of the store image: uploads land in the catalog module and are limited to images.
 */
class StoreController extends UploaderController
{
	private const MAX_FILE_SIZE = 10 * 1024 * 1024;

	/**
	 * Widens the protected parent constructor and defaults its options, so the controller can be
	 * created directly by code that has no options to pass.
	 */
	public function __construct(array $options = [])
	{
		parent::__construct($options);
	}

	public function isAvailable(): bool
	{
		return AccessController::getCurrent()->check(ActionDictionary::ACTION_CATALOG_READ);
	}

	public function getConfiguration(): Configuration
	{
		$configuration = new Configuration();
		$configuration->acceptOnlyImages();
		// keeps the general limit equal to the image one, so an oversized file is rejected by its declared length before being downloaded
		$configuration->setMaxFileSize(self::MAX_FILE_SIZE);
		$configuration->setImageMaxFileSize(self::MAX_FILE_SIZE);

		return $configuration;
	}

	public function canUpload(?UploadRequest $uploadRequest = null): CanUploadResult|bool
	{
		return AccessController::getCurrent()->check(ActionDictionary::ACTION_STORE_MODIFY);
	}

	public function verifyFileOwner(FileOwnershipCollection $files): void
	{
	}

	public function canView(): bool
	{
		return false;
	}

	public function canRemove(): bool
	{
		return false;
	}
}
