<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

use Bitrix\Bizproc\Public\Activity\Configurator;
use Bitrix\BizprocDesigner\Public\Service\Activity\TriggerUpgradeResolver;

/**
 * Property map of the base settings of a node, built the way the form of those settings is built: a node saved
 * with a deprecated trigger class is upgraded first ({@see TriggerUpgradeResolver}), so the map is the one of the
 * class whose form the node is shown.
 *
 * One instance serves one request: the map of the same node is built once, whoever asks for it - the answer about
 * fillable fields and the summary of the row read the same map.
 */
final class BaseSettingsPropertiesMap
{
	/** @var array<string, ?ResolvedPropertiesMap> */
	private array $resolved = [];

	/** @var \Closure(string, array, array): Configurator */
	private readonly \Closure $createConfigurator;

	/**
	 * @param ?\Closure(string, array, array): Configurator $createConfigurator Seam of the tests; by default
	 *     {@see \CBPActivity::createConfigurator()}.
	 */
	public function __construct(?\Closure $createConfigurator = null)
	{
		$this->createConfigurator = $createConfigurator
			?? static fn(string $type, array $properties, array $documentType): Configurator
				=> \CBPActivity::createConfigurator($type, $properties, $documentType)
		;
	}

	/**
	 * Null when there is no map to read: no complete document type to build it against, an activity the runtime
	 * cannot configure, or a map that raised.
	 */
	public function resolve(string $activityType, array $properties, array $documentType): ?ResolvedPropertiesMap
	{
		if (count($documentType) !== 3)
		{
			return null;
		}

		try
		{
			$key = $activityType . '|' . md5(serialize($properties)) . '|' . implode('|', $documentType);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!array_key_exists($key, $this->resolved))
		{
			$this->resolved[$key] = $this->build($activityType, $properties, $documentType);
		}

		return $this->resolved[$key];
	}

	private function build(string $activityType, array $properties, array $documentType): ?ResolvedPropertiesMap
	{
		try
		{
			// Same candidate order as the form: a trigger keeps its target in its own Document property, and
			// the document type the panel works in closes the list.
			$upgradeResolver = new TriggerUpgradeResolver();
			$upgrade = $upgradeResolver->resolveUpgradedType(
				$activityType,
				$upgradeResolver->resolveNodeDocumentType([$properties['Document'] ?? null], $documentType),
			);
			$upgradedProperties = $upgradeResolver->applyUpgradeProperties($properties, $upgrade['properties']);

			$configurator = ($this->createConfigurator)($upgrade['type'], $upgradedProperties, $documentType);
			if (!$configurator->getActivityType())
			{
				return null;
			}

			return new ResolvedPropertiesMap(
				activityType: $upgrade['type'],
				properties: $upgradedProperties,
				map: $configurator->getPropertiesMap(),
			);
		}
		catch (\Throwable)
		{
			return null;
		}
	}
}

/**
 * The map of a node together with the type and the properties it was built of, both after the trigger upgrade.
 * Declared next to the object building it: load that class before creating one of these directly.
 */
final class ResolvedPropertiesMap
{
	public function __construct(
		public readonly string $activityType,
		public readonly array $properties,
		public readonly array $map,
	) {}
}
