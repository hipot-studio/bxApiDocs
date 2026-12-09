<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Runtime\Mixins;

use Bitrix\Bizproc\Internal\Entity\Workflow\LastValuesContext;

trait LastValuesContextTrait
{
	/** Actual executable version and accepted captures of the root of this workflow. */
	private ?LastValuesContext $lastValuesContext = null;

	public function getLastValuesContext(): ?LastValuesContext
	{
		return $this->getRootActivity()->lastValuesContext;
	}

	public function setLastValuesContext(?LastValuesContext $context): void
	{
		$this->getRootActivity()->lastValuesContext = $context;
	}

	/** The workflow shell of a deserialized root is not bound to that root yet. */
	public function getOwnLastValuesContext(): ?LastValuesContext
	{
		return $this->lastValuesContext;
	}
}
