<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Component;

use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Json;

class OfficesTariffStub
{
	public const PAGE_OFFICES = 'offices';
	public const PAGE_CHECK_INS = 'checkIns';
	public const OFFER_JS = 'BX.Stafftrack.OfficesTariffStub.showTariffOffer();';

	private const EXTENSION = 'stafftrack.offices-tariff-stub';
	private const HEADER_EXTENSION = 'ui.system.input';
	private const PAGE_BODY_CLASS = 'stafftrack-offices-tariff-stub-page';
	private const HOLDER_CLASS = 'stafftrack-offices-tariff-stub-page__holder';

	/**
	 * @param array{searchContainerId?: ?string, unassignedContainerId?: ?string} $header
	 */
	public static function mount(
		string $containerId,
		string $page = self::PAGE_OFFICES,
		array $header = [],
		bool $isMapPage = true,
	): string
	{
		if ($isMapPage)
		{
			MapPage::apply();
		}
		else
		{
			self::addPageBodyClass();
		}

		Extension::load($header === [] ? [self::EXTENSION] : [self::EXTENSION, self::HEADER_EXTENSION]);

		$htmlId = htmlspecialcharsbx($containerId);
		$jsId = \CUtil::JSEscape($containerId);
		$holderClass = self::HOLDER_CLASS;
		$options = Json::encode([
			'layout' => 'map',
			'page' => $page === self::PAGE_CHECK_INS ? self::PAGE_CHECK_INS : self::PAGE_OFFICES,
			'header' => $header === [] ? null : $header,
		]);

		return <<<HTML
			<div
				id="{$htmlId}"
				class="{$holderClass}"
				data-testid="{$htmlId}"
			></div>
			<script>
				BX.ready(() => {
					BX.Stafftrack.OfficesTariffStub.render(
						document.getElementById('{$jsId}'),
						{$options},
					);
				});
			</script>
			HTML;
	}

	private static function addPageBodyClass(): void
	{
		global $APPLICATION;

		$classes = preg_split(
			'/\s+/',
			(string)$APPLICATION->GetPageProperty('BodyClass', ''),
			-1,
			PREG_SPLIT_NO_EMPTY,
		) ?: [];
		if (in_array(self::PAGE_BODY_CLASS, $classes, true))
		{
			return;
		}

		$classes[] = self::PAGE_BODY_CLASS;
		$APPLICATION->SetPageProperty('BodyClass', implode(' ', $classes));
	}
}
