<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection;

use Bitrix\Intranet\Entity\Collection\UserCollection;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\HeaderDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\IntegratorDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\PageDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\ProgressDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\ResponsibleDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\SectionDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\StepActionDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\StepDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\SubsectionDto;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Page;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Progress;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Section;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Step\Step;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Section\Subsection;
use Bitrix\Main\Localization\Loc;
use Bitrix\Intranet\Public\Dto\ImplementationSection\BlockDefinitionCollection;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\ModuleBlockDto;
use Bitrix\Intranet\Infrastructure\ImplementationSection\Dto\DtoCollection;

class PageDtoMapper
{
	public function toDto(Page $page): PageDto
	{
		return new PageDto(
			$this->toHeader($page),
			new DtoCollection(SectionDto::class, ...array_map(
				fn(Section $section) => $this->toSection($section, $page->responsibles),
				[...$page->state->getSections()],
			)),
			$this->toProgress($page->state->getProgress()),
		);
	}

	/**
	 * @return DtoCollection<ModuleBlockDto>
	 */
	public function toModuleBlocks(BlockDefinitionCollection $moduleBlocks): DtoCollection
	{
		$blocks = [];

		foreach ($moduleBlocks as $definition)
		{
			$blocks[] = new ModuleBlockDto(
				$definition->moduleId,
				$definition->code,
				$definition->title,
				$definition->description,
				$definition->iconCode,
				['type' => $definition->action->type, 'value' => $definition->action->value],
				$definition->disabled,
				$definition->buttonText,
				$definition->iconActive,
			);
		}

		return new DtoCollection(ModuleBlockDto::class, ...$blocks);
	}

	public function toAssignment(Section $section, ?int $chatId): array
	{
		$steps = [];

		foreach ($section->getSubsections() as $subsection)
		{
			foreach ($subsection->getSteps() as $step)
			{
				$steps[$step->getCode()] = $this->stepStatus($step);
			}
		}

		return ['responsibleId' => $section->getResponsibleId(), 'chatId' => $chatId, 'steps' => $steps];
	}

	public function toResponsibleStatus(User $user): string
	{
		return match (true) {
			$user->isIntegrator() => 'integrator',
			$user->isAdmin() => 'admin',
			$user->isIntranet() => 'employee',
			($user->getExternalAuthId() ?? '') === '' => 'user',
			default => 'external',
		};
	}

	private function toHeader(Page $page): HeaderDto
	{
		$header = $page->state->getHeader();
		$integrator = $page->integrator;

		return new HeaderDto(
			$header->getSetupPath()?->value,
			$header->getChatId(),
			$integrator->id === null || $integrator->id <= 0
				? null
				: new IntegratorDto($integrator->id, $integrator->name ?? '', $integrator->logo),
			$page->onboarding,
			$page->state->getProgress()->getPercent(),
		);
	}

	private function toSection(Section $section, UserCollection $users): SectionDto
	{
		$responsibleId = $section->getResponsibleId();
		$responsible = $responsibleId === null ? null : $users->getByUserId($responsibleId);

		return new SectionDto(
			$section->getCode(),
			$section->getModuleId(),
			$this->title('SECTION', $section->getCode()),
			$responsibleId,
			$responsible === null ? null : $this->toResponsible($responsible),
			$this->toProgress($section->getProgress()),
			new DtoCollection(
				SubsectionDto::class,
				...array_map($this->toSubsection(...), $section->getSubsections()),
			),
		);
	}

	private function toResponsible(User $user): ResponsibleDto
	{
		$photoId = $user->getPersonalPhoto();
		$avatar = ($photoId ?? 0) > 0 ? \CFile::GetPath($photoId) : null;

		return new ResponsibleDto(
			$user->getId(),
			trim((string)$user->getName() . ' ' . (string)$user->getLastName()),
			$avatar === false ? null : $avatar,
			trim((string)$user->getWorkPosition()),
			$this->toResponsibleStatus($user),
		);
	}

	private function toProgress(Progress $progress): ProgressDto
	{
		return new ProgressDto($progress->completed, $progress->total, $progress->getPercent());
	}

	private function toSubsection(Subsection $subsection): SubsectionDto
	{
		return new SubsectionDto(
			$subsection->getCode(),
			$this->title('SUBSECTION', $subsection->getCode()),
			$subsection->isDisabled(),
			new DtoCollection(
				StepDto::class,
				...array_map($this->toStep(...), $subsection->getSteps()),
			),
		);
	}

	private function toStep(Step $step): StepDto
	{
		$action = $step->getAction();

		return new StepDto(
			$step->getCode(),
			$this->title('STEP', $step->getCode()),
			$this->stepStatus($step),
			$step->isDisabled(),
			$action === null ? null : new StepActionDto($action->type, $action->url, $action->code),
		);
	}

	private function stepStatus(Step $step): string
	{
		return $step->isDisabled() ? StepDto::STATUS_DISABLED : $step->getStatus()->value;
	}

	private function title(string $kind, string $code): string
	{
		return Loc::getMessage('INTRANET_IMPLEMENTATION_SECTION_' . $kind . '_' . strtoupper($code) . '_TITLE') ?? $code;
	}
}
