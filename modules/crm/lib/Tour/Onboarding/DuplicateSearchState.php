<?php

namespace Bitrix\Crm\Tour\Onboarding;

use Closure;
use CUserOptions;

final class DuplicateSearchState
{
	private const AHA_OPTION_CATEGORY = 'crm.tour';
	private const AHA_OPTION_NAMES = [
		'deal' => 'duplicate-search-onboarding-aha-deal',
		'smartInvoice' => 'duplicate-search-onboarding-aha-smart-invoice',
		'quote' => 'duplicate-search-onboarding-aha-quote',
		'dynamic' => 'duplicate-search-onboarding-aha-dynamic',
	];
	private const TOUR_OPTION_CATEGORY = 'crm';
	private const TOUR_OPTION_NAME = 'duplicate-search-onboarding-tour';

	private Closure $optionReader;

	public function __construct(?Closure $optionReader = null)
	{
		$this->optionReader = $optionReader ?? static function (array $filter): ?array {
			$result = CUserOptions::GetList([], $filter);
			$row = $result->Fetch();

			return is_array($row) ? $row : null;
		};
	}

	/**
	 * @return array{ahaSeen: bool, tourStarted: bool}
	 */
	public function read(int $userId, string $ahaGroupKey): array
	{
		return [
			'ahaSeen' => isset(self::AHA_OPTION_NAMES[$ahaGroupKey]) && $this->hasFlag(
				$userId,
				self::AHA_OPTION_CATEGORY,
				self::AHA_OPTION_NAMES[$ahaGroupKey],
				'closed',
			),
			'tourStarted' => $this->hasFlag(
				$userId,
				self::TOUR_OPTION_CATEGORY,
				self::TOUR_OPTION_NAME,
				'tourStarted',
			),
		];
	}

	private function hasFlag(int $userId, string $category, string $name, string $field): bool
	{
		$row = ($this->optionReader)([
			'USER_ID' => $userId,
			'COMMON' => 'N',
			'CATEGORY' => $category,
			'NAME' => $name,
		]);

		if (!is_array($row) || !is_string($row['VALUE'] ?? null))
		{
			return false;
		}

		$options = @unserialize($row['VALUE'], ['allowed_classes' => false]);

		return is_array($options) && ($options[$field] ?? null) === 'Y';
	}
}
