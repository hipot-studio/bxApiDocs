<?php

namespace Bitrix\Crm\Integrity\CriterionRegistrar\Decorator;

use Bitrix\Crm\CommunicationType;
use Bitrix\Crm\Integrity\CriterionRegistrar;
use Bitrix\Crm\Integrity\DuplicateCommunicationCriterion;
use Bitrix\Crm\Integrity\DuplicateCommunicationMatchCodeTable;
use Bitrix\Crm\Item;
use Bitrix\Main\Result;

final class DynamicCommunicationCriterion extends CriterionRegistrar\Decorator
{
	private const COMMUNICATION_TYPES = [
		CommunicationType::PHONE_NAME,
		CommunicationType::EMAIL_NAME,
	];

	protected function wrapRegister(CriterionRegistrar\Data $data): Result
	{
		$fields = $data->getCurrentFields();

		$multifields = $fields[Item::FIELD_NAME_FM] ?? null;

		if (is_array($multifields))
		{
			$codes = $this->prepareCodes($multifields);
			if (!empty($codes))
			{
				DuplicateCommunicationMatchCodeTable::bulkReplaceValues(
					$data->getEntityTypeId(),
					$data->getEntityId(),
					$codes,
				);
			}
		}

		return new Result();
	}

	protected function wrapUpdate(CriterionRegistrar\Data $data): Result
	{
		$fields = $data->getCurrentFields();

		$multifields = $fields[Item::FIELD_NAME_FM] ?? null;

		if (is_array($multifields))
		{
			// FM of the current fields may be incomplete, the saved values are the source
			$multifields = DuplicateCommunicationCriterion::prepareEntityMultifieldValues(
				$data->getEntityTypeId(),
				$data->getEntityId(),
			);

			DuplicateCommunicationMatchCodeTable::bulkReplaceValues(
				$data->getEntityTypeId(),
				$data->getEntityId(),
				$this->prepareCodes($multifields),
			);
		}

		return new Result();
	}

	protected function wrapUnregister(CriterionRegistrar\Data $data): Result
	{
		DuplicateCommunicationCriterion::unregister(
			$data->getEntityTypeId(),
			$data->getEntityId(),
		);

		return new Result();
	}

	private function prepareCodes(array $multifields): array
	{
		$bulkData = array_intersect_key(
			DuplicateCommunicationCriterion::prepareBulkData($multifields),
			array_flip(self::COMMUNICATION_TYPES),
		);

		$codes = [];
		foreach ($bulkData as $type => $values)
		{
			$typeCodes = DuplicateCommunicationCriterion::prepareCodes($type, $values);
			if (!empty($typeCodes))
			{
				$codes[$type] = $typeCodes;
			}
		}

		return $codes;
	}
}
