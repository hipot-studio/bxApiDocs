<?php

namespace Bitrix\Crm\Service;

use Bitrix\Main\Error;
use Bitrix\UI\FileUploader;

final class PersonPhotoTemporaryUploaderController extends FileUploader\UploaderController implements
	FileUploader\Contracts\CustomRemove
{
	public function __construct(array $options = [])
	{
		$valid = array_keys($options) === ['uploadToken', 'context']
			&& is_string($options['uploadToken']) && $options['uploadToken'] !== ''
			&& is_array($options['context']) && array_keys($options['context']) === ['cid', 'draftKey']
			&& is_string($options['context']['cid']) && $options['context']['cid'] !== ''
			&& is_string($options['context']['draftKey']);
		parent::__construct($valid ? $options : []);
	}

	public function isAvailable(): bool
	{
		if ($this->options === [])
		{
			return false;
		}
		$authorization = (new PersonPhotoUploadToken())->verify(
			$this->options['uploadToken'], $this->options['context'],
		);

		return $authorization->isSuccess();
	}

	public function getConfiguration(): FileUploader\Configuration
	{
		return new FileUploader\Configuration([
			'acceptOnlyImages' => true,
			'maxFileSize' => 3145728,
			'imageMaxFileSize' => 3145728,
		]);
	}

	public function getCommitOptions(): FileUploader\CommitOptions
	{
		return new FileUploader\CommitOptions(['moduleId' => 'crm', 'savePath' => 'crm']);
	}

	public function canUpload(): bool
	{
		return $this->isAvailable();
	}

	public function canView(): bool
	{
		return false;
	}

	public function verifyFileOwner(FileUploader\FileOwnershipCollection $files): void
	{
		foreach ($files as $file)
		{
			$file->markAsOwn(false);
		}
	}

	public function canRemove(): bool
	{
		return false;
	}

	public function remove(array $ids): FileUploader\RemoveResultCollection
	{
		$results = new FileUploader\RemoveResultCollection();
		foreach ($ids as $id)
		{
			$result = new FileUploader\RemoveResult($id);
			$result->addError(new Error('PHOTO_FILE_NOT_ALLOWED', 'PHOTO_FILE_NOT_ALLOWED'));
			$results->add($result);
		}

		return $results;
	}
}
