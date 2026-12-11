<?php

namespace Bitrix\UI\Fonts;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Page\AssetLocation;
use Bitrix\Main\Page\AssetMode;
use Bitrix\Main\UI\Extension;
use Bitrix\UI\Config\Feature\NotoColorEmojiFlag;

final class NotoColorEmoji
{
	private const EXTENSION_NAME = 'ui.fonts.noto-color-emoji';

	public static function installBootstrap(): bool
	{
		if (!Feature::isEnabled(NotoColorEmojiFlag::class))
		{
			return false;
		}

		$cssUrl = self::stylesheetUrl();
		if ($cssUrl === null)
		{
			return false;
		}

		$cssLiteral = json_encode(
			$cssUrl,
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
		);
		if (!is_string($cssLiteral))
		{
			return false;
		}

		Extension::load('main.core');
		Asset::getInstance()->addString(
			'<script>(function() {'
				. 'var ua = navigator.userAgent;'
				. 'if (/Windows Phone|Android/i.test(ua)'
				. ' || !(/Windows NT|Win64|Win32|Win x64|Linux/i.test(ua))'
				. ' || document.documentElement.hasAttribute("data-ui-noto-color-emoji-loading")'
				. ' || !window.BX || typeof BX.loadCSS !== "function") { return; }'
				. 'document.documentElement.setAttribute("data-ui-noto-color-emoji-loading", "");'
				. 'BX.loadCSS(' . $cssLiteral . ');'
				. '})();</script>',
			false,
			AssetLocation::AFTER_JS_KERNEL,
			AssetMode::ALL,
		);

		return true;
	}

	private static function stylesheetUrl(): ?string
	{
		$config = Extension::getConfig(self::EXTENSION_NAME);
		$cssPath = is_array($config) ? ($config['css'] ?? null) : null;
		if (!is_string($cssPath) || $cssPath === '')
		{
			return null;
		}

		$cssUrl = Asset::getInstance()->getFullAssetPath($cssPath);

		return is_string($cssUrl) && $cssUrl !== '' ? $cssUrl : null;
	}
}
