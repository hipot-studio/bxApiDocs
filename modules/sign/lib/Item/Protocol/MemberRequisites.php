<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Contract;

/**
 * Who a member of the protocol was, and where the answer came from: the snapshot taken when the member
 * completed their action, or the profile as it looks now. The source travels with the values, because a
 * reader has to know whether a position belongs to the moment of the signature or to today.
 */
final class MemberRequisites implements Contract\Item
{
	public const SOURCE_SNAPSHOT = 'snapshot';
	public const SOURCE_PROFILE = 'profile';

	/**
	 * A member that is not a person - a company signing on its own behalf, a representative addressed by role -
	 * has no profile and no place in the company structure, so there is nothing about them to snapshot and
	 * nothing to warn the reader about.
	 */
	public const SOURCE_ENTITY = 'entity';

	public function __construct(
		public readonly ?string $name,
		public readonly ?string $position,
		public readonly ?string $department,
		public readonly string $source,
		/** As of when the values describe the member. Known for a snapshot, and only for a recent one. */
		public readonly ?DateTime $capturedAt = null,
		/**
		 * What the member is now, where it disagrees with the snapshot: `name`, `department`, `position`. Empty
		 * when nothing changed, when there is nothing to compare against, or when the caller asked for none.
		 *
		 * @var array<string, string|null>
		 */
		public readonly array $current = [],
	)
	{
	}

	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'position' => $this->position,
			'department' => $this->department,
			'source' => $this->source,
			'capturedAt' => $this->capturedAt,
			'current' => $this->current,
		];
	}
}
