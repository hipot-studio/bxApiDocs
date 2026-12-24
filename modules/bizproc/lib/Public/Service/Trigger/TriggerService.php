<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Trigger;

use Bitrix\Bizproc\Internal\Repository\Trigger\TriggerRepository;
use Bitrix\Bizproc\Internal\Service\Container;
use Bitrix\Main\DI\ServiceLocator;

class TriggerService
{
	private TriggerRepository $repository;

	public function __construct()
	{
		$this->repository = ServiceLocator::getInstance()->get(TriggerRepository::class);
	}

	/**
	 * @param array{0: string, 1: string, 2: string} $complexType [moduleId, entity, documentType]
	 */
	public function hasStartTrigger(string $triggerType, array $complexType): bool
	{
		if (count($complexType) < 3)
		{
			return false;
		}

		[$moduleId, $entity, $documentType] = $complexType;

		return $this->repository->hasStartTrigger($triggerType, $moduleId, $entity, $documentType);
	}

	/**
	 * Document types of the events the triggers of a template react to, by the same rules the settings panel
	 * and the capability catalog publish them for a node. A trigger without a document, one left on the
	 * `Workflow` pseudo-document and one whose document type cannot be resolved are not listed.
	 *
	 * @param array $template Template activities as stored: a list of activities or a single root activity.
	 *
	 * @return list<array{name: string, type: string, documentType: array{0: string, 1: string, 2: string}}>
	 */
	public function getEventDocumentTypes(array $template): array
	{
		$result = [];
		$this->collectEventDocumentTypes(isset($template['Type']) ? [$template] : $template, $result);

		return $result;
	}

	private function collectEventDocumentTypes(array $activities, array &$result): void
	{
		$runtime = \CBPRuntime::getRuntime();

		foreach ($activities as $activity)
		{
			if (!is_array($activity))
			{
				continue;
			}

			$type = is_string($activity['Type'] ?? null) ? $activity['Type'] : '';
			if ($type !== '' && $runtime->isTriggerActivity($type))
			{
				$properties = is_array($activity['Properties'] ?? null) ? $activity['Properties'] : [];
				$documentType = Container::instance()
					->getComplexActivityService()
					->getPublishedDocumentTypeForNode($type, $properties)
				;
				if ($documentType !== null)
				{
					$result[] = [
						'name' => (string)($activity['Name'] ?? ''),
						'type' => $type,
						'documentType' => $documentType,
					];
				}
			}

			if (!empty($activity['Children']) && is_array($activity['Children']))
			{
				$this->collectEventDocumentTypes($activity['Children'], $result);
			}
		}
	}
}
