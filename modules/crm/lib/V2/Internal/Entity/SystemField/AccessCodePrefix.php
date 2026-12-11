<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\SystemField;

/**
 * The kinds of access code a setting of a system field may address - the one place they are listed.
 * A write checks the code against this list, and a reader resolves the name of an addressee by it.
 *
 * The list is what the selector of addressees of the configurator produces plus the codes the employees
 * of a node of the new company structure carry, because a stored code is matched against exactly those.
 * What is deliberately absent is the code of one intranet department without its subdepartments
 * (`D<id>`): it is written by another widget - the permissions of roles - into a storage of its own, the
 * move of a portal to the new structure does not rename it, and a form would show its number where the
 * name of the addressee belongs. Absent as well is the bare code of a node (`SN<id>`), which nobody
 * carries and no selector builds.
 *
 * The letters repeat `\Bitrix\HumanResources\Type\AccessCodeType` instead of being taken from it: the
 * vocabulary has to be answerable on a portal without the module of the company structure, and the cases
 * of an enum cannot be built out of the cases of another one. Nothing here builds a code either: the
 * codes arrive from the selector of addressees of the configurator and are matched against this list.
 *
 * @internal
 */
enum AccessCodePrefix: string
{
	/** One employee. */
	case USER = 'U';

	/** An intranet department with its subdepartments - what a portal stores until it moves. */
	case INTRANET_DEPARTMENT_RECURSIVE = 'DR';

	/** A department of the new structure together with the nodes under it. */
	case STRUCTURE_DEPARTMENT_RECURSIVE = 'SNDR';

	/** A team of the new structure together with the nodes under it. */
	case STRUCTURE_TEAM_RECURSIVE = 'SNTR';

	/** A department of the new structure, that node alone. */
	case STRUCTURE_DEPARTMENT = 'SND';

	/** A team of the new structure, that node alone. */
	case STRUCTURE_TEAM = 'SNT';

	/**
	 * The kind of $accessCode, or `null` when it is of no kind known here.
	 *
	 * The longest matching prefix wins, and that is not a detail of the implementation: `SNDR5` begins
	 * with `SND` as well, and reading it as that kind would leave `R5` where an identifier is expected.
	 */
	public static function detect(string $accessCode): ?self
	{
		$detected = null;
		foreach (self::cases() as $case)
		{
			if (!str_starts_with($accessCode, $case->value))
			{
				continue;
			}

			if ($detected === null || strlen($case->value) > strlen($detected->value))
			{
				$detected = $case;
			}
		}

		return $detected;
	}

	/**
	 * The identifier $accessCode addresses, or `null` when the code is not of this kind or carries
	 * anything but a number after the prefix.
	 */
	public function idOf(string $accessCode): ?int
	{
		if (!str_starts_with($accessCode, $this->value))
		{
			return null;
		}

		$id = substr($accessCode, strlen($this->value));

		return preg_match('/^[0-9]+$/D', $id) === 1 ? (int)$id : null;
	}

	/** Whether the code addresses a node of the new company structure. */
	public function isStructureNode(): bool
	{
		return match ($this)
		{
			self::STRUCTURE_DEPARTMENT_RECURSIVE,
			self::STRUCTURE_TEAM_RECURSIVE,
			self::STRUCTURE_DEPARTMENT,
			self::STRUCTURE_TEAM => true,
			default => false,
		};
	}
}
