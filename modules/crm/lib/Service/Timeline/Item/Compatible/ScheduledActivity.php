<?php

namespace Bitrix\Crm\Service\Timeline\Item\Compatible;

use Bitrix\Crm\Service\Timeline\Item\CardReader;
use Bitrix\Crm\Timeline\ActivityController;

class ScheduledActivity extends Compatible
{
	protected function initializeData(array $data): array
	{
		$result = ActivityController::prepareScheduleDataModel(
			$data,
			[
				'CURRENT_USER' => $this->context->getUserId(),
				'ENABLE_USER_INFO' => true,
			]
		);
		if (isset($data['COMMUNICATION']) && !isset($result['ASSOCIATED_ENTITY']['COMMUNICATION']))
		{
			$result['ASSOCIATED_ENTITY']['COMMUNICATION'] = $data['COMMUNICATION'];
		}

		// The model reads the client of the activity anew, so the client closed to the viewer is cut here.
		if (is_array($result['ASSOCIATED_ENTITY'] ?? null))
		{
			$result['ASSOCIATED_ENTITY'] = CardReader::withoutClosedValuesOfActivity(
				$this->context,
				(int)($data['ID'] ?? 0),
				$result['ASSOCIATED_ENTITY'],
			);
		}

		return $result;
	}
}
