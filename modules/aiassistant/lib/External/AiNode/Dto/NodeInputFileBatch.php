<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

final class NodeInputFileBatch
{
	/**
	 * @param list<MartaInputFileDto> $files
	 */
	public function __construct(
		public readonly array $files,
		public readonly MartaFilePolicyDto $policy,
	)
	{
	}
}
