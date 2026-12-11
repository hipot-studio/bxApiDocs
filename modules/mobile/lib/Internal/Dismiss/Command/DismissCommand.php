<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Dismiss\Command;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Dismiss\DismissCode;

/**
 * Closes an element for a user. The answer carries the whole list, because that answer is what the
 * client stores: the server is the authority on what is closed, not the device.
 */
final class DismissCommand extends AbstractCommand
{
	public const ERROR_CODE_INVALID = 'DISMISS_CODE_INVALID';
	public const ERROR_CODE_FAILED = 'DISMISS_FAILED';
	public const ERROR_UNTIL_INVALID = 'DISMISS_UNTIL_INVALID';
	public const ERROR_REVISION_MISMATCH = 'DISMISS_REVISION_MISMATCH';

	/**
	 * @param int|null $until the moment the closure ends, Unix seconds; null closes the code for good
	 * @param int|null $expectedRevision the revision the caller read the list at: the code is closed only
	 *     while the list is still at it, otherwise nothing is written; null closes it unconditionally
	 */
	public function __construct(
		public readonly int $userId,
		public readonly string $code,
		private readonly DismissCommandHandler $handler,
		public readonly ?int $until = null,
		public readonly ?int $expectedRevision = null,
	)
	{
	}

	/**
	 * The rule on the code is a gate and not a validate(): a failed validate() of the base throws,
	 * while the client of the action has to get the refusal back as a Result with a stable code.
	 * A command that does not pass the gate is never executed.
	 *
	 * A term that has already come would turn the closure into a removal of the code, so it is refused.
	 */
	protected function beforeRun(): ?Result
	{
		if (DismissCode::tryFrom($this->code) === null)
		{
			return (new Result())->addError(new Error('Dismiss code is invalid.', self::ERROR_CODE_INVALID));
		}

		if ($this->until !== null && $this->until <= $this->handler->now())
		{
			return (new Result())->addError(new Error('Dismiss term is not in the future.', self::ERROR_UNTIL_INVALID));
		}

		return null;
	}

	protected function execute(): Result
	{
		return ($this->handler)($this);
	}
}
