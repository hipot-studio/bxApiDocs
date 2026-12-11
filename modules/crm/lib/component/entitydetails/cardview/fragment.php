<?php

namespace Bitrix\Crm\Component\EntityDetails\CardView;

use Bitrix\Main\Engine\Response\ContentArea;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Page\AssetMode;
use Bitrix\Main\Security\Random;

final class Fragment
{
	public const PARAM_ID = 'VIEW_SYNC_FRAGMENT_ID';

	public static function render(string $component, array $params): array
	{
		return self::renderAll([$component => [$component, $params]])[$component];
	}

	/**
	 * The page collects assets once per request, so the assets of all fragments go with the first one.
	 *
	 * @param array<string, array{0: string, 1: array}> $components key => [component, params]
	 * @return array<string, array> key => fragment
	 */
	public static function renderAll(array $components): array
	{
		if (empty($components))
		{
			return [];
		}

		$asset = Asset::getInstance();
		$target = 'CRM_VIEW_SYNC_' . mb_strtoupper(Random::getString(16));
		$asset->startTarget($target);

		$fragments = [];
		try
		{
			foreach ($components as $key => [$component, $params])
			{
				$id = 'crm_view_sync_' . mb_strtolower(Random::getString(16));
				$area = new ContentArea\Component($component, '', array_merge($params, [self::PARAM_ID => $id]));

				$fragments[$key] = [
					'id' => $id,
					'html' => $area->getHtml(),
					'assets' => ['js' => [], 'css' => [], 'string' => []],
				];
			}
		}
		finally
		{
			$asset->stopTarget($target);
		}

		$fragments[array_key_first($fragments)]['assets'] = self::collectAssets($target);

		return $fragments;
	}

	private static function collectAssets(string $target): array
	{
		$asset = Asset::getInstance();
		$asset->getCss();
		$asset->getJs();
		$asset->getStrings();

		$info = $asset->getAssetInfo($target, AssetMode::ALL);
		$strings = $info['STRINGS'];
		$strings[] = $asset->showFilesList();

		return [
			'js' => array_values(array_unique($info['JS'])),
			'css' => array_values(array_unique($info['CSS'])),
			'string' => array_values(array_unique(array_filter($strings))),
		];
	}
}
