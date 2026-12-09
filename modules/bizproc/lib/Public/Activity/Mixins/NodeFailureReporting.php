<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Activity\Mixins;

use Bitrix\Bizproc\Public\Activity\Interface\NodeFailureReporter;
use Bitrix\Main\Error;

/**
 * The implementation of {@see NodeFailureReporter}: the node names the codes whose text a user may read and
 * the general phrase shown for any other failure.
 *
 * The journal gets the failure record with the shown text, preceded by the original text when that one
 * differs - the technical details stay in the journal and never reach ErrorMessage. The first failure of an
 * execution is the one reported: a later one is journaled as an ordinary record, so a consequence does not
 * overwrite its cause.
 */
trait NodeFailureReporting
{
	/** @return list<string> */
	abstract protected function getShownFailureCodes(): array;

	abstract protected function getFailureMessage(): string;

	public function fail(Error $error): void
	{
		if (!$this instanceof NodeFailureReporter)
		{
			throw new \LogicException(static::class . ' uses NodeFailureReporting without implementing NodeFailureReporter');
		}

		$original = trim($error->getMessage());
		if ($this->hasNodeFailed())
		{
			$this->trackError($original);

			return;
		}

		$shown =
			$original !== '' && in_array((string)$error->getCode(), $this->getShownFailureCodes(), true)
				? $original
				: $this->getFailureMessage()
		;
		if ($original !== $shown)
		{
			$this->trackError($original);
		}
		$this->trackError($shown);
		$this->setNodeErrorMessage($shown);
	}
}
