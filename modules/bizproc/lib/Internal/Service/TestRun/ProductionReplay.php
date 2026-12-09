<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\LastValues\ReplayValueNormalizer;
use Bitrix\Bizproc\Public\Service\LastValues\Dto\Snapshot;
use Bitrix\Main\Web\Json;

/**
 * A field absent from a snapshot was empty in production. Snapshots captured before the set of captured fields
 * was stored keep `missing_value` for such fields and know only the fields of the document.
 */
final class ProductionReplay
{
	private const OMITTED_LIMIT = 100;
	private const OMITTED_BYTES = 4096;

	public function __construct(
		private readonly ReplayValueNormalizer $normalizer = new ReplayValueNormalizer(),
	)
	{
	}

	/**
	 * @param array $schema {@see \Bitrix\Bizproc\Public\Service\TestRun\ReplayFieldSchema::describe}
	 * @param array $documentFields the fields of the document type in the language of the viewer
	 * @param \Closure(string, array, mixed): bool $isValid whether the form accepts the value of the field
	 * @return array{returnValues: array, documentFields: array,
	 *     omitted: array{returnFields: list<array>, documentFields: list<array>, totalCount: int}}
	 */
	public function build(Snapshot $snapshot, array $schema, array $documentFields, \Closure $isValid): array
	{
		$captured = is_array($snapshot->schema['captured'] ?? null) ? $snapshot->schema['captured'] : null;
		$notReplayable = array_map('strval', $schema['notReplayableCreateFields'] ?? []);

		$return = $this->replayGroup(
			$snapshot->omitted['trigger'] ?? [],
			$schema['replayReturnProperties'],
			$snapshot->triggerValues,
			$captured === null ? null : $captured['trigger'] ?? [],
			[],
			[$schema['returnProperties']],
			$isValid,
		);
		$document = $this->replayGroup(
			$snapshot->omitted['document'] ?? [],
			array_diff_key($schema['replayCreateProperties'], array_flip($notReplayable)),
			$snapshot->documentValues,
			$captured === null ? array_keys($documentFields) : $captured['document'] ?? [],
			$notReplayable,
			[$schema['createProperties'], $documentFields],
			$isValid,
		);

		return [
			'returnValues' => $return['values'],
			'documentFields' => $document['values'],
			'omitted' => $this->bound([
				'returnFields' => $return['fields'],
				'documentFields' => $document['fields'],
				'totalCount' => $return['totalCount'] + $document['totalCount'],
			]),
		];
	}

	/** @param list<string>|null $captured null keeps every field of the form as captured */
	private function replayGroup(
		array $stored,
		array $properties,
		array $snapshotValues,
		?array $captured,
		array $notReplayable,
		array $titleSources,
		\Closure $isValid,
	): array
	{
		$fields = [];
		$emptyCount = 0;
		foreach ($stored['fields'] ?? [] as $field)
		{
			if ($field['reason'] === 'missing_value')
			{
				++$emptyCount;
				continue;
			}
			$fields[(string)$field['name']] = ['name' => (string)$field['name'], 'reason' => (string)$field['reason']];
		}
		$totalCount = max(count($fields), (int)($stored['totalCount'] ?? 0) - $emptyCount);
		$mayHideDroppedValues = $totalCount > count($fields);
		$capturedNames = $captured === null ? null : array_flip(array_map('strval', $captured));

		$extraCount = 0;
		$omit = static function (string $name, string $reason) use (&$fields, &$extraCount): void {
			$fields[$name] = ['name' => $name, 'reason' => $reason];
			++$extraCount;
		};
		foreach ($notReplayable as $name)
		{
			if (!isset($fields[$name]))
			{
				$omit($name, 'not_replayable');
			}
		}

		$values = [];
		foreach (array_intersect_key($snapshotValues, $properties) as $name => $value)
		{
			$name = (string)$name;
			if (isset($fields[$name]))
			{
				continue;
			}
			try
			{
				$value = $this->toFormValue($value, $properties[$name]);
			}
			catch (\UnexpectedValueException)
			{
				$omit($name, 'invalid_value');
				continue;
			}
			if ($isValid($name, $properties[$name], $value))
			{
				$values[$name] = $value;
			}
			else
			{
				$omit($name, 'invalid_value');
			}
		}
		foreach (array_diff_key($properties, $snapshotValues, $fields) as $name => $property)
		{
			$name = (string)$name;
			if ($capturedNames !== null && !isset($capturedNames[$name]))
			{
				$omit($name, 'not_captured');
			}
			elseif ($mayHideDroppedValues)
			{
				$fields[$name] = ['name' => $name, 'reason' => 'missing'];
			}
			else
			{
				$values[$name] = null;
			}
		}

		return [
			'fields' => array_map(
				fn(array $field): array => $this->withTitle($field, $titleSources),
				array_values($fields),
			),
			'totalCount' => max($totalCount + $extraCount, count($fields)),
			'values' => $values,
		];
	}

	/** @throws \UnexpectedValueException */
	private function toFormValue(mixed $value, array $property): mixed
	{
		$type = FieldType::normalizeProperty($property);

		return $this->normalizer->toFormValue(
			$value,
			$type['BaseType'] ?? $type['Type'],
			$type['Multiple'],
			($type['Settings']['USE_TIMEZONE'] ?? null) === 'N',
		);
	}

	private function withTitle(array $field, array $titleSources): array
	{
		foreach ($titleSources as $source)
		{
			$title = $source[$field['name']]['Name'] ?? null;
			if (is_string($title) && $title !== '')
			{
				return $field + ['title' => $title];
			}
		}

		return $field;
	}

	private function bound(array $omitted): array
	{
		$result = ['returnFields' => [], 'documentFields' => [], 'totalCount' => $omitted['totalCount']];
		$count = 0;
		foreach (['returnFields', 'documentFields'] as $group)
		{
			foreach ($omitted[$group] as $field)
			{
				$result[$group][] = $field;
				if (++$count > self::OMITTED_LIMIT || strlen(Json::encode($result)) > self::OMITTED_BYTES)
				{
					array_pop($result[$group]);

					return $result;
				}
			}
		}

		return $result;
	}
}
