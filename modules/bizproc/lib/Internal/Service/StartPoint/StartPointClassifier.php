<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * A tuple of the registry of the triggers (MODULE_ID, ENTITY, DOCUMENT_TYPE, TRIGGER_TYPE) to its start point:
 * the section of the trigger and its event. Variants of ADR §3 in the order of their priority:
 * 4 - unavailable module, 1 - the real document type, 3 - documentless trigger, 2 - the module of the trigger.
 */
final class StartPointClassifier
{
	private const LOGGER_ID = 'bizproc.start_point.classifier';
	private const POINT_ID_SEPARATOR = '|';

	private readonly \Closure $isModuleAvailable;
	private readonly \Closure $getTypeName;

	/** @var array<string, bool> */
	private array $moduleAvailability = [];

	/** @var array<string, string> */
	private array $moduleLabels = [];

	private ?LoggerInterface $logger = null;

	/**
	 * @param \Closure|null $isModuleAvailable fn(string $moduleId): bool - the module is installed and included.
	 * @param \Closure|null $getTypeName fn(array $documentType): ?string - the name of the document type.
	 */
	public function __construct(
		private readonly TriggerCodeDirectory $directory = new TriggerCodeDirectory(),
		?\Closure $isModuleAvailable = null,
		?\Closure $getTypeName = null,
	)
	{
		$this->isModuleAvailable = $isModuleAvailable ?? self::includeModule(...);
		$this->getTypeName = $getTypeName
			?? static fn(array $documentType): mixed => \CBPRuntime::getRuntime()
				->getDocumentService()
				->getDocumentTypeName($documentType)
		;
	}

	/**
	 * @param array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string} $tuple
	 */
	public function classify(array $tuple): Point
	{
		try
		{
			// The module and the entity are looked up in one spelling, the key drops the case on its own.
			return $this->classifyTuple(
				mb_strtolower($this->toString($tuple['MODULE_ID'] ?? null)),
				ltrim($this->toString($tuple['ENTITY'] ?? null), '\\'),
				$this->toString($tuple['DOCUMENT_TYPE'] ?? null),
				$this->toString($tuple['TRIGGER_TYPE'] ?? null),
			);
		}
		catch (\Throwable $exception)
		{
			$this->getLogger()->warning(
				'Start point of trigger {code} is unavailable: {error}',
				['code' => $tuple['TRIGGER_TYPE'] ?? null, 'error' => $exception->getMessage()],
			);

			return $this->makeUnavailable();
		}
	}

	private function classifyTuple(string $moduleId, string $entity, string $documentType, string $code): Point
	{
		$entry = $this->directory->find($code);
		if ($entry === null || !$this->isAvailable((string)$entry['owner']))
		{
			return $this->makeUnavailable();
		}

		$pointCode = mb_strtolower($code);

		if (!SectionKey::isPseudoType($moduleId, $entity, $documentType))
		{
			if (!$this->isAvailable($moduleId))
			{
				return $this->makeUnavailable();
			}

			$typeName = trim($this->toString(($this->getTypeName)([$moduleId, $entity, $documentType])));
			// A service that does not find the type gives nothing or echoes the code as is (disk, iblock),
			// while a localized name may differ from the code by the case alone (en "Deal" for DEAL).
			if ($typeName === '' || $typeName === $documentType)
			{
				return $this->makeUnavailable();
			}

			$sectionKey = SectionKey::forDocumentType($moduleId, $entity, $documentType);
			$moduleLabel = $this->getModuleLabel($moduleId);
			$sectionLabel = str_starts_with($sectionKey, 'm:')
				? $moduleLabel
				: (string)Loc::getMessage(
					'BIZPROC_START_POINT_TYPE_SECTION',
					['#MODULE#' => $moduleLabel, '#TYPE#' => $typeName],
				)
			;
			$event = $this->resolveEvent($entry, [$moduleId, $entity, $documentType], true);

			return $this->makePoint($sectionKey, $sectionLabel, $pointCode, $event);
		}

		$normalizedCode = Container::instance()->getActivitySearcherService()->normalizeActivityCode($code);
		$event = $this->resolveEvent($entry, [$moduleId, $entity, $documentType], false);
		if (in_array($normalizedCode, SectionKey::NO_DOCUMENT_TRIGGERS, true))
		{
			return $this->makePoint(
				SectionKey::NO_DOCUMENT,
				(string)Loc::getMessage('BIZPROC_START_POINT_SECTION_NO_DOCUMENT'),
				$pointCode,
				$event,
			);
		}

		$owner = (string)$entry['owner'];

		return $this->makePoint(SectionKey::forModule($owner), $this->getModuleLabel($owner), $pointCode, $event);
	}

	/**
	 * @param array $entry An entry of TriggerCodeDirectory::find().
	 */
	private function resolveEvent(array $entry, array $documentType, bool $isRealType): string
	{
		$presets = array_values(array_filter(
			is_array($entry['presets'] ?? null) ? $entry['presets'] : [],
			static fn(mixed $preset): bool => is_array($preset) && trim((string)($preset['name'] ?? '')) !== '',
		));

		if (!empty($entry['derived']) && $presets)
		{
			return trim((string)$presets[0]['name']);
		}

		$name = trim((string)($entry['name'] ?? ''));
		if ($name !== '')
		{
			return $name;
		}

		foreach ($presets as $preset)
		{
			if ($this->isPresetOfType($preset['document'] ?? null, $documentType))
			{
				return trim((string)$preset['name']);
			}
		}

		// Presets that differ by something other than the document (e.g. the scenario) do not name the type.
		$hasDocumentPresets = (bool)array_filter(
			$presets,
			static fn(array $preset): bool => !empty($preset['document']),
		);
		if ($isRealType && $hasDocumentPresets)
		{
			foreach ($presets as $preset)
			{
				if (empty($preset['document']))
				{
					return trim((string)$preset['name']);
				}
			}
		}

		if (count($presets) === 1)
		{
			return trim((string)$presets[0]['name']);
		}

		return (string)Loc::getMessage('BIZPROC_START_POINT_EVENT_NEUTRAL');
	}

	/**
	 * The document of a preset is the full type `module@entity@type` or the short form of the type alone.
	 */
	private function isPresetOfType(mixed $document, array $documentType): bool
	{
		if (!is_string($document) || $document === '')
		{
			return false;
		}

		[$moduleId, $entity, $type] = $documentType;
		$parts = explode('@', $document);
		if (count($parts) === 3)
		{
			return
				mb_strtolower($parts[0]) === mb_strtolower($moduleId)
				&& mb_strtolower(ltrim($parts[1], '\\')) === mb_strtolower(ltrim($entity, '\\'))
				&& mb_strtolower($parts[2]) === mb_strtolower($type)
			;
		}

		return count($parts) === 1 && mb_strtolower($document) === mb_strtolower($type);
	}

	private function makePoint(string $sectionKey, string $sectionLabel, string $code, string $event): Point
	{
		return new Point(
			$sectionKey,
			$sectionLabel,
			$sectionKey . self::POINT_ID_SEPARATOR . $code,
			(string)Loc::getMessage('BIZPROC_START_POINT_POINT', ['#SECTION#' => $sectionLabel, '#EVENT#' => $event]),
		);
	}

	private function makeUnavailable(): Point
	{
		$label = (string)Loc::getMessage('BIZPROC_START_POINT_SECTION_UNAVAILABLE');

		return new Point(SectionKey::UNAVAILABLE, $label, SectionKey::UNAVAILABLE, $label);
	}

	private function isAvailable(string $moduleId): bool
	{
		if ($moduleId === '')
		{
			return false;
		}

		return $this->moduleAvailability[$moduleId] ??= (bool)($this->isModuleAvailable)($moduleId);
	}

	private function getModuleLabel(string $moduleId): string
	{
		return $this->moduleLabels[$moduleId] ??= $this->findModuleLabel($moduleId);
	}

	private function findModuleLabel(string $moduleId): string
	{
		$phraseCode = 'BIZPROC_START_POINT_MODULE_' . mb_strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', $moduleId));
		$label = trim((string)Loc::getMessage($phraseCode));
		if ($label !== '')
		{
			return $label;
		}

		try
		{
			$module = \CModule::CreateModuleObject($moduleId);
			$name = is_object($module) ? trim((string)($module->MODULE_NAME ?? '')) : '';
			if ($name !== '')
			{
				return $name;
			}
		}
		catch (\Throwable)
		{
		}

		return $moduleId;
	}

	private function toString(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}

	private static function includeModule(string $moduleId): bool
	{
		try
		{
			return Loader::includeModule($moduleId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}
}
