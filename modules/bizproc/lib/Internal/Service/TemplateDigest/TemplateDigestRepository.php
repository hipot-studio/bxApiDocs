<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateDigest;

use Bitrix\Bizproc\Internal\Model\WorkflowTemplateDigestTable;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * Stored digests of the template bodies, one row per template.
 */
class TemplateDigestRepository
{
	private const MAX_CODES_JSON_BYTES = 65535;

	/**
	 * A row whose JSON cannot be decoded is left out: the reader treats it as absent.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, array{digest: TemplateDigest, parserVersion: int, templateModified: ?DateTime}>
	 */
	public function findByTemplateIds(array $templateIds): array
	{
		$templateIds = array_values(array_unique(array_map(static fn(mixed $id): int => (int)$id, $templateIds)));
		if ($templateIds === [])
		{
			return [];
		}

		$rows = WorkflowTemplateDigestTable::getList([
			'select' => [
				'TEMPLATE_ID',
				'PARSER_VERSION',
				'TEMPLATE_MODIFIED',
				'REVISION',
				'BOT_CODES',
				'SETUP_STATE',
				'SETUP_CODES',
			],
			'filter' => ['@TEMPLATE_ID' => $templateIds],
		]);

		$found = [];
		while ($row = $rows->fetch())
		{
			$digest = $this->toDigest($row);
			if ($digest === null)
			{
				continue;
			}

			$modified = $row['TEMPLATE_MODIFIED'] ?? null;
			$found[(int)$row['TEMPLATE_ID']] = [
				'digest' => $digest,
				'parserVersion' => (int)$row['PARSER_VERSION'],
				'templateModified' => $modified instanceof DateTime ? $modified : null,
			];
		}

		return $found;
	}

	/**
	 * Writes every field, so a row of an earlier body or parser version is overwritten completely.
	 *
	 * @throws ArgumentException when the codes cannot be encoded or do not fit the column
	 * @throws PersistenceException
	 */
	public function save(int $templateId, TemplateDigest $digest, ?DateTime $templateModified): void
	{
		$setupCodes = $digest->activeSetupConstantIds;
		$botCodesJson = $this->encodeCodes('BOT_CODES', $digest->botCodes);
		$setupCodesJson = $setupCodes === null ? null : $this->encodeCodes('SETUP_CODES', $setupCodes);

		$result = WorkflowTemplateDigestTable::addMerge([
			'TEMPLATE_ID' => $templateId,
			'PARSER_VERSION' => TemplateDigestParser::PARSER_VERSION,
			'TEMPLATE_MODIFIED' => $templateModified,
			'REVISION' => $digest->revision,
			'BOT_CODES' => $botCodesJson,
			'SETUP_STATE' => $setupCodes === null
				? WorkflowTemplateDigestTable::SETUP_STATE_SKIP
				: WorkflowTemplateDigestTable::SETUP_STATE_CODES
			,
			'SETUP_CODES' => $setupCodesJson,
		]);

		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				"Unable to store the digest of workflow template {$templateId}: "
				. implode('; ', $result->getErrorMessages()),
			);
		}
	}

	/**
	 * Moves the snapshot of MODIFIED to $after only on a row of the current parser version taken at $before:
	 * a row that is stale already stays stale.
	 *
	 * @throws PersistenceException
	 */
	public function moveSnapshot(int $templateId, ?DateTime $before, ?DateTime $after): void
	{
		$row = WorkflowTemplateDigestTable::getList([
			'select' => ['TEMPLATE_ID', 'PARSER_VERSION', 'TEMPLATE_MODIFIED'],
			'filter' => ['=TEMPLATE_ID' => $templateId],
			'limit' => 1,
		])->fetch();

		if (!$row || (int)$row['PARSER_VERSION'] !== TemplateDigestParser::PARSER_VERSION)
		{
			return;
		}

		$snapshot = $row['TEMPLATE_MODIFIED'] instanceof DateTime ? $row['TEMPLATE_MODIFIED'] : null;
		if ($snapshot?->getTimestamp() !== $before?->getTimestamp())
		{
			return;
		}

		$result = WorkflowTemplateDigestTable::update($templateId, ['TEMPLATE_MODIFIED' => $after]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				"Unable to move the digest snapshot of workflow template {$templateId}: "
				. implode('; ', $result->getErrorMessages()),
			);
		}
	}

	/**
	 * Deletes by the key found: deleting a missing key would take a gap lock on MySQL.
	 */
	public function deleteIfExists(int $templateId): void
	{
		$row = WorkflowTemplateDigestTable::getList([
			'select' => ['TEMPLATE_ID'],
			'filter' => ['=TEMPLATE_ID' => $templateId],
			'limit' => 1,
		])->fetch();

		if ($row)
		{
			WorkflowTemplateDigestTable::delete($templateId);
		}
	}

	public function deleteAll(): void
	{
		WorkflowTemplateDigestTable::deleteByFilter(['>TEMPLATE_ID' => 0]);
	}

	public function isAvailable(): bool
	{
		return Application::getConnection()->isTableExists(WorkflowTemplateDigestTable::getTableName());
	}

	/**
	 * The limit is that of MySQL TEXT, checked on every database alike: strict mode would fail the query,
	 * non-strict mode would store a truncated JSON.
	 *
	 * @throws ArgumentException
	 */
	private function encodeCodes(string $column, array $codes): string
	{
		$json = Json::encode(array_values($codes));
		if (strlen($json) > self::MAX_CODES_JSON_BYTES)
		{
			throw new ArgumentException(
				"{$column} JSON of " . strlen($json) . ' bytes exceeds ' . self::MAX_CODES_JSON_BYTES . ' bytes',
				$column,
			);
		}

		return $json;
	}

	private function toDigest(array $row): ?TemplateDigest
	{
		$setupState = $row['SETUP_STATE'] ?? null;
		$hasSetupCodes = $setupState === WorkflowTemplateDigestTable::SETUP_STATE_CODES;
		if (!$hasSetupCodes && $setupState !== WorkflowTemplateDigestTable::SETUP_STATE_SKIP)
		{
			return null;
		}

		try
		{
			$botCodes = $this->decodeList($row['BOT_CODES'] ?? null);
			$setupCodes = $hasSetupCodes ? $this->decodeList($row['SETUP_CODES'] ?? null) : null;
		}
		catch (ArgumentException)
		{
			return null;
		}

		if ($botCodes === null || ($hasSetupCodes && $setupCodes === null))
		{
			return null;
		}

		$revision = $row['REVISION'] ?? null;

		return new TemplateDigest(
			$botCodes,
			is_string($revision) && $revision !== '' ? $revision : null,
			$setupCodes,
		);
	}

	/**
	 * @throws ArgumentException
	 */
	private function decodeList(mixed $json): ?array
	{
		if ($json === null || $json === '')
		{
			return [];
		}

		$value = Json::decode((string)$json);

		return is_array($value) && array_is_list($value) ? $value : null;
	}
}
