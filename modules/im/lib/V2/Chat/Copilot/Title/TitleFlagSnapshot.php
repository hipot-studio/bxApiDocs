<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot\Title;

use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Param\Params;

final class TitleFlagSnapshot
{
	public static function load(array $chatIds): array
	{
		$chatIds = array_values(array_unique(array_filter(
			$chatIds,
			static fn ($id): bool => is_int($id) && $id > 0,
		)));
		$result = array_fill_keys($chatIds, ['titleIsCustom' => false, 'titleIsDefault' => false]);
		if ($chatIds === [])
		{
			return $result;
		}

		foreach ($chatIds as $chatId)
		{
			$params = Params::getInstance($chatId);
			$result[$chatId] = [
				'titleIsCustom' => (bool)$params->get(Params::COPILOT_TITLE_IS_CUSTOM)?->getValue(),
				'titleIsDefault' => Chat::getInstance($chatId)->getType() === Chat::IM_TYPE_COPILOT
					&& (bool)$params->get(Params::COPILOT_TITLE_IS_DEFAULT)?->getValue(),
			];
		}

		return $result;
	}
}
