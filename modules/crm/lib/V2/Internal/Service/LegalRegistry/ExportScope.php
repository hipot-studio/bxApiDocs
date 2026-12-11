<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\LegalRegistry;

use Bitrix\Crm\V2\Public\Entity\LegalRegistry\CatalogFields;

final class ExportScope
{
	private const SETTING_KEYS = [
		'list', 'scope', 'filters', 'selectedIds', 'fieldMode', 'fields', 'format', 'order',
	];
	private const REGISTRY_FIELDS = [
		'id', 'subject', 'document', 'version', 'context', 'acceptedAt', 'expiresAt', 'status', 'source',
		'presentedAt', 'effectiveText', 'effectiveLabel', 'substitutions', 'contentHash', 'textHash', 'timezone',
		'expiryRule', 'documentId', 'versionId', 'formId', 'submissionId', 'events', 'revokedBy', 'revokedAt',
		'originalSubject', 'originalBindings', 'resultId', 'activityId', 'languageId',
	];

	/** Normalizes only public export settings; authorization precedes schema resolution. */
	public static function normalize(array $settings): array
	{
		if (array_diff(array_keys($settings), self::SETTING_KEYS) !== []
			|| !in_array($settings['list'] ?? null, ['registry', 'catalog'], true)
			|| !in_array($settings['scope'] ?? null, ['filter', 'all', 'selected'], true)
			|| !in_array($settings['fieldMode'] ?? null, ['visible', 'all', 'manual'], true)
			|| !in_array($settings['format'] ?? null, ['csv', 'excel'], true))
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$settings += ['filters' => [], 'selectedIds' => [], 'fields' => [], 'order' => ['id' => 'ASC']];
		if (!is_array($settings['filters']) || !is_array($settings['selectedIds'])
			|| !array_is_list($settings['selectedIds']) || !is_array($settings['fields'])
			|| !array_is_list($settings['fields']) || !is_array($settings['order'])
			|| count($settings['order']) !== 1
			|| !in_array($settings['order']['id'] ?? null, ['ASC', 'DESC'], true))
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$allowed = $settings['list'] === 'registry'
			? self::REGISTRY_FIELDS
			: array_merge(array_keys(CatalogFields::getDefinitions()), ['status', 'permittedFormsCount']);
		foreach ($settings['fields'] as $field)
		{
			if (!is_string($field) || !in_array($field, $allowed, true))
			{
				throw new \InvalidArgumentException('INVALID_PAYLOAD');
			}
		}
		if ($settings['fieldMode'] === 'all')
		{
			$settings['fields'] = $allowed;
		}
		elseif ($settings['fields'] === [])
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$settings['fields'] = array_values(array_unique($settings['fields']));
		if ($settings['scope'] === 'selected')
		{
			if ($settings['selectedIds'] === [])
			{
				throw new \InvalidArgumentException('INVALID_PAYLOAD');
			}
			$settings['selectedIds'] = array_values(array_unique(array_map(self::normalizeId(...),
				$settings['selectedIds'])));
		}
		else
		{
			$settings['selectedIds'] = [];
		}
		$settings['filters'] = $settings['scope'] !== 'filter' ? []
			: ($settings['list'] === 'registry'
				? RegistryScope::normalize($settings['filters'])
				: self::normalizeCatalogFilters($settings['filters']));

		return $settings;
	}

	private static function normalizeCatalogFilters(array $filters): array
	{
		if (array_diff(array_keys($filters), ['id', 'name', 'responsible', 'tags', 'query']) !== [])
		{
			throw new \InvalidArgumentException('INVALID_PAYLOAD');
		}
		$result = [];
		foreach ($filters as $key => $value)
		{
			if ($key === 'query' && $value === null)
			{
				$value = '';
			}
			if ($key !== 'query' && ($value === null || $value === ''))
			{
				continue;
			}
			if ($key === 'id' || $key === 'responsible')
			{
				$value = self::normalizeId($value);
			}
			elseif (!is_string($value) || preg_match('//u', $value) !== 1
				|| mb_strlen($value) > ($key === 'tags' ? 4096 : 255)
				|| ($key !== 'query' && trim($value) === ''))
			{
				throw new \InvalidArgumentException('INVALID_PAYLOAD');
			}
			$result[$key] = $value;
		}

		return $result;
	}

	private static function normalizeId(mixed $value): int
	{
		return RegistryScope::normalize(['documentId' => $value])['documentId'];
	}
}
