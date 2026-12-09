<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateDigest;

use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * Digests of the template bodies for a hit: the stored ones by a single query, the rest parsed from the bodies
 * read by one more query for all of them. Nothing is written on the hit.
 */
final class TemplateDigestProvider
{
	private const LOGGER_ID = 'bizproc.template_digest';

	public function __construct(
		private readonly TemplateDigestRepository $repository = new TemplateDigestRepository(),
	)
	{
	}

	/**
	 * A stored digest is trusted only when it is of the current parser version and its snapshot of MODIFIED
	 * is the MODIFIED of the template; a template that is gone gets an empty digest.
	 *
	 * @param array<int, DateTime|null> $modifiedById template ID => MODIFIED of the template
	 * @return array<int, TemplateDigest> in the order of $modifiedById
	 */
	public function getByTemplates(array $modifiedById): array
	{
		$modifiedById = $this->normalizeInput($modifiedById);
		if ($modifiedById === [])
		{
			return [];
		}

		$stored = $this->findStored(array_keys($modifiedById));

		$digests = [];
		$withoutDigest = [];
		foreach ($modifiedById as $templateId => $modified)
		{
			$row = $stored[$templateId] ?? null;
			if ($row !== null && $this->isUsable($row, $modified))
			{
				$digests[$templateId] = $row['digest'];
			}
			else
			{
				$withoutDigest[] = $templateId;
			}
		}

		$parsed = $this->parseBodies($withoutDigest);

		$result = [];
		foreach (array_keys($modifiedById) as $templateId)
		{
			$result[$templateId] = $digests[$templateId] ?? $parsed[$templateId] ?? TemplateDigest::empty();
		}

		return $result;
	}

	/**
	 * @return array<int, DateTime|null>
	 */
	private function normalizeInput(array $modifiedById): array
	{
		$normalized = [];
		foreach ($modifiedById as $templateId => $modified)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0)
			{
				$normalized[$templateId] = $modified instanceof DateTime ? $modified : null;
			}
		}

		return $normalized;
	}

	/**
	 * A missing table (the files are newer than the database) leaves every template to the fallback.
	 *
	 * @param list<int> $templateIds
	 * @return array<int, array{digest: TemplateDigest, parserVersion: int, templateModified: ?DateTime}>
	 */
	private function findStored(array $templateIds): array
	{
		try
		{
			return $this->repository->findByTemplateIds($templateIds);
		}
		catch (SqlQueryException $exception)
		{
			if ($this->repository->isAvailable())
			{
				throw $exception;
			}

			return [];
		}
	}

	/**
	 * @param array{digest: TemplateDigest, parserVersion: int, templateModified: ?DateTime} $row
	 */
	private function isUsable(array $row, ?DateTime $modified): bool
	{
		if (
			$row['parserVersion'] !== TemplateDigestParser::PARSER_VERSION
			|| !$this->hasReadableSetupCodes($row['digest'])
		)
		{
			return false;
		}

		$snapshot = $row['templateModified'];
		if ($snapshot === null || $modified === null)
		{
			return $snapshot === $modified;
		}

		return $snapshot->getTimestamp() === $modified->getTimestamp();
	}

	/**
	 * The setup codes are keys of the constants: anything but a string would break the normalization of the row.
	 */
	private function hasReadableSetupCodes(TemplateDigest $digest): bool
	{
		foreach ($digest->activeSetupConstantIds ?? [] as $constantId)
		{
			if (!is_string($constantId))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<int> $templateIds
	 * @return array<int, TemplateDigest>
	 */
	private function parseBodies(array $templateIds): array
	{
		if ($templateIds === [])
		{
			return [];
		}

		$rows = WorkflowTemplateTable::query()
			->setSelect(['ID', 'TEMPLATE'])
			->whereIn('ID', $templateIds)
			->exec()
		;

		$parser = ServiceLocator::getInstance()->get(TemplateDigestParser::class);
		$parsed = [];
		while ($row = $rows->fetch())
		{
			$templateId = (int)$row['ID'];
			$body = is_array($row['TEMPLATE'] ?? null) ? $row['TEMPLATE'] : [];
			try
			{
				$parsed[$templateId] = $parser->parse($body);
			}
			catch (SqlException $exception)
			{
				throw $exception;
			}
			catch (\Throwable $exception)
			{
				// a body that cannot be parsed (e.g. not encodable for the revision) must not fail the page
				$parsed[$templateId] = TemplateDigest::empty();
				$this->logParseFailure($templateId, $exception);
			}
		}

		return $parsed;
	}

	private function logParseFailure(int $templateId, \Throwable $exception): void
	{
		$this->getLogger()?->warning(
			'Bizproc template digest of template {templateId} is not derived on the hit: {message}',
			[
				'templateId' => $templateId,
				'message' => $exception->getMessage(),
			],
		);
	}

	private function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory(alwaysReturnLogger: false))->createById(self::LOGGER_ID);
	}
}
