<?php

declare(strict_types=1);

namespace Bitrix\Vote\Service;

use Bitrix\Main\Result;
use Bitrix\Main\Type\Dictionary;
use Bitrix\Vote\User;
use Bitrix\Vote\Vote;

/** @internal A callback payload prepared once and reused by the database phase. */
final class PreparedBallot extends Result
{
	public ?Dictionary $eventResult = null;
	public bool $pollCounterWritten = false;

	public function __construct(
		public readonly Vote $vote,
		public readonly User $user,
		public readonly array $identity,
		public readonly array $eventFields = [],
		public readonly array $answers = [],
		public readonly array $eventIdsToDelete = [],
		public readonly array $params = [],
		public readonly bool $recall = false,
	)
	{
		parent::__construct();
	}
}
