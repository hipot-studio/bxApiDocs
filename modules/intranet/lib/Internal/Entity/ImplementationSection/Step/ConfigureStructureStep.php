<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

use Bitrix\Intranet\Internal\Integration\Humanresources\DepartmentRepository;

final class ConfigureStructureStep extends Step
{
	public const CODE = 'configure_structure';

	private const DEFAULT_STRUCTURE_NODE_COUNT = 4;

	public function __construct(private readonly ?DepartmentRepository $departments = null)
	{
	}

	public function getAction(): ?Action
	{
		return Action::slider('/hr/structure/');
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		$count = ($this->departments ?? new DepartmentRepository())
			->getDefaultStructureNodeCount(self::DEFAULT_STRUCTURE_NODE_COUNT + 1)
		;

		return $count > 0 && $count !== self::DEFAULT_STRUCTURE_NODE_COUNT;
	}
}
