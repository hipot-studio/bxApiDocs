<?php

namespace Bitrix\BIConnector\Internal\Services\EntityLink;

use Bitrix\BIConnector\DataSource\FieldEntity;
use Bitrix\BIConnector\Integration\Superset\CultureFormatter;
use Bitrix\BIConnector\Manager;
use Bitrix\Main\Web\Json;

/**
 * Builds the map of table fields that hold entity IDs, together with the card URL templates of the entities.
 *
 * Format: `{version: 1, entities: {<type>: {title, url}}, fields: {<table>: {<field>: <type>}}}`.
 * Table and field names are lowercased as Trino returns them; tables, fields and entities are sorted,
 * so the same descriptions always give the same map and the same hash.
 */
final class EntityLinkMapBuilder
{
	public const VERSION = 1;

	private const SERVICE_ID = 'superset';

	private readonly EntityUrlTemplateProvider $templates;

	/** @var \Closure(string): array<string, array<string, array>> */
	private readonly \Closure $tableLoader;

	/**
	 * @param EntityUrlTemplateProvider|null $templates Source of the entity titles and card URL templates.
	 * @param \Closure|null $tableLoader Takes a language code and returns the field descriptions of every table:
	 *     `[<table> => [<field code> => <field description>]]`.
	 */
	public function __construct(?EntityUrlTemplateProvider $templates = null, ?\Closure $tableLoader = null)
	{
		$this->templates = $templates ?? new EntityUrlTemplateProvider();
		$this->tableLoader = $tableLoader ?? self::loadTables(...);
	}

	/**
	 * @return array{
	 *     version: int,
	 *     entities: array<string, array{title: string, url: string}>,
	 *     fields: array<string, array<string, string>>,
	 * }
	 */
	public function build(): array
	{
		$languageId = CultureFormatter::getLanguageCode();

		$entities = $this->templates->getEntities($languageId);
		ksort($entities);

		$fields = [];
		foreach (($this->tableLoader)($languageId) as $tableName => $tableFields)
		{
			$tableMap = [];
			foreach ($tableFields as $fieldCode => $field)
			{
				$type = is_array($field) ? ($field[FieldEntity::KEY] ?? null) : null;
				if (!is_string($type) || !FieldEntity::isValid($type) || !isset($entities[$type]))
				{
					continue;
				}

				$tableMap[mb_strtolower((string)$fieldCode)] = $type;
			}

			if ($tableMap)
			{
				ksort($tableMap);
				$fields[mb_strtolower((string)$tableName)] = $tableMap;
			}
		}
		ksort($fields);

		return [
			'version' => self::VERSION,
			'entities' => $entities,
			'fields' => $fields,
		];
	}

	/**
	 * Returns the hash of a map: equal maps give equal hashes.
	 *
	 * @param array $map Map returned by build().
	 *
	 * @return string
	 */
	public static function hash(array $map): string
	{
		return md5(Json::encode($map));
	}

	/**
	 * @return array<string, array<string, array>>
	 */
	private static function loadTables(string $languageId): array
	{
		$service = Manager::getInstance()->createService(self::SERVICE_ID);
		if ($service === null)
		{
			return [];
		}

		$service->setLanguage($languageId);

		$result = [];
		foreach ($service->getDataSourceConnectors() as $tableName => $connector)
		{
			$result[$tableName] = $connector->rawInfo['FIELDS'] ?? [];
		}

		return $result;
	}
}
