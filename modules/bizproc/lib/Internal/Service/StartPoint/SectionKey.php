<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

/**
 * Keys of the sections of the start points: a static rule over the tuple of the registry, without portal data.
 * The case of the tuple is dropped: PostgreSQL DISTINCT tells the spellings apart, the filter takes raw values.
 */
final class SectionKey
{
	public const NO_DOCUMENT = 'nodoc';
	public const UNAVAILABLE = 'unavailable';

	/** Modules whose document types and pseudo type share one section of the module. */
	public const ONE_SECTION_MODULES = ['tasks', 'timeman', 'booking', 'note', 'disk'];

	/** Documentless triggers of bizproc that make the section «no document» with the pseudo type. */
	public const NO_DOCUMENT_TRIGGERS = ['manualstarttrigger', 'scheduledtrigger', 'employeedismissaltrigger'];

	private const MODULE_PREFIX = 'm:';
	private const DOCUMENT_TYPE_PREFIX = 'd:';
	private const WELL_FORMED_PATTERN = '/^(?:m:[a-z0-9_.]{1,32}|d:[0-9a-f]{32}|nodoc|unavailable)$/D';

	/**
	 * @throws ArgumentException The module id gives no well-formed key.
	 */
	public static function forModule(string $moduleId): string
	{
		$key = self::MODULE_PREFIX . mb_strtolower($moduleId);
		if (!self::isWellFormed($key))
		{
			throw new ArgumentException('The module id gives no section key', 'moduleId');
		}

		return $key;
	}

	/**
	 * @throws ArgumentException The type cannot be encoded: no key, not a shared hash of an empty string.
	 */
	public static function forDocumentType(string $moduleId, string $entity, string $documentType): string
	{
		if (in_array(mb_strtolower($moduleId), self::ONE_SECTION_MODULES, true))
		{
			return self::forModule($moduleId);
		}

		// Without JSON_INVALID_UTF8_SUBSTITUTE of the default options: a broken type fails instead of colliding.
		$encoded = Json::encode([$moduleId, ltrim($entity, '\\'), $documentType], JSON_UNESCAPED_UNICODE);

		return self::DOCUMENT_TYPE_PREFIX . md5(mb_strtolower($encoded));
	}

	public static function isWellFormed(mixed $key): bool
	{
		return is_string($key) && preg_match(self::WELL_FORMED_PATTERN, $key) === 1;
	}

	/** Whether the type is the pseudo type of the documentless workflow, in any spelling. */
	public static function isPseudoType(string $moduleId, string $entity, string $documentType): bool
	{
		[$pseudoModuleId, $pseudoEntity, $pseudoType] = Workflow::getComplexType();

		return
			mb_strtolower($moduleId) === mb_strtolower($pseudoModuleId)
			&& mb_strtolower(ltrim($entity, '\\')) === mb_strtolower(ltrim($pseudoEntity, '\\'))
			&& mb_strtolower($documentType) === mb_strtolower($pseudoType)
		;
	}
}
