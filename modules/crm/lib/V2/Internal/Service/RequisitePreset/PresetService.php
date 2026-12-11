<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\RequisitePreset;

use Bitrix\Crm\EntityPreset;
use Bitrix\Crm\EntityRequisite;
use Bitrix\Main;

final class PresetService
{
	public function __construct(private readonly ?EntityPreset $preset = null)
	{
	}

	public function save(?int $id, array $fields, string $source = 'blank', ?int $sampleId = null,
		?array $currentRow = null, ?array $updateFieldNames = null): Main\Result
	{
		$result = new Main\Result();
		if ($id !== null && ($id < 1 || $id > 2147483647))
		{
			return $this->invalid('ID');
		}
		foreach (['NAME', 'ACTIVE', 'SORT'] as $name)
		{
			if (!array_key_exists($name, $fields))
			{
				return $this->invalid($name);
			}
		}
		if (array_diff(array_keys($fields), ['NAME', 'ACTIVE', 'SORT']) !== [])
		{
			return $this->invalid('FIELDS');
		}
		$name = $fields['NAME'];
		if (!is_string($name))
		{
			return $this->invalid('NAME');
		}
		$name = preg_replace('/^\s+|\s+$/u', '', $name);
		if ($name === null || mb_strlen($name, 'UTF-8') < 1 || mb_strlen($name, 'UTF-8') > 255)
		{
			return $this->invalid('NAME');
		}
		if (!in_array($fields['ACTIVE'], ['Y', 'N'], true))
		{
			return $this->invalid('ACTIVE');
		}
		$sort = $this->parseSort($fields['SORT']);
		if ($sort === null)
		{
			return $this->invalid('SORT');
		}
		$patch = ['NAME' => $name, 'ACTIVE' => $fields['ACTIVE'], 'SORT' => $sort];
		$preset = $this->preset ?? EntityPreset::getSingleInstance();
		if ($id !== null)
		{
			if ($updateFieldNames !== null)
			{
				if ($updateFieldNames === [] || array_diff($updateFieldNames, array_keys($patch)) !== [])
				{
					return $this->invalid('FIELDS');
				}
				$patch = array_intersect_key($patch, array_fill_keys($updateFieldNames, true));
			}
			$row = $currentRow ?? $preset->getById($id);
			if (!is_array($row) || (int)($row['ENTITY_TYPE_ID'] ?? 0) !== EntityPreset::Requisite
				|| ($currentRow !== null && (int)($row['ID'] ?? 0) !== $id))
			{
				return $result->addError(new Main\Error('', 'PRESET_NOT_FOUND'));
			}
			$operation = $preset->update($id, $patch);
		}
		else
		{
			if ($sampleId !== null && $sampleId < 0)
			{
				return $this->invalid('SAMPLE_ID');
			}
			$patch['ENTITY_TYPE_ID'] = EntityPreset::Requisite;
			$patch['COUNTRY_ID'] = EntityPreset::getCurrentCountryId();
			if ($source === 'blank')
			{
				if ($sampleId !== null && $sampleId !== 0)
				{
					return $this->invalid('SAMPLE_ID');
				}
			}
			elseif ($source === 'sample')
			{
				if ($sampleId === null)
				{
					return $this->invalid('SAMPLE_ID');
				}
				if ($sampleId > 0)
				{
					$sample = null;
					foreach (EntityRequisite::getFixedPresetList() as $item)
					{
						if ((int)$item['ID'] === $sampleId)
						{
							$sample = $item;
							break;
						}
					}
					if ($sample === null)
					{
						return $this->invalid('SAMPLE_ID');
					}
					$patch['COUNTRY_ID'] = (int)$sample['COUNTRY_ID'];
					$patch['SETTINGS'] = $sample['SETTINGS'];
				}
			}
			else
			{
				return $this->invalid('SOURCE');
			}
			$operation = $preset->add($patch);
		}
		if (!$operation->isSuccess())
		{
			return $result->addError(new Main\Error('', 'PRESET_OPERATION_FAILED'));
		}
		if ($id !== null && method_exists($operation, 'getAffectedRowsCount')
			&& $operation->getAffectedRowsCount() === 0)
		{
			$row = $preset->getById($id);
			if (!is_array($row) || (int)($row['ENTITY_TYPE_ID'] ?? 0) !== EntityPreset::Requisite)
			{
				return $result->addError(new Main\Error('', 'PRESET_NOT_FOUND'));
			}
		}

		return $result->setData(['id' => $id ?? (int)$operation->getId()]);
	}

	public function setDefault(int $id, string $ownerType): Main\Result
	{
		$result = new Main\Result();
		if ($id < 1 || $id > 2147483647)
		{
			return $this->invalid('ID');
		}
		if (!in_array($ownerType, ['company', 'contact'], true))
		{
			return $this->invalid('OWNER_TYPE');
		}
		$preset = $this->preset ?? EntityPreset::getSingleInstance();
		$row = $preset->getById($id);
		if (!is_array($row) || (int)$row['ENTITY_TYPE_ID'] !== EntityPreset::Requisite)
		{
			return $result->addError(new Main\Error('', 'PRESET_NOT_FOUND'));
		}
		$company = (int)EntityRequisite::getDefaultPresetId(\CCrmOwnerType::Company);
		$contact = (int)EntityRequisite::getDefaultPresetId(\CCrmOwnerType::Contact);
		if ($id === $company || $id === $contact)
		{
			return $result->addError(new Main\Error('', 'DEFAULT_CONFLICT'));
		}
		EntityRequisite::setDefaultPresetId(
			$ownerType === 'company' ? \CCrmOwnerType::Company : \CCrmOwnerType::Contact,
			$id,
		);

		return $result->setData([
			'companyPresetId' => $ownerType === 'company' ? $id : $company,
			'contactPresetId' => $ownerType === 'contact' ? $id : $contact,
		]);
	}

	public function changeCurrentCountry(int $change): Main\Result
	{
		$result = new Main\Result();
		if ($change !== 0 && $change !== 1)
		{
			return $this->invalid('CHANGE');
		}
		$preset = $this->preset ?? EntityPreset::getSingleInstance();
		if (!$preset->checkNeedChangeCurrentCountry())
		{
			return $result->setData(['changed' => false]);
		}
		if ($change === 1)
		{
			$target = (int)Main\Config\Option::get('crm', '~crm_requisite_current_country_can_change', 0);
			$operation = $preset->changeCurrentCountry($target);
			if (!$operation->isSuccess())
			{
				return $result->addError(new Main\Error('', 'PRESET_OPERATION_FAILED'));
			}
		}
		Main\Config\Option::delete('crm', ['name' => '~crm_requisite_current_country_can_change']);

		return $result->setData(['changed' => $change === 1]);
	}

	private function parseSort(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= -2147483648 && $value <= 2147483647 ? $value : null;
		}
		if (!is_string($value))
		{
			return null;
		}
		$value = preg_replace('/^\s+|\s+$/u', '', $value);
		if ($value === null)
		{
			return null;
		}
		if (preg_match('/^-?[0-9]+$/D', $value) !== 1)
		{
			return null;
		}
		$negative = $value[0] === '-';
		$digits = ltrim($negative ? substr($value, 1) : $value, '0');
		$digits = $digits === '' ? '0' : $digits;
		$maximum = $negative ? '2147483648' : '2147483647';
		if (strlen($digits) > strlen($maximum)
			|| (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0))
		{
			return null;
		}

		return (int)$value;
	}

	private function invalid(string $field): Main\Result
	{
		$customData = in_array($field, ['NAME', 'ACTIVE', 'SORT', 'ID', 'SAMPLE_ID'], true)
			? ['field' => $field]
			: null;

		return (new Main\Result())->addError(new Main\Error('', 'INVALID_ARGUMENT', $customData));
	}
}
