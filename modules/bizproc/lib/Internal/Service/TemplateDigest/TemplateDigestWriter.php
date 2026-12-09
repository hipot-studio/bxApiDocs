<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateDigest;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Feature\AiAgent\TemplateDigestFlag;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * Keeps the stored digest of a template in step with its body: the row matches the body saved last or is absent.
 *
 * Every method runs in a transaction of its own, a savepoint inside the transaction of the caller. A database
 * error rolls that level back and is thrown on, so the loader rolls back the whole save; a missing table is not
 * an error - the grid then reads the bodies.
 */
final class TemplateDigestWriter
{
	private const LOGGER_ID = 'bizproc.template_digest';

	public function __construct(
		private readonly TemplateDigestRepository $repository = new TemplateDigestRepository(),
	)
	{
	}

	/**
	 * Called before the body or the type is written: until the new digest is committed there is none.
	 */
	public function forgetBeforeBodyWrite(int $templateId): void
	{
		$this->forget($templateId);
	}

	public function forget(int $templateId): void
	{
		if ($templateId <= 0)
		{
			return;
		}

		$this->runInTransaction(fn() => $this->repository->deleteIfExists($templateId));
	}

	/**
	 * Derives the digest from the body read under the lock of the template row, not from the event:
	 * a concurrent write past the loader may have stored another body by then.
	 *
	 * @param array|null $eventTemplate Body of the write that triggered the call.
	 * @param string|null $eventRevision Revision of $eventTemplate, reused only when the stored body is identical.
	 */
	public function rewrite(int $templateId, ?array $eventTemplate = null, ?string $eventRevision = null): void
	{
		if ($templateId <= 0)
		{
			return;
		}

		if (!Feature::isEnabled(TemplateDigestFlag::class))
		{
			$this->forget($templateId);

			return;
		}

		$this->runInTransaction(
			fn() => $this->rewriteLocked($templateId, $eventTemplate, $eventRevision),
		);
	}

	/**
	 * A write that kept the body and the type moved MODIFIED from $before to $after: the digest of the body stays
	 * valid, so its snapshot follows without reading the body.
	 */
	public function shiftSnapshot(int $templateId, ?DateTime $before, ?DateTime $after): void
	{
		if (
			$templateId <= 0
			|| $before?->getTimestamp() === $after?->getTimestamp()
			|| !Feature::isEnabled(TemplateDigestFlag::class)
		)
		{
			return;
		}

		$this->runInTransaction(
			fn() => $this->shiftSnapshotLocked($templateId, $before, $after),
		);
	}

	private function shiftSnapshotLocked(int $templateId, ?DateTime $before, ?DateTime $after): void
	{
		if (WorkflowTemplateTable::lockRow($templateId))
		{
			$this->repository->moveSnapshot($templateId, $before, $after);
		}
	}

	private function rewriteLocked(int $templateId, ?array $eventTemplate, ?string $eventRevision): void
	{
		$template = WorkflowTemplateTable::lockRow($templateId) ? $this->readNodesTemplate($templateId) : null;
		if ($template === null)
		{
			$this->repository->deleteIfExists($templateId);

			return;
		}

		$body = $template['TEMPLATE'];
		$revision = $eventTemplate !== null && $body === $eventTemplate ? $eventRevision : null;

		try
		{
			$digest = $this->getParser()->parse($body, $revision);
			$this->repository->save($templateId, $digest, $template['MODIFIED']);
		}
		catch (SqlException $exception)
		{
			throw $exception;
		}
		catch (\Throwable $exception)
		{
			$this->repository->deleteIfExists($templateId);
			$this->logParseFailure($templateId, $exception);
		}
	}

	/**
	 * The body is read only for a template of nodes: other types never have a digest.
	 *
	 * @return array{TEMPLATE: array, MODIFIED: ?DateTime}|null
	 */
	private function readNodesTemplate(int $templateId): ?array
	{
		$row = WorkflowTemplateTable::query()
			->setSelect(['TYPE', 'MODIFIED'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		if (!$row || $row['TYPE'] !== WorkflowTemplateType::Nodes->value)
		{
			return null;
		}

		$bodyRow = WorkflowTemplateTable::query()
			->setSelect(['TEMPLATE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return [
			'TEMPLATE' => is_array($bodyRow['TEMPLATE'] ?? null) ? $bodyRow['TEMPLATE'] : [],
			'MODIFIED' => $row['MODIFIED'] instanceof DateTime ? $row['MODIFIED'] : null,
		];
	}

	/**
	 * @throws \Throwable a database error once this level is rolled back, unless the table is missing
	 */
	private function runInTransaction(callable $work): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$work();
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			if ($exception instanceof SqlException && !$this->isRepositoryAvailable())
			{
				return;
			}

			throw $exception;
		}

		$connection->commitTransaction();
	}

	/**
	 * A nested rollback on MySQL reports itself with TransactionException, and a deadlock leaves no savepoint
	 * to roll back to: neither may hide the error that caused the rollback.
	 */
	private function rollback(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (SqlException)
		{
		}
	}

	private function isRepositoryAvailable(): bool
	{
		try
		{
			return $this->repository->isAvailable();
		}
		catch (\Throwable)
		{
			return true;
		}
	}

	private function getParser(): TemplateDigestParser
	{
		return ServiceLocator::getInstance()->get(TemplateDigestParser::class);
	}

	private function logParseFailure(int $templateId, \Throwable $exception): void
	{
		$this->getLogger()?->warning(
			'Bizproc template digest of template {templateId} is not derived: {message}',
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
