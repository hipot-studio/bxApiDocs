<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\LastValues;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Config\LastValues;
use Bitrix\Bizproc\Internal\Service\Debugger\TraceValueNormalizer;
use Bitrix\Bizproc\Internal\Service\LastValues\Dto\CapturedValue;
use Bitrix\Bizproc\Workflow\Template\SourceType;
use Bitrix\Main\Web\Json;

/**
 * Builds the snapshot map of a finished run: expression => CapturedValue. Keys repeat the inspector
 * expressions, values are resolved through the same runtime resolver the expression engine uses, so
 * keys and sources cannot drift apart.
 */
class ValuesCollector
{
	/**
	 * Fields the walk may look at per key the snapshot is allowed to hold. An empty value produces no key,
	 * so the number of collected keys alone would not stop the walk of a template whose fields are empty.
	 * Four lookups per key still let a sparsely filled template fill the snapshot.
	 */
	private const SCANNED_FIELDS_PER_KEY = 4;
	private const MAX_OMITTED_FIELDS = 100;
	private const MAX_OMITTED_BYTES = 4096;

	private LastValues $config;
	private ReplayValueNormalizer $normalizer;

	public function __construct(?LastValues $config = null)
	{
		$this->config = $config ?? new LastValues();
		$this->normalizer = new ReplayValueNormalizer();
	}

	/**
	 * @return array<string, CapturedValue>
	 */
	public function collect(\CBPActivity $rootActivity): array
	{
		return $this->collectInspector($rootActivity);
	}

	/** @return array<string, CapturedValue> */
	public function collectAtTrigger(\CBPActivity $trigger): array
	{
		return $this->collectInspector($trigger->getRootActivity(), $trigger);
	}

	private function collectInspector(\CBPActivity $rootActivity, ?\CBPActivity $trigger = null): array
	{
		$keyLimit = $this->config->getKeyLimit();
		$sizeLimit = $this->config->getSnapshotSizeLimit();
		$scanLimit = $this->getScannedFieldsLimit();
		$scanned = 0;
		$collected = [];
		$size = strlen('{}');
		$normalizer = new TraceValueNormalizer($this->config->getValueSizeLimit());

		foreach ($this->enumerateFields($rootActivity, $trigger) as [$source, $field])
		{
			if (count($collected) >= $keyLimit || $scanned >= $scanLimit)
			{
				break;
			}

			++$scanned;

			$captured = $this->captureValue($rootActivity, $source, $field, $normalizer);
			if ($captured === null)
			{
				continue;
			}

			$key = '{=' . $source . ':' . $field . '}';
			$entrySize = $this->measureEntry($key, $captured, $collected !== []);

			// the map stops growing where the snapshot limit ends: the entries beyond it would only be
			// encoded to be dropped again by shrink()
			if ($collected !== [] && $size + $entrySize > $sizeLimit)
			{
				break;
			}

			$collected[$key] = $captured;
			$size += $entrySize;
		}

		return $collected;
	}

	/**
	 * Keeps complete typed values for the form; values that exceed a bound are omitted whole.
	 *
	 * @return array{values: array, omitted: list<array{name: string, reason: string}>, totalCount: int}
	 */
	public function collectReplay(array $values, array $types): array
	{
		$result = ['values' => [], 'omitted' => [], 'totalCount' => 0];
		$keyLimit = $this->config->getKeyLimit();
		$valueLimit = $this->config->getValueSizeLimit();
		$snapshotLimit = $this->config->getSnapshotSizeLimit();
		$size = strlen('{}');

		foreach ($types as $name => $property)
		{
			if (!array_key_exists($name, $values))
			{
				continue;
			}

			$type = FieldType::normalizeProperty($property);
			$baseType = $type['BaseType'] ?? $type['Type'];
			$reason = null;
			if (!in_array($baseType, [
				FieldType::STRING, FieldType::TEXT, FieldType::BOOL, FieldType::INT, FieldType::DOUBLE,
				FieldType::DATE, FieldType::DATETIME, FieldType::USER, FieldType::SELECT, FieldType::ENTITYSELECTOR,
			], true))
			{
				$reason = 'unsupported_type';
			}
			elseif (count($result['values']) >= $keyLimit)
			{
				$reason = 'key_limit';
			}
			else
			{
				try
				{
					$value = $this->normalizer->normalize($values[$name], $baseType, $type['Multiple']);
					$encoded = Json::encode($value);
					$entrySize = strlen(Json::encode([(string)$name => $value])) - strlen('{}')
						+ ($result['values'] === [] ? 0 : strlen(','))
					;
					if (strlen($encoded) > $valueLimit)
					{
						$reason = 'value_limit';
					}
					elseif ($size + $entrySize > $snapshotLimit)
					{
						$reason = 'snapshot_limit';
					}
					else
					{
						$result['values'][$name] = $value;
						$size += $entrySize;
					}
				}
				catch (\Throwable)
				{
					$reason = 'invalid_value';
				}
			}

			if ($reason !== null)
			{
				++$result['totalCount'];
				$omitted = [...$result['omitted'], ['name' => (string)$name, 'reason' => $reason]];
				if (
					count($omitted) <= self::MAX_OMITTED_FIELDS
					&& strlen(Json::encode($omitted)) <= self::MAX_OMITTED_BYTES
				)
				{
					$result['omitted'] = $omitted;
				}
			}
		}

		return $result;
	}

	/**
	 * Upper bound of the walk itself, derived from the key limit: a template with thousands of fields must
	 * not pay for a full pass on every completion, whether its values are filled or empty.
	 */
	private function getScannedFieldsLimit(): int
	{
		return $this->config->getKeyLimit() * self::SCANNED_FIELDS_PER_KEY;
	}

	/**
	 * Bytes the entry adds to the encoded snapshot, measured by encoding the entry itself. The length of the
	 * value is not a substitute: Json::encode turns a quote, an apostrophe or an ampersand into six bytes,
	 * so a template holding such text would be measured several times smaller than it is stored.
	 */
	private function measureEntry(string $key, CapturedValue $value, bool $hasPrecedingEntry): int
	{
		$size = strlen(Json::encode([$key => $value])) - strlen('{}');

		return $hasPrecedingEntry ? $size + strlen(',') : $size;
	}

	/**
	 * Encodes the map dropping trailing entries, and then cutting the value of the last one left, until
	 * the result fits the snapshot size limit. The returned JSON is never longer than the limit. A map from
	 * collect() already fits, so this is the safeguard for a map assembled elsewhere or for a single entry
	 * bigger than the whole limit.
	 *
	 * @param array<string, CapturedValue> $values
	 */
	public function shrink(array $values, int $limit): string
	{
		$kept = [];
		$size = strlen('{}');

		foreach ($values as $key => $value)
		{
			$entrySize = $this->measureEntry((string)$key, $value, $kept !== []);

			if ($kept !== [] && $size + $entrySize > $limit)
			{
				break;
			}

			$kept[$key] = $value;
			$size += $entrySize;
		}

		$json = Json::encode($kept);

		// escaping makes the per-entry estimate approximate, so the result is verified and cut down
		while (strlen($json) > $limit && count($kept) > 1)
		{
			array_pop($kept);
			$json = Json::encode($kept);
		}

		if (strlen($json) > $limit && $kept !== [])
		{
			$json = $this->shrinkEntry((string)array_key_first($kept), reset($kept), $limit);
		}

		return $json;
	}

	/**
	 * The single entry left does not fit by itself: its value is cut down until the whole snapshot fits,
	 * so a value limit raised above the snapshot one cannot produce a snapshot over the storage limit.
	 * An entry that does not fit even with an empty value leaves an empty snapshot. A collection of
	 * document identifiers gives up its items whole and never by bytes: half an identifier addresses no
	 * document, and the editor reads the identifiers of the snapshot as they are.
	 */
	private function shrinkEntry(string $key, CapturedValue $value, int $limit): string
	{
		$items = $value->multiple ? array_values((array)$value->value) : [$value->value];
		$truncated = $value->truncated;

		while ($items !== [])
		{
			$entry = new CapturedValue(
				$value->multiple ? $items : $items[0],
				$value->type,
				$value->multiple,
				$truncated,
				$value->totalCount,
			);
			$json = Json::encode([$key => $entry]);

			$excess = strlen($json) - $limit;
			if ($excess <= 0)
			{
				return $json;
			}

			$truncated = true;

			if (count($items) > 1)
			{
				array_pop($items);

				continue;
			}

			if ($this->isDocumentCollection($value))
			{
				return '{}';
			}

			$scalar = (string)$items[0];
			$items = strlen($scalar) > $excess
				? [mb_strcut($scalar, 0, strlen($scalar) - $excess, 'UTF-8')]
				: []
			;
		}

		return '{}';
	}

	/**
	 * Yields [source, field] pairs of every addressable snapshot field, in the order of TBL-01.
	 *
	 * @return \Generator<array{string, string}>
	 */
	private function enumerateFields(\CBPActivity $rootActivity, ?\CBPActivity $trigger = null): \Generator
	{
		foreach (array_keys($rootActivity->getVariablesTypes()) as $name)
		{
			yield [SourceType::Variable, (string)$name];
		}

		foreach (array_keys($this->getConstantsTypes($rootActivity)) as $name)
		{
			yield [SourceType::Constant, (string)$name];
		}

		foreach ($rootActivity->walkRecursive() as $activity)
		{
			// properties of the root activity are the start parameters, and those are not captured
			if (
				$activity === $rootActivity
				|| ($trigger !== null && $activity !== $trigger
					&& $activity->executionStatus === \CBPActivityExecutionStatus::Initialized)
			)
			{
				continue;
			}

			$blockId = (string)$activity->getName();
			if ($blockId === '')
			{
				continue;
			}

			foreach (array_keys($activity->getPropertiesTypes()) as $property)
			{
				yield [$blockId, (string)$property];
			}
		}
	}

	private function getConstantsTypes(\CBPActivity $rootActivity): array
	{
		$templateId = (int)$rootActivity->getWorkflowTemplateId();
		if ($templateId <= 0)
		{
			return [];
		}

		return (array)\CBPWorkflowTemplateLoader::getTemplateConstants($templateId);
	}

	private function captureValue(
		\CBPActivity $rootActivity,
		string $source,
		string $field,
		TraceValueNormalizer $normalizer,
	): ?CapturedValue
	{
		try
		{
			[$property, $value] = $rootActivity->getRuntimeProperty($source, $field, $rootActivity);
			$type = FieldType::normalizeProperty($property);
			$typeName = (string)($type['Type'] ?? '') ?: FieldType::STRING;

			return $normalizer->capture($value, $typeName, $type['Multiple'], 'lastValues');
		}
		catch (\Throwable)
		{
			// a field the runtime cannot resolve is skipped, the rest of the snapshot is still collected
			return null;
		}
	}

	private function isDocumentCollection(CapturedValue $value): bool
	{
		return $value->multiple && $value->type === FieldType::DOCUMENT;
	}
}
