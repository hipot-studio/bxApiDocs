<?php

namespace Bitrix\Crm\Field;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class Photo extends SystemFile
{
	/** @var \WeakMap<Item, object>|null */
	private static ?\WeakMap $saveAdmissions = null;

	/** @internal Runs only the specialized operation's immediate clear/save. */
	public static function withManagedSave(Item $item, callable $save): Result
	{
		return self::withSaveAdmission($item, 0, $save);
	}

	/** @internal The service has already proved and created this exact owner attachment. */
	public static function saveBoundPhoto(Item $item, int $attachedObjectId): Result
	{
		if ($attachedObjectId <= 0 || (int)$item->get('PHOTO') !== $attachedObjectId)
		{
			return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}

		return self::withSaveAdmission($item, $attachedObjectId, fn(): Result => $item->save(false));
	}

	private static function withSaveAdmission(Item $item, int $expected, callable $save): Result
	{
		self::$saveAdmissions ??= new \WeakMap();
		$admission = (object)['expected' => $expected];
		self::$saveAdmissions[$item] = $admission;
		try
		{
			return $save();
		}
		finally
		{
			if ((self::$saveAdmissions[$item] ?? null) === $admission)
			{
				unset(self::$saveAdmissions[$item]);
			}
		}
	}

	/** @internal Independent of the operation's field-processing settings. */
	public static function checkItemSave(Item $item): Result
	{
		$admission = self::$saveAdmissions[$item] ?? null;
		if ($admission !== null)
		{
			unset(self::$saveAdmissions[$item]);
		}
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($item->getEntityTypeId())
			|| !$item->hasField('PHOTO') || !$item->isChanged('PHOTO'))
		{
			return new Result();
		}
		$value = $item->get('PHOTO');
		$actual = $item->isNew() ? 0 : (int)$item->remindActual('PHOTO');
		if (($value === null || is_scalar($value)) && (int)$value === $actual)
		{
			return new Result();
		}
		if ($admission !== null && ($value === null || is_scalar($value))
			&& (int)$value === $admission->expected)
		{
			return new Result();
		}

		return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
	}

	/**
	 * Whether Disk owns the lifecycle of this server-configured dynamic person photo.
	 *
	 * @return bool
	 */
	public function isDiskManaged(): bool
	{
		return $this->getName() === 'PHOTO' && ($this->settings['DYNAMIC_PERSON_PHOTO'] ?? false) === true;
	}

	protected function canBindFile(Item $item, int $fileId): bool
	{
		return $this->isDiskManaged()
			? (new PersonPhotoService())->managedFieldPhoto($item, $fileId)->isSuccess()
			: parent::canBindFile($item, $fileId);
	}

	protected function checkBoundFile(int $fileId): Result
	{
		return $this->isDiskManaged()
			? new Result()
			: $this->fileUploader->checkFileById($this, $fileId);
	}
}
