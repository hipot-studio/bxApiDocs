<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Service\CheckIn\DialogSelectionCodec;
use Bitrix\StaffTrack\Provider\OptionProvider;

final class DialogSelectionProvider
{
	/**
	 * @return list<string>|null
	 */
	public function getLastSelectedDialogIds(int $userId): ?array
	{
		$value = OptionProvider::getInstance()
			->getOption($userId, Option::LAST_SELECTED_DIALOG_ID)
			?->get('VALUE')
		;

		return (new DialogSelectionCodec())->decode($value);
	}
}
