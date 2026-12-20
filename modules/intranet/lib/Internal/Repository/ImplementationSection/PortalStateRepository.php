<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Repository\ImplementationSection;

use Bitrix\Intranet\Internal\Entity\ImplementationSection\Header;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\PortalState;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\BasicSettingsSection;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Main\Entity\EntityCollection;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\SetupPath;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\StepStatus;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Json;

class PortalStateRepository
{
	private ?PortalState $state = null;

	public function load(): PortalState
	{
		if ($this->state !== null)
		{
			return $this->state;
		}

		try
		{
			$data = Json::decode(Option::get('intranet', 'implementation_section_state', ''));
		}
		catch (ArgumentException)
		{
			$data = [];
		}

		$data = is_array($data) ? $data : [];
		$this->state = new PortalState($this->createHeader($data), $this->restoreSections($data));

		return $this->state;
	}

	public function save(PortalState $state): void
	{
		$header = $state->getHeader();
		$data = [
			'portal' => [
				'selectedPath' => $header->getSetupPath()?->value,
				'chatId' => $header->getChatId(),
			],
			'sections' => [],
		];

		foreach ($state->getSections() as $section)
		{
			$statuses = [];

			foreach ($section->getSubsections() as $subsection)
			{
				foreach ($subsection->getSteps() as $step)
				{
					if ($step->getStatus() !== StepStatus::NotStarted)
					{
						$statuses[$step->getCode()] = $step->getStatus()->value;
					}
				}
			}

			$data['sections'][$section->getId()] = [
				'responsibleId' => $section->getResponsibleId(),
				'stepStatuses' => $statuses,
			];
		}

		try
		{
			Option::set('intranet', 'implementation_section_state', Json::encode($data));

			$this->state = $state;
		}
		catch (SystemException $exception)
		{
			throw new PersistenceException('Implementation state was not updated.', $exception);
		}
	}

	protected function createSections(): EntityCollection
	{
		return new EntityCollection(
			new BasicSettingsSection(),
		);
	}

	private function createHeader(array $data): Header
	{
		$portal = is_array($data['portal'] ?? null) ? $data['portal'] : [];
		$selectedPath = $portal['selectedPath'] ?? null;
		$setupPath = is_string($selectedPath) ? SetupPath::tryFrom($selectedPath) : null;

		return new Header($setupPath, $this->normalizeId($portal['chatId'] ?? null));
	}

	private function restoreSections(array $data): EntityCollection
	{
		$storedSections = is_array($data['sections'] ?? null) ? $data['sections'] : [];
		$sections = $this->createSections();

		foreach ($sections as $section)
		{
			$key = $section->getId();
			$stored = is_array($storedSections[$key] ?? null) ? $storedSections[$key] : [];
			$this->applySectionState($section, $stored);
		}

		return $sections;
	}

	private function applySectionState(Section $section, array $stored): void
	{
		$statuses = is_array($stored['stepStatuses'] ?? null) ? $stored['stepStatuses'] : [];

		foreach ($section->getSubsections() as $subsection)
		{
			foreach ($subsection->getSteps() as $step)
			{
				$savedStatus = $statuses[$step->getCode()] ?? null;
				$status = is_string($savedStatus) ? StepStatus::tryFrom($savedStatus) : null;

				if ($status !== null && !$step->isDisabled())
				{
					$step->setStatus($status);
				}
			}
		}

		$section->setResponsibleId($this->normalizeId($stored['responsibleId'] ?? null));
	}

	private function normalizeId(mixed $value): ?int
	{
		if (!is_int($value) && !(is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1))
		{
			return null;
		}

		$id = (int)$value;

		return $id > 0 ? $id : null;
	}
}
