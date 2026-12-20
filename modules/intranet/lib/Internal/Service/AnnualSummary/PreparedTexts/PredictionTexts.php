<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;

final class PredictionTexts
{
	private const VARIANT_COUNT = 122;

	public function __construct(private readonly ?string $language = null)
	{
	}

	public function getVariantCodes(): array
	{
		return array_map('strval', range(1, self::VARIANT_COUNT));
	}

	public function getText(string $variantCode): string
	{
		if (!preg_match('/^[1-9][0-9]{0,2}$/D', $variantCode) || (int)$variantCode > self::VARIANT_COUNT)
		{
			throw new ArgumentException('Unknown annual summary prediction.');
		}
		Loc::loadMessages(__FILE__);
		$text = Loc::getMessage('INTRANET_AS_PREPARED_PREDICTION_' . $variantCode, null, $this->language);
		if ($text === null || trim($text) === '')
		{
			throw new ArgumentException('Annual summary prediction phrase is unavailable.');
		}

		return $text;
	}
}
