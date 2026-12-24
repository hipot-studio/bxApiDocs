<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Service\AnnualSummary\PreparedTexts;

use Bitrix\Intranet\Internal\Integration\Ui\CopilotService;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;

abstract class AbstractMetricTexts implements MetricTextsInterface
{
	protected const PREFIX = '';
	protected const WITH_MONTH = false;
	protected const WITH_MONTH_PREPOSITION = false;
	protected const DIVISOR = 1;
	private const VARIANT_COUNT = 100;
	private const TEXT_LANGUAGE = 'ru';
	private const LEVEL_SLUGS = [
		'Старт' => 'start',
		'Хороший' => 'good',
		'Турбо' => 'turbo',
		'Турбо макс' => 'turbo-max',
	];

	public function __construct(private readonly ?string $language = null)
	{
	}

	abstract protected function loadMessages(): void;

	public function getVariantCodes(string $level, bool $withMonth): array
	{
		$slug = self::LEVEL_SLUGS[$level] ?? null;
		if ($slug === null)
		{
			throw new ArgumentException('Unknown annual summary text level.');
		}
		$this->loadMessages();
		$keyPrefix = $this->getKey(strtoupper(str_replace('-', '_', $slug)));
		$codes = [];
		for ($index = 1; $index <= self::VARIANT_COUNT; $index++)
		{
			$number = str_pad((string)$index, 3, '0', STR_PAD_LEFT);
			$title = Loc::getMessage($keyPrefix . '_' . $number . '_TITLE', null, self::TEXT_LANGUAGE);
			if (is_string($title) && trim($title) !== '')
			{
				$codes[] = static::PREFIX . '-' . $slug . '-' . $number;
			}
		}

		return $codes;
	}

	public function render(string $variantCode, int $total, ?int $month, ?int $monthCount): array
	{
		$pattern = '/^(' . preg_quote(static::PREFIX, '/')
			. '-(?:start|good|turbo|turbo-max)-(\d{3}))(?:(-no-month)(?:-(0[1-5]))?)?$/D';
		if (
			!preg_match($pattern, $variantCode, $matches)
			|| (int)$matches[2] < 1
			|| (int)$matches[2] > self::VARIANT_COUNT
			|| $total < 0
			|| (isset($matches[3]) && !static::WITH_MONTH)
		)
		{
			throw new ArgumentException('Unknown annual summary text variant.');
		}
		$replace = ['#COPILOT_NAME#' => CopilotService::getName()];
		$withMonth = static::WITH_MONTH
			&& $month !== null && $month >= 1 && $month <= 12
			&& $monthCount !== null && $monthCount >= 0 && $monthCount <= $total
		;
		if ($withMonth)
		{
			$replace += $this->getMonthReplacements($month);
			$replace['#COUNT#'] = $this->formatNumber($monthCount);
		}
		$this->loadMessages();
		$total = intdiv($total, static::DIVISOR);
		$replace['#TOTAL#'] = $this->formatNumber($total);
		$statistic = Loc::getMessagePlural($this->getKey('STATISTIC'), $total, $replace, self::TEXT_LANGUAGE);
		if ($statistic === null || trim($statistic) === '')
		{
			throw new ArgumentException('Annual summary statistic phrase is unavailable.');
		}
		$variantKey = strtoupper(str_replace('-', '_', $matches[1]));
		$description = $withMonth
			? $this->getMessage('INTRANET_AS_PREPARED_' . $variantKey . '_CAPTION', $replace, false)
			: '';

		return [
			'title' => $this->getMessage('INTRANET_AS_PREPARED_' . $variantKey . '_TITLE', $replace),
			'statistic' => $statistic,
			'description' => $description,
		];
	}

	private function getKey(string $suffix): string
	{
		return 'INTRANET_AS_PREPARED_' . strtoupper(str_replace('-', '_', static::PREFIX)) . '_' . $suffix;
	}

	private function getMessage(string $key, array $replace, bool $required = true): string
	{
		$text = Loc::getMessage($key, $replace, self::TEXT_LANGUAGE);
		if (!$required && ($text === null || trim($text) === ''))
		{
			return '';
		}
		if ($text === null || trim($text) === '' || preg_match('/#[A-Z_]+#/', $text))
		{
			throw new ArgumentException('Annual summary phrase is unavailable.');
		}

		return $text;
	}

	private function formatNumber(int $number): string
	{
		$culture = Context::getCurrent()?->getCulture();

		return $culture === null
			? (string)$number
			: number_format($number, 0, $culture->getNumberDecimalSeparator(), $culture->getNumberThousandsSeparator());
	}

	private function getMonthReplacements(int $month): array
	{
		Loc::loadMessages(__FILE__);
		$replace = ['#MONTH#' => $this->getMessage('INTRANET_AS_PREPARED_MONTH_' . $month, [])];
		if (static::WITH_MONTH_PREPOSITION)
		{
			$replace['#IN_MONTH#'] = $this->getMessage('INTRANET_AS_PREPARED_IN_MONTH_' . $month, []);
		}

		return $replace;
	}
}
