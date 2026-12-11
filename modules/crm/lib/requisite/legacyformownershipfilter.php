<?php

namespace Bitrix\Crm\Requisite;

use Bitrix\Crm\BankDetailTable;
use Bitrix\Crm\RequisiteTable;
use CCrmOwnerType;

/**
 * Keeps in the requisite part of a legacy edit form only what the edited entity owns.
 *
 * The keys of the form are identifiers of requisites and bank details, and the form is signed by nothing
 * but the session, so neither the identifiers nor the owner of a bank detail are trusted. A foreign
 * identifier is dropped without an error so as not to reveal whether it exists.
 */
final class LegacyFormOwnershipFilter
{
	/**
	 * @param int $entityTypeId Owner type of the form.
	 * @param int $entityId Owner of the form; 0 when the entity is being created, so nothing is owned yet.
	 * @param array $requisiteForms The raw "REQUISITE" part of the form: requisite key => form,
	 * the bank details of a requisite are under its "BANK_DETAILS" key.
	 * @return array The same structure without foreign requisites and bank details.
	 */
	public function filter(int $entityTypeId, int $entityId, array $requisiteForms): array
	{
		$ownRequisiteIds = $this->getOwnRequisiteIds(
			$entityTypeId,
			$entityId,
			$this->getPositiveIds(array_keys($requisiteForms))
		);

		$result = [];
		$bankDetailIds = [];
		foreach ($requisiteForms as $requisiteKey => $requisiteForm)
		{
			$requisiteId = $this->toId($requisiteKey);
			if ($requisiteId === null || ($requisiteId > 0 && !isset($ownRequisiteIds[$requisiteId])))
			{
				continue;
			}

			$result[$requisiteKey] = $requisiteForm;
			if ($requisiteId > 0 && is_array($requisiteForm['BANK_DETAILS'] ?? null))
			{
				$bankDetailIds = array_merge($bankDetailIds, array_keys($requisiteForm['BANK_DETAILS']));
			}
		}

		$ownBankDetailParents = $this->getOwnBankDetailParents(
			$this->getPositiveIds($bankDetailIds),
			$ownRequisiteIds
		);

		foreach ($result as $requisiteKey => $requisiteForm)
		{
			if (!is_array($requisiteForm['BANK_DETAILS'] ?? null))
			{
				continue;
			}

			$requisiteId = $this->toId($requisiteKey);
			$bankDetailForms = [];
			foreach ($requisiteForm['BANK_DETAILS'] as $bankDetailKey => $bankDetailForm)
			{
				$bankDetailId = $this->toId($bankDetailKey);
				// Parents in the snapshot are always positive, so a new requisite (id 0) never matches.
				if (
					$bankDetailId === null
					|| (
						$bankDetailId > 0
						&& (
							!isset($ownBankDetailParents[$bankDetailId])
							|| $ownBankDetailParents[$bankDetailId] !== $requisiteId
						)
					)
				)
				{
					continue;
				}

				// The owner of a stored bank detail is its requisite, the form must not move it to another one.
				// A new bank detail keeps them: the form sends them hidden, the check before adding requires them,
				// and the component overwrites them with the requisite when adding.
				if ($bankDetailId > 0 && is_array($bankDetailForm))
				{
					unset($bankDetailForm['ENTITY_TYPE_ID'], $bankDetailForm['ENTITY_ID']);
				}
				$bankDetailForms[$bankDetailKey] = $bankDetailForm;
			}
			$result[$requisiteKey]['BANK_DETAILS'] = $bankDetailForms;
		}

		return $result;
	}

	/**
	 * A positive key is used as an identifier only in its canonical form: the callers compare and cast keys
	 * on their own, and a key like " 12" must not pass the check as 12 and reach the write as something else.
	 *
	 * @return int|null The identifier, 0 for a key of a new item, null for a key that cannot be trusted.
	 */
	private function toId(int|string $key): ?int
	{
		$id = (int)$key;
		if ($id <= 0)
		{
			return 0;
		}

		return (string)$id === (string)$key ? $id : null;
	}

	/**
	 * @return int[]
	 */
	private function getPositiveIds(array $keys): array
	{
		$result = [];
		foreach ($keys as $key)
		{
			$id = $this->toId($key);
			if ($id > 0)
			{
				$result[$id] = $id;
			}
		}

		return array_values($result);
	}

	/**
	 * @param int[] $requisiteIds
	 * @return array<int, true>
	 */
	private function getOwnRequisiteIds(int $entityTypeId, int $entityId, array $requisiteIds): array
	{
		if (empty($requisiteIds) || $entityId <= 0)
		{
			return [];
		}

		$result = [];
		$res = RequisiteTable::getList([
			'select' => ['ID'],
			'filter' => [
				'@ID' => $requisiteIds,
				'=ENTITY_TYPE_ID' => $entityTypeId,
				'=ENTITY_ID' => $entityId,
			],
		]);
		while ($row = $res->fetch())
		{
			$result[(int)$row['ID']] = true;
		}

		return $result;
	}

	/**
	 * @param int[] $bankDetailIds
	 * @param array<int, true> $ownRequisiteIds
	 * @return array<int, int> Bank detail ID => ID of its requisite.
	 */
	private function getOwnBankDetailParents(array $bankDetailIds, array $ownRequisiteIds): array
	{
		if (empty($bankDetailIds) || empty($ownRequisiteIds))
		{
			return [];
		}

		$result = [];
		$res = BankDetailTable::getList([
			'select' => ['ID', 'ENTITY_ID'],
			'filter' => [
				'@ID' => $bankDetailIds,
				'=ENTITY_TYPE_ID' => CCrmOwnerType::Requisite,
				'@ENTITY_ID' => array_keys($ownRequisiteIds),
			],
		]);
		while ($row = $res->fetch())
		{
			$result[(int)$row['ID']] = (int)$row['ENTITY_ID'];
		}

		return $result;
	}
}
