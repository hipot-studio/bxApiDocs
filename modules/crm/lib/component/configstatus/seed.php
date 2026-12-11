<?php

namespace Bitrix\Crm\Component\ConfigStatus;

use Bitrix\Crm\Color\PhaseColorScheme;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Main\Security\Random;
use CCrmOwnerType;
use LogicException;

final class Seed
{
	public const VERSION = 1;
	// Measured on the page: rendering one entity costs about as much as ten of its rows.
	private const ENTITY_WEIGHT = 10;

	public static function build(array $entityTypes, iterable $statuses): array
	{
		$rowsByEntity = [];
		foreach ($entityTypes as $entityId => $entityType)
		{
			if (($entityType['IS_ENABLED'] ?? true) === false)
			{
				continue;
			}

			$entityId = (string)$entityId;
			$rowsByEntity[$entityId] = [];
		}

		foreach ($statuses as $status)
		{
			$entityId = (string)($status['ENTITY_ID'] ?? '');
			if (isset($rowsByEntity[$entityId]))
			{
				$rowsByEntity[$entityId][] = $status;
			}
		}

		$seed = [
			'version' => self::VERSION,
			'entityOrder' => [],
			'entities' => [],
		];
		foreach ($rowsByEntity as $entityId => $statusesForEntity)
		{
			$entityType = $entityTypes[$entityId];
			$hasSemantics = isset($entityType['SEMANTIC_INFO']) && is_array($entityType['SEMANTIC_INFO']);
			$settings = $hasSemantics ? self::buildSettings($entityId, $entityType) : [];
			$rows = [];
			$groups = [
				'initial' => null,
				'extra' => [],
				'successful' => null,
				'unsuccessful' => null,
				'extraFinal' => [],
			];
			$number = 1;
			$colorOffset = -1;

			foreach ($statusesForEntity as $status)
			{
				$semantics = (string)($status['SEMANTICS'] ?? '');
				if ($semantics !== PhaseSemantics::SUCCESS && $semantics !== PhaseSemantics::FAILURE)
				{
					$colorOffset++;
				}
				$color = (string)($status['COLOR'] ?? '');
				if ($hasSemantics && $color === '')
				{
					$color = PhaseColorScheme::getDefaultColorBySemantics($semantics, ['offset' => $colorOffset]);
				}

				$row = self::makeRow($status, $number, $color, false);
				$rows[] = $row;
				if ($groups['initial'] === null)
				{
					$groups['initial'] = $row['id'];
				}
				elseif ($hasSemantics && $semantics === PhaseSemantics::SUCCESS)
				{
					$groups['successful'] = $row['id'];
				}
				elseif ($hasSemantics && $semantics === PhaseSemantics::FAILURE)
				{
					if ($groups['unsuccessful'] === null)
					{
						$groups['unsuccessful'] = $row['id'];
					}
					else
					{
						$groups['extraFinal'][] = $row['id'];
					}
				}
				else
				{
					$groups['extra'][] = $row['id'];
				}
				$number++;
			}

			if ($hasSemantics && $groups['successful'] === null)
			{
				$sort = 1000;
				if ($groups['unsuccessful'] !== null)
				{
					$failure = self::findRow($rows, $groups['unsuccessful']);
					$sort = $failure['sort'] - 5;
				}
				$finalStatusId = (string)($entityType['SEMANTIC_INFO']['FINAL_SUCCESS_FIELD'] ?? '');
				if (in_array($finalStatusId, array_column($rows, 'statusId')))
				{
					$finalStatusId = Random::getString(5);
				}
				$synthetic = self::makeRow([
					'ID' => 'n' . $number,
					'ENTITY_ID' => $entityId,
					'NAME' => '',
					'NAME_INIT' => '',
					'SORT' => $sort,
					'SYSTEM' => 'N',
					'DESCRIPTION' => '',
					'STATUS_ID' => $finalStatusId,
					'SEMANTICS' => PhaseSemantics::SUCCESS,
					'CATEGORY_ID' => $settings['CATEGORY_ID'],
				], $number, PhaseColorScheme::getDefaultColorBySemantics(PhaseSemantics::SUCCESS), true);
				$rows[] = $synthetic;
				$groups['successful'] = $synthetic['id'];
			}

			$postOrder = $hasSemantics
				? array_merge(
					[$groups['initial']],
					$groups['extra'],
					[$groups['successful'], $groups['unsuccessful']],
					$groups['extraFinal'],
				)
				: array_column($rows, 'id');
			$postRows = [];
			$rowsById = [];
			foreach ($rows as $row)
			{
				$rowKey = 'row:' . (string)$row['id'];
				if (!isset($rowsById[$rowKey]))
				{
					$rowsById[$rowKey] = $row;
				}
			}
			foreach (array_filter($postOrder, static fn ($id): bool => $id !== null) as $rowId)
			{
				$row = $rowsById['row:' . (string)$rowId];
				$postRows[] = [
					'id' => $row['id'],
					'fields' => self::buildPostFields(
						$row,
						$hasSemantics,
						(string)$row['id'] === (string)$groups['successful'],
					),
				];
			}

			$seed['entityOrder'][] = $entityId;
			$seed['entities'][$entityId] = [
				'entityId' => $entityId,
				'title' => (string)($entityType['NAME'] ?? ''),
				'hasSemantics' => $hasSemantics,
				'settings' => $settings,
				'rows' => $rows,
				'groups' => $groups,
				'postRows' => $postRows,
			];
		}

		return $seed;
	}

	public static function weight(array $seed): int
	{
		$weight = 0;
		foreach ($seed['entities'] as $entity)
		{
			$weight += self::ENTITY_WEIGHT + count($entity['rows']);
		}

		return $weight;
	}

	public static function toLegacyEntity(array $entity): array
	{
		$rows = [];
		foreach ($entity['rows'] as $row)
		{
			$rows[$row['id']] = self::toLegacyRow($row);
		}
		$groups = $entity['groups'];

		return [
			'ROWS' => $rows,
			'ENTITY' => $entity['hasSemantics'] ? $entity['settings'] : null,
			'INITIAL_FIELDS' => $groups['initial'] !== null ? $rows[$groups['initial']] : [],
			'EXTRA_FIELDS' => self::rowsByIds($rows, $groups['extra']),
			'FINAL_FIELDS' => [
				'SUCCESSFUL' => $groups['successful'] !== null ? $rows[$groups['successful']] : [],
				'UNSUCCESSFUL' => $groups['unsuccessful'] !== null ? $rows[$groups['unsuccessful']] : [],
			],
			'EXTRA_FINAL_FIELDS' => self::rowsByIds($rows, $groups['extraFinal']),
			'SUCCESS_FIELDS' => self::rowsByIds(
				$rows,
				array_filter(
					array_merge([$groups['initial']], $groups['extra'], [$groups['successful']]),
					static fn ($id) => $id !== null,
				),
			),
			'UNSUCCESS_FIELDS' => self::rowsByIds(
				$rows,
				array_filter(array_merge([$groups['unsuccessful']], $groups['extraFinal']), static fn ($id) => $id !== null),
			),
		];
	}

	private static function buildSettings(string $entityId, array $entityType): array
	{
		$entityTypeId = (int)($entityType['ENTITY_TYPE_ID'] ?? 0);
		$parentEntityId = (string)($entityType['PARENT_ID'] ?? '');
		$isStageEntity = CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId)
			|| in_array($entityTypeId, [
				CCrmOwnerType::Lead,
				CCrmOwnerType::Deal,
				CCrmOwnerType::Quote,
				CCrmOwnerType::SmartInvoice,
			], true);
		$addCaption = $isStageEntity ? GetMessage('CRM_STATUS_ADD_DEAL_STAGE') : GetMessage("CRM_STATUS_ADD_{$entityId}");
		if ((string)$addCaption === '' && $parentEntityId !== '')
		{
			$addCaption = GetMessage("CRM_STATUS_ADD_{$parentEntityId}");
		}
		$defaultName = $isStageEntity
			? GetMessage('CRM_STATUS_DEFAULT_NAME_DEAL_STAGE')
			: GetMessage("CRM_STATUS_DEFAULT_NAME_{$entityId}");
		if ((string)$defaultName === '' && $parentEntityId !== '')
		{
			$defaultName = GetMessage("CRM_STATUS_DEFAULT_NAME_{$parentEntityId}");
		}
		$deletionConfirmation = GetMessage("CRM_STATUS_DELETION_CONFIRMATION_{$entityId}");
		if ((string)$deletionConfirmation === '' && $parentEntityId !== '')
		{
			$deletionConfirmation = GetMessage("CRM_STATUS_DELETION_CONFIRMATION_{$parentEntityId}");
		}

		return [
			'ENTITY_TYPE_ID' => $entityTypeId,
			'ENTITY_TYPE_NAME' => CCrmOwnerType::ResolveName($entityTypeId),
			'CATEGORY_ID' => isset($entityType['CATEGORY_ID']) ? (int)$entityType['CATEGORY_ID'] : null,
			'ADD_CAPTION' => (string)$addCaption,
			'DEFAULT_NAME' => (string)$defaultName,
			'DELETION_CONFIRMATION' => (string)$deletionConfirmation,
		];
	}

	private static function makeRow(array $status, int $number, string $color, bool $synthetic): array
	{
		$id = $status['ID'] ?? 0;
		$id = is_numeric($id) && (int)$id > 0 ? (int)$id : (string)$id;

		return [
			'id' => $id,
			'number' => $number,
			'name' => (string)($status['NAME'] ?? ''),
			'nameInit' => (string)($status['NAME_INIT'] ?? ''),
			'sort' => (int)($status['SORT'] ?? 0),
			'system' => (string)($status['SYSTEM'] ?? 'N'),
			'color' => $color,
			'description' => (string)($status['DESCRIPTION'] ?? ''),
			'statusId' => (string)($status['STATUS_ID'] ?? ''),
			'semantics' => (string)($status['SEMANTICS'] ?? ''),
			'categoryId' => isset($status['CATEGORY_ID']) ? (int)$status['CATEGORY_ID'] : null,
			'synthetic' => $synthetic,
		];
	}

	private static function buildPostFields(array $row, bool $hasSemantics, bool $isSuccessful): array
	{
		$fields = [
			'SORT' => $row['sort'],
			'VALUE' => $row['name'],
		];
		if ($hasSemantics)
		{
			$fields['COLOR'] = $row['color'];
			$fields['DESCRIPTION'] = $row['description'];
		}
		$fields['STATUS_ID'] = $row['statusId'];
		// The legacy template posts SEMANTICS for the final success row, and the save prepass relies on it.
		if ($hasSemantics && $isSuccessful)
		{
			$fields['SEMANTICS'] = $row['semantics'];
		}

		return $fields;
	}

	private static function findRow(array $rows, int|string $id): array
	{
		foreach ($rows as $row)
		{
			if ((string)$row['id'] === (string)$id)
			{
				return $row;
			}
		}

		throw new LogicException('Seed row was not found.');
	}

	private static function toLegacyRow(array $row): array
	{
		return [
			'ID' => $row['id'],
			'NUMBER' => $row['number'],
			'NAME' => $row['name'],
			'NAME_INIT' => $row['nameInit'],
			'SORT' => $row['sort'],
			'SYSTEM' => $row['system'],
			'COLOR' => $row['color'],
			'DESCRIPTION' => $row['description'],
			'STATUS_ID' => $row['statusId'],
			'SEMANTICS' => $row['semantics'],
			'CATEGORY_ID' => $row['categoryId'],
		];
	}

	private static function rowsByIds(array $rows, array $ids): array
	{
		return array_map(static fn ($id): array => $rows[$id], $ids);
	}
}
