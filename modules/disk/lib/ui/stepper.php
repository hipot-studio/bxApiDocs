<?php

namespace Bitrix\Disk\Ui;

use Bitrix\Disk\Search\Reindex\BaseObjectIndex;
use Bitrix\Disk\Search\Reindex\ExtendedIndex;
use Bitrix\Disk\Volume;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;

final class Stepper
{
	/**
	 * Returns the steppers of disk registered in the stepper queue of main.
	 * @param bool $includeCleaner Whether the cleaner of the current user is among them.
	 * @return string
	 */
	public static function getHtml(bool $includeCleaner = true): string
	{
		$commonSteppers = [];
		if (\Bitrix\Disk\User::isCurrentUserAdmin())
		{
			$commonSteppers[] = BaseObjectIndex::class;
		}
		if ($includeCleaner)
		{
			$cleaner = Volume\Cleaner::class . CurrentUser::get()->getId();
			$commonSteppers[$cleaner] = Loc::getMessage('DISK_STEPPER_CLEAN_TRASHCAN');
		}
		$commonSteppers[ExtendedIndex::class] = Loc::getMessage('DISK_STEPPER_EXTENDED_INDEX');

		$htmlBlocks = [];
		foreach ($commonSteppers as $stepper => $title)
		{
			if (is_integer($stepper))
			{
				$stepper = $title;
				$title = null;
			}

			$htmlBlocks[] = \Bitrix\Main\Update\Stepper::getHtml([
				'disk'  => $stepper,
			], $title);
		}

		return implode('', $htmlBlocks);
	}

	/**
	 * Returns the cleaner of a trash can in the look of a main stepper, not registered in the stepper queue of main:
	 * the trash can updates the block itself.
	 * @param array|null $cleaner State of the cleaner {storageId, active, progress}; without it the block is hidden.
	 * @return string
	 */
	public static function getTrashCanHtml(?array $cleaner): string
	{
		$isActive = ($cleaner['active'] ?? false) === true;
		$progress = $isActive && is_array($cleaner['progress'] ?? null) ? $cleaner['progress'] : null;
		$hasProgress = $progress !== null && (int)$progress['count'] > 0;

		$storageId = (int)($cleaner['storageId'] ?? 0);
		$steps = $hasProgress ? (string)(int)$progress['steps'] : '';
		$count = $hasProgress ? (string)(int)$progress['count'] : '';
		$percent = 0;
		if ($hasProgress)
		{
			$percent = (int)(min((int)$progress['steps'], (int)$progress['count']) * 100 / (int)$progress['count']);
		}

		$title = htmlspecialcharsbx((string)Loc::getMessage('DISK_STEPPER_CLEAN_TRASHCAN'));
		$blockHidden = $isActive ? '' : ' hidden';
		$countersHidden = $hasProgress ? '' : ' hidden';
		$progressAttributes = $hasProgress
			? ' aria-valuemin="0" aria-valuemax="' . $count . '" aria-valuenow="' . $steps . '"'
			: ''
		;

		return <<<HTML
<div class="main-stepper main-stepper-show" data-disk-trash-cleaner data-storage-id="{$storageId}"
	role="status" aria-live="polite" aria-atomic="true"{$blockHidden}>
	<div class="main-stepper-info">{$title}</div>
	<div class="main-stepper-inner">
		<div class="main-stepper-bar" role="progressbar" aria-label="{$title}"{$progressAttributes}>
			<div class="main-stepper-bar-line" data-disk-trash-cleaner-bar style="width:{$percent}%;"></div>
		</div>
		<div class="main-stepper-steps" data-disk-trash-cleaner-counter{$countersHidden}>
			<span data-disk-trash-cleaner-steps>{$steps}</span> / <span data-disk-trash-cleaner-count>{$count}</span>
		</div>
		<div class="main-stepper-error-text" data-disk-trash-cleaner-error></div>
	</div>
</div>
HTML;
	}
}
