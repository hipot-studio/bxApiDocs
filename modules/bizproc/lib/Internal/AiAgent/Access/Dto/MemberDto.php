<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\Dto;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * A person of the composition of a launched AI agent copy, as the wizard of settings shows him.
 *
 * The owner travels in the same list and is told apart by a flag of his own: he is not a member - no row of
 * the composition stands behind him - and the wizard still shows him beside the members, so the reader sees
 * whom the agent belongs to without asking a second question.
 *
 * Only what the composition is drawn with is here. Neither the right to dispose of the copy nor the state of
 * a request belongs to a person of the list: the first is one answer for the whole list and travels beside
 * it, the second lives in the row of the list of agents.
 */
final class MemberDto implements Arrayable
{
	public function __construct(
		public readonly int $id,
		public readonly string $fullName,
		public readonly string $photoUrl,
		public readonly bool $isOwner,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'fullName' => $this->fullName,
			'photoUrl' => $this->photoUrl,
			'isOwner' => $this->isOwner,
		];
	}
}
