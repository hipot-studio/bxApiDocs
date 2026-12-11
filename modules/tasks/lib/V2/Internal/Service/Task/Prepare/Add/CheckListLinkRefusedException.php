<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add;

use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Control\Exception\TaskAddException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;
use Throwable;

/**
 * Refusals the link to a checklist item meets while the task is being prepared, told in the language of the
 * add path: the web answer carries both the code and the text of the refusal, the legacy one the text alone.
 *
 * The codes are the ones the link service refuses with, so a client that already knows them needs no second
 * dictionary of its own; the refusal the link service never met continues their row.
 */
class CheckListLinkRefusedException extends TaskAddException
{
	public const CODE_EXISTING_TASK = 7;

	public static function featureDisabled(): self
	{
		return self::refuse('FEATURE_DISABLED', TaskLinkException::CODE_FEATURE_DISABLED);
	}

	/**
	 * The item gives birth to a task of its own, so a request naming a task that already exists is no creation
	 * at all: the write would go over that task instead.
	 */
	public static function existingTask(): self
	{
		return self::refuse('EXISTING_TASK', self::CODE_EXISTING_TASK);
	}

	public static function itemNotFound(): self
	{
		return self::refuse('ITEM_NOT_FOUND', TaskLinkException::CODE_ITEM_NOT_FOUND);
	}

	public static function rootItem(): self
	{
		return self::refuse('ROOT_ITEM', TaskLinkException::CODE_ROOT_ITEM);
	}

	/**
	 * @param Throwable|null $previous The refusal of the storage, when the item was taken while the task was
	 * being written and not before.
	 */
	public static function itemAlreadyLinked(?Throwable $previous = null): self
	{
		return self::refuse('ITEM_ALREADY_LINKED', TaskLinkException::CODE_ITEM_ALREADY_LINKED, $previous);
	}

	public static function accessDenied(): self
	{
		return self::refuse('ACCESS_DENIED', TaskLinkException::CODE_ACCESS_DENIED);
	}

	private static function refuse(string $reason, int $code, ?Throwable $previous = null): self
	{
		Loc::loadMessages(__FILE__);

		return new self(
			(string)Loc::getMessage("TASKS_CHECKLIST_LINK_REFUSED_{$reason}"),
			$code,
			previous: $previous,
		);
	}
}
