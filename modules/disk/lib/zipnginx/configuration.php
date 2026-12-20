<?php

namespace Bitrix\Disk\ZipNginx;


use Bitrix\Disk\Driver;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Web\HttpClient;

final class Configuration
{
	public const MOD_STATUS_OK = 'ok';
	public const MOD_STATUS_NOT_INSTALLED = 'not_installed';
	public const MOD_STATUS_INVALID_CRC = 'invalid_crc';

	/**
	 * Returns true if work with mod_zip is enabled.
	 *
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentNullException
	 */
	public static function isEnabled()
	{
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			return true;
		}

		return Option::get(Driver::INTERNAL_MODULE_ID, 'disk_nginx_mod_zip_enabled', 'N') === 'Y';
	}

	/**
	 * Disables work with mod_zip.
	 *
	 * @return void
	 */
	public static function disable()
	{
		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_nginx_mod_zip_enabled', 'N');
	}

	/**
	 * Enables work with mod_zip.
	 *
	 * @return void
	 */
	public static function enable()
	{
		Option::set(Driver::INTERNAL_MODULE_ID, 'disk_nginx_mod_zip_enabled', 'Y');
	}

	/**
	 * Checks real opportunity on the current server to send archive by mod_zip.
	 *
	 * @param HttpClient|null $httpClient Client to request the test archive.
	 *
	 * @return bool
	 */
	public static function isModInstalled(?HttpClient $httpClient = null)
	{
		return self::getModStatus($httpClient) === self::MOD_STATUS_OK;
	}

	/**
	 * Requests the test archive and checks that mod_zip builds it correctly.
	 * An archive that cannot be parsed is reported as MOD_STATUS_INVALID_CRC: its CRC cannot be confirmed.
	 *
	 * @param HttpClient|null $httpClient Client to request the test archive.
	 *
	 * @return string One of MOD_STATUS_* constants.
	 */
	public static function getModStatus(?HttpClient $httpClient = null): string
	{
		$http = $httpClient ?? new HttpClient(array(
			'socketTimeout' => 5,
			'streamTimeout' => 5,
			'version' => HttpClient::HTTP_1_1,
		));

		$content = $http->get(UrlManager::getInstance()->create('disk.testZipNginxDownload.download', [], true));
		if($content === false)
		{
			return self::MOD_STATUS_NOT_INSTALLED;
		}

		if($http->getStatus() != '200')
		{
			return self::MOD_STATUS_NOT_INSTALLED;
		}

		$contentType = $http->getHeaders()->getContentType();

		if(!$contentType || !is_string($contentType))
		{
			return self::MOD_STATUS_NOT_INSTALLED;
		}

		if (mb_strpos($contentType, 'application/zip') === false)
		{
			return self::MOD_STATUS_NOT_INSTALLED;
		}

		$expectedCrc32 = TestArchiveEntry::getExpectedCrc32();
		if ($expectedCrc32 === null)
		{
			return self::MOD_STATUS_OK;
		}

		// Some mod_zip builds compute CRC over empty data and write 00000000 (evanmiller/mod_zip#90).
		$actualCrc32 = (new ArchiveCrcReader())->findCrc32((string)$content, TestArchiveEntry::ENTRY_NAME);
		if ($actualCrc32 !== $expectedCrc32)
		{
			return self::MOD_STATUS_INVALID_CRC;
		}

		return self::MOD_STATUS_OK;
	}
}