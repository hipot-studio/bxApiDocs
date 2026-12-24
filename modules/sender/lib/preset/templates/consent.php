<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2012 Bitrix
 */
namespace Bitrix\Sender\Preset\Templates;

use Bitrix\Fileman\Block\EditorMail;
use Bitrix\Main\IO\File;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserConsent\Agreement;
use Bitrix\Main\UserConsent\Intl;
use Bitrix\UI;

Loc::loadMessages(__FILE__);

/**
 * Class Mail
 * @package Bitrix\Sender\Preset\Templates
 */
class Consent
{
	const LOCAL_DIR = '/modules/sender/preset/consent/';

	private static function getFileContent($fileName)
	{
		$path = Loader::getLocal(self::LOCAL_DIR . bx_basename($fileName) . '.php');
		if ($path && File::isFileExists($path))
		{
			return File::getFileContents($path);
		}

		return '';
	}

	/**
	 * Get template html.
	 *
	 * @param array $replace Replace data.
	 * @return mixed|null
	 */
	public static function replaceTemplateHtml($content, $replace = [])
	{
		$languageId = self::normalizeLanguageId($replace['LANGUAGE_ID'] ?? null);
		$content = str_replace(
			array(
				'%SUBJECT%',
				'%CONSENT_BODY%',
				'%APPROVE%',
				'%REJECT%',
				'%CONSENT_FOOTER%',
				'%FONTS_PROXY_DOMAIN%',
				'#SENDER_CONSENT_APPLY#',
				'#SENDER_CONSENT_REJECT#',
			),
			array(
				Loc::getMessage('SENDER_PRESET_TEMPLATE_CONSENT_SUBJECT', null, $languageId),
				$replace['CONSENT_BODY'],
				Loc::getMessage('SENDER_PRESET_TEMPLATE_CONSENT_APPROVE', null, $languageId),
				Loc::getMessage('SENDER_PRESET_TEMPLATE_CONSENT_REJECT', null, $languageId),
                $replace['CONSENT_FOOTER'],
				UI\Fonts\Proxy::resolveDomain(),
                $replace['APPLY_URL'],
                $replace['REJECT_URL'],
			),
			$content
		);
		$content = Texts::replaceHtml($content);

		// the consent mail never executes PHP: strip it regardless of the current user's rights
		if (Loader::includeModule('fileman'))
		{
			return (string)EditorMail::removePhpFromHtml($content);
		}

		return str_replace(['<?', '?>'], ['&lt;?', '?&gt;'], $content);
	}

	public static function getApproveBtnText($agreement)
	{
		return $agreement && $agreement->getLabelText()
			? $agreement->getLabelText()
			: Loc::getMessage('SENDER_PRESET_TEMPLATE_CONSENT_APPROVE', null, self::getLanguageId($agreement));
	}

	public static function getRejectnBtnText($agreement = null)
	{
		return Loc::getMessage('SENDER_PRESET_TEMPLATE_CONSENT_REJECT', null, self::getLanguageId($agreement));
	}

	/**
	 * Get the agreement language to render consent texts in.
	 *
	 * @param Agreement|null $agreement Agreement.
	 * @return string|null Null means the current language.
	 */
	public static function getLanguageId(?Agreement $agreement): ?string
	{
		if (!$agreement)
		{
			return null;
		}

		$data = $agreement->getData();
		$languageId = self::normalizeLanguageId($data['LANGUAGE_ID'] ?? null);
		if ($languageId && ($data['TYPE'] ?? null) === Agreement::TYPE_STANDARD)
		{
			// a standard text may be written in a base language, e.g. the kz agreement is in ru
			$baseLanguageId = (new Intl($languageId))->getDataValue('BASE_LANGUAGE_ID');
			$languageId = self::normalizeLanguageId($baseLanguageId) ?? $languageId;
		}

		return $languageId;
	}

	private static function normalizeLanguageId($languageId): ?string
	{
		// the id becomes a part of the language file path
		return is_string($languageId) && preg_match('/^[a-z]{2}$/', $languageId) ? $languageId : null;
	}

	/**
	 * Get template html.
	 *
	 * @return string|null
	 */
	public static function getTemplateHtml()
	{
		$fileContent = self::getFileContent('template');

		if (!$fileContent)
		{
			return null;
		}

		return $fileContent;
	}
}