<?php

declare(strict_types=1);

namespace Bitrix\Tasksmobile\Dto;

final class ProjectListMetaDto
{
	public function __construct(
		public readonly bool $isPortalProjectsEmpty,
		public readonly bool $canCreateProject,
	)
	{
	}
}
