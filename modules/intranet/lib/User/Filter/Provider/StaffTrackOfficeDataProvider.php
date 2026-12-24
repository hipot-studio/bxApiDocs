<?php

namespace Bitrix\Intranet\User\Filter\Provider;

use Bitrix\Intranet\Internal\Integration\StaffTrack\EmployeeOfficeFilter;
use Bitrix\Intranet\User\Filter\IntranetUserSettings;
use Bitrix\Main\Filter\EntityDataProvider;
use Bitrix\Main\Localization\Loc;

class StaffTrackOfficeDataProvider extends EntityDataProvider
{
	public function __construct(
		private readonly IntranetUserSettings $settings,
	)
	{
	}

	public function getSettings(): IntranetUserSettings
	{
		return $this->settings;
	}

	public function prepareFields(): array
	{
		if (!$this->isAvailable())
		{
			return [];
		}

		return [
			EmployeeOfficeFilter::FIELD_ID => $this->createField(
				EmployeeOfficeFilter::FIELD_ID,
				[
					'name' => Loc::getMessage('INTRANET_USER_FILTER_STAFFTRACK_OFFICE') ?? '',
					'type' => 'list',
					'partial' => true,
				],
			),
		];
	}

	public function prepareFieldData($fieldID): ?array
	{
		if ($fieldID !== EmployeeOfficeFilter::FIELD_ID || !$this->isAvailable())
		{
			return null;
		}

		$items = [
			EmployeeOfficeFilter::NO_OFFICE => Loc::getMessage('INTRANET_USER_FILTER_STAFFTRACK_OFFICE_NONE') ?? '',
		];

		foreach (EmployeeOfficeFilter::getOfficeTitles() as $officeId => $title)
		{
			$items[(string)$officeId] = $title;
		}

		return [
			'params' => ['multiple' => 'Y'],
			'items' => $items,
		];
	}

	public function prepareFilterValue(array $rawFilterValue): array
	{
		$filterValue = parent::prepareFilterValue($rawFilterValue);

		if (array_key_exists(EmployeeOfficeFilter::FIELD_ID, $filterValue) && !$this->isAvailable())
		{
			unset($filterValue[EmployeeOfficeFilter::FIELD_ID]);
		}

		return $filterValue;
	}

	private function isAvailable(): bool
	{
		return EmployeeOfficeFilter::isAvailable($this->settings->getCurrentUserId());
	}
}
