<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Api\Data\WorkflowTemplateHistoryService\TemplateChangeAttribution;
use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Repository\Exception\PersistenceException;

/**
 * The one writer of ACTIVE of a template on behalf of the editor and its publication: the switch goes through the
 * regular update of the loader, so the triggers, the schedules, the subscriptions and the journal follow it.
 */
class TemplateActivationWriter
{
	/**
	 * @param bool $rowLocked the caller holds the row lock of the template in its own transaction
	 * @param string|null $currentActive ACTIVE the caller has already read under that lock
	 *
	 * @throws PersistenceException when the template is not found
	 */
	public function write(
		int $templateId,
		bool $isActive,
		TemplateChangeAttribution $attribution,
		bool $rowLocked = false,
		?string $currentActive = null,
	): TemplateActivationOutcome
	{
		if ($rowLocked)
		{
			return $this->writeLocked($templateId, $isActive, $attribution, $currentActive);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if (!WorkflowTemplateTable::lockRow($templateId))
			{
				throw new PersistenceException("Workflow template {$templateId} was not found");
			}

			$outcome = $this->writeLocked($templateId, $isActive, $attribution, $currentActive);

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Bitrix\Main\DB\TransactionException)
			{
				// the nested rollback has rolled back to its savepoint already, see CBPWorkflowTemplateLoader
			}

			throw $exception;
		}

		return $outcome;
	}

	private function writeLocked(
		int $templateId,
		bool $isActive,
		TemplateChangeAttribution $attribution,
		?string $currentActive,
	): TemplateActivationOutcome
	{
		$wasActive = ($currentActive ?? $this->readActive($templateId)) === 'Y';
		if ($wasActive === $isActive)
		{
			return new TemplateActivationOutcome(changed: false, isActive: $wasActive);
		}

		$guard = ServiceLocator::getInstance()->get(TemplateActivationGuard::class);
		if ($isActive)
		{
			$block = $guard->getActivationBlock($templateId);
			if ($block !== null)
			{
				return new TemplateActivationOutcome(changed: false, isActive: false, block: $block);
			}
		}
		elseif ($guard->isActivityManaged($templateId))
		{
			return new TemplateActivationOutcome(
				changed: false,
				isActive: true,
				error: ErrorMessage::TEMPLATE_ACTIVITY_MANAGED->getCodedError(),
			);
		}

		\CBPWorkflowTemplateLoader::update(
			$templateId,
			['ACTIVE' => $isActive ? 'Y' : 'N'],
			systemImport: true,
			// UPDATED_BY names the same user the journal does, not whoever runs the request
			actorId: $attribution->userId ?? $attribution->initiatorUserId,
			rowLocked: true,
			changeAttribution: $attribution,
		);

		return new TemplateActivationOutcome(changed: true, isActive: $isActive);
	}

	private function readActive(int $templateId): string
	{
		$row = WorkflowTemplateTable::query()
			->setSelect(['ACTIVE'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		if (!is_array($row))
		{
			throw new PersistenceException("Workflow template {$templateId} was not found");
		}

		return (string)$row['ACTIVE'];
	}
}
