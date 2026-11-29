<?php

namespace Bitrix\Sign\Type\Protocol;

use Bitrix\Sign\Compatibility;
use Bitrix\Sign\Type\Member\Role;

/**
 * The stages of the signing in the order the protocol tells them: the side of the company hands the document
 * over, the reviewers endorse it, those who fill it in follow, the employees sign it.
 *
 * The protocol reads its members stage after stage, each stage in the order of member ids, and the cursor
 * carries the stage of the member it stopped at. Both take the stage from here, so a page never starts in the
 * middle of another one.
 *
 * @see \Bitrix\Sign\Service\Sign\Protocol\ProtocolReadService
 * @see \Bitrix\Sign\Item\Protocol\ProtocolCursor
 */
final class ProtocolStage
{
	public const REPRESENTATION = 1;
	public const REVIEW = 2;
	public const FILLING = 3;
	public const SIGNING = 4;

	/** A row whose role cannot be told at all: the protocol prints it after every stage it knows. */
	public const UNKNOWN = 5;

	private const BY_ROLE = [
		Role::ASSIGNEE => self::REPRESENTATION,
		Role::REVIEWER => self::REVIEW,
		Role::EDITOR => self::FILLING,
		Role::SIGNER => self::SIGNING,
	];

	/**
	 * The stage of a member, read the way the rest of the protocol reads their role: a row written before the
	 * role column appeared keeps it empty, and the role is restored from the party.
	 */
	public static function byMemberRole(?string $role, ?int $party = null): int
	{
		$resolved = $role ?? Compatibility\Role::createByParty($party);

		return self::BY_ROLE[$resolved] ?? self::UNKNOWN;
	}

	public static function isValid(int $stage): bool
	{
		return $stage >= self::REPRESENTATION && $stage <= self::UNKNOWN;
	}
}
