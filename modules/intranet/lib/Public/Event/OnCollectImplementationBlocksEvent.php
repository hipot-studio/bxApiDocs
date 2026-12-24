<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Event;

use Bitrix\Intranet\Public\Dto\ImplementationSection\BlockDefinitionCollection;
use Bitrix\Main\Event;

class OnCollectImplementationBlocksEvent extends Event
{
	private readonly BlockDefinitionCollection $blocks;

	public function __construct()
	{
		parent::__construct('intranet', 'onCollectImplementationBlocks');
		$this->blocks = new BlockDefinitionCollection();
	}

	public function addBlocks(BlockDefinitionCollection $blocks): void
	{
		foreach ($blocks as $block)
		{
			$this->blocks->add($block);
		}
	}

	public function getBlocks(): BlockDefinitionCollection
	{
		return clone $this->blocks;
	}
}
