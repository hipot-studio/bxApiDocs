<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

use Bitrix\Main\Web\Json;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;

/**
 * The check of a manifest as a whole, before any of its banners: it is JSON, an object, of a schema version the
 * engine supports and with a list of banners. Banners keyed "0"..."n" in order are a list; an empty object is
 * an empty list. The check writes nothing down and parses no banner.
 */
final class ManifestDocumentCheck
{
	public const MIN_SCHEMA_VERSION = 1;
	public const MAX_SCHEMA_VERSION = 1;

	public static function check(string $json): ManifestDocument
	{
		try
		{
			$document = Json::decode($json);
		}
		catch (\Throwable $throwable)
		{
			return self::fault(
				ManifestDocument::FAULT_JSON,
				null,
				'malformed JSON: ' . SelectionLog::shorten($throwable->getMessage()),
			);
		}

		if (!is_array($document) || ($document !== [] && array_is_list($document)))
		{
			return self::fault(ManifestDocument::FAULT_DOCUMENT, '', 'not an object');
		}

		$version = $document['meta']['schemaVersion'] ?? null;
		if (!is_int($version) || $version < self::MIN_SCHEMA_VERSION || $version > self::MAX_SCHEMA_VERSION)
		{
			return self::fault(
				ManifestDocument::FAULT_DOCUMENT,
				'meta.schemaVersion',
				'schema version ' . var_export($version, true) . ' is not supported',
			);
		}

		$banners = $document['banners'] ?? null;
		if (!is_array($banners) || !array_is_list($banners))
		{
			return self::fault(ManifestDocument::FAULT_DOCUMENT, 'banners', '"banners" is not a list');
		}

		return new ManifestDocument(null, null, null, $banners);
	}

	/**
	 * The fault of a node of the list of banners that is not an object: it names no node inside the banner.
	 */
	public static function notAnObject(): ManifestException
	{
		return new ManifestException('', 'a banner must be an object');
	}

	private static function fault(string $fault, ?string $faultPath, string $reason): ManifestDocument
	{
		return new ManifestDocument($fault, $faultPath, $reason, []);
	}
}
