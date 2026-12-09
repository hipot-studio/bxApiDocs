<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TemplateDigest;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Feature\AiAgent\TemplateDigestFlag;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestRepository;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestWriter;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Public entry point of one step of the fill of the template digests, driven by the background stepper.
 *
 * Every template of nodes is rewritten, a current row included: the writer rereads the body under the lock of the
 * template row, so a pass never leaves a row of an older body. A template has no transaction shared with the next
 * one. The cursor moves past a failed template: a template that keeps failing would otherwise stall the pass.
 */
final class TemplateDigestFillService
{
	private const STEP_TEMPLATES_LIMIT = 50;

	public function fillStep(int $lastTemplateId): TemplateDigestFillStepResult
	{
		if (!Feature::isEnabled(TemplateDigestFlag::class) || !$this->getRepository()->isAvailable())
		{
			return new TemplateDigestFillStepResult(true, $lastTemplateId, 0);
		}

		$templateIds = $this->selectTemplateIds($lastTemplateId);
		if (!$templateIds)
		{
			return new TemplateDigestFillStepResult(true, $lastTemplateId, 0);
		}

		$writer = $this->getWriter();
		foreach ($templateIds as $templateId)
		{
			try
			{
				$writer->rewrite($templateId);
			}
			catch (\Throwable $exception)
			{
				// the template id has to be in the message: the cursor never comes back to a failed template,
				// and the grid reads its body until the template is saved again
				Application::getInstance()->getExceptionHandler()->writeToLog(
					new \RuntimeException(
						'Template digest fill failed, template id: ' . $templateId,
						0,
						$exception,
					),
				);
			}

			$lastTemplateId = $templateId;
		}

		return new TemplateDigestFillStepResult(false, $lastTemplateId, count($templateIds));
	}

	/**
	 * Ids only: the body is read by the writer one template at a time.
	 *
	 * @return list<int>
	 */
	private function selectTemplateIds(int $lastTemplateId): array
	{
		$rows = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->where('ID', '>', $lastTemplateId)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::STEP_TEMPLATES_LIMIT)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['ID'], $rows);
	}

	private function getRepository(): TemplateDigestRepository
	{
		return ServiceLocator::getInstance()->get(TemplateDigestRepository::class);
	}

	private function getWriter(): TemplateDigestWriter
	{
		return ServiceLocator::getInstance()->get(TemplateDigestWriter::class);
	}
}
