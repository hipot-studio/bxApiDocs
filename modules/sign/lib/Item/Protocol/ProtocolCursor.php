<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Type\Protocol\ProtocolStage;

/**
 * Where a reader of the protocol stands: the stage of the process and the member. That is exactly what the
 * protocol is ordered by, so the next page is read as "everything after this position" instead of "skip this
 * many rows" - an offset would hand over a member twice, or skip one, whenever the rows before them change.
 *
 * The position is built of values that never change for a member: their role decides the stage, and the id is
 * given once. A position built of the moment of the signature would not survive the walk of a living document
 * - a member who signs while the reader holds a page moves inside such an order, and the walk would pass them
 * by unnoticed and print a legally meaningful protocol short of a member.
 *
 * @see \Bitrix\Sign\Repository\MemberRepository::listProtocolMembersByDocumentIdAndRole()
 */
final class ProtocolCursor implements Contract\Item
{
	private const SEPARATOR = '.';

	// D: without it a line break at the end of the value passes for the end of the position
	private const PATTERN = '/^([1-5])\.([1-9]\d{0,18})$/D';

	public function __construct(
		public readonly int $stage,
		public readonly int $memberId,
	)
	{
	}

	public static function fromMember(Item\Member $member): self
	{
		return new self(
			stage: ProtocolStage::byMemberRole($member->role, $member->party),
			memberId: (int)$member->id,
		);
	}

	/**
	 * The cursor travels through the address bar of the reader and comes back, so it is untrusted input:
	 * anything that is not a position is refused instead of being read as the beginning of the document. A
	 * client walking with a broken cursor would otherwise loop over the first page forever.
	 */
	public static function tryDecode(?string $encoded): ?self
	{
		if ($encoded === null || $encoded === '')
		{
			return null;
		}

		if (preg_match(self::PATTERN, $encoded, $matches) !== 1)
		{
			return null;
		}

		$stage = (int)$matches[1];
		if (!ProtocolStage::isValid($stage))
		{
			return null;
		}

		return new self(stage: $stage, memberId: (int)$matches[2]);
	}

	public function encode(): string
	{
		return implode(self::SEPARATOR, [$this->stage, $this->memberId]);
	}

	/**
	 * The signers are read by a query of their own: a reader who already stands among them costs no query
	 * about the stages before them.
	 */
	public function isAmongSigners(): bool
	{
		return $this->stage >= ProtocolStage::SIGNING;
	}
}
