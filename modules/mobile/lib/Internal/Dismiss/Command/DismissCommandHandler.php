<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Dismiss\Command;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Dismiss\DismissCode;
use Bitrix\Mobile\Internal\Dismiss\Service\DismissService;
use Bitrix\Mobile\Internal\Dismiss\Storage\DismissRevisionMismatchException;
use Bitrix\Mobile\Internal\Dismiss\Storage\DismissStorage;
use Psr\Log\LoggerInterface;

final class DismissCommandHandler
{
	/** @var \Closure(): int the current moment in Unix seconds */
	private readonly \Closure $now;

	/**
	 * @param (\Closure(): int)|null $now the current moment in Unix seconds, time() by default
	 */
	public function __construct(
		private readonly DismissStorage $storage,
		private readonly LoggerInterface $logger,
		?\Closure $now = null,
	)
	{
		$this->now = $now ?? static fn (): int => time();
	}

	/**
	 * The moment a term of the command is checked against, Unix seconds.
	 */
	public function now(): int
	{
		return ($this->now)();
	}

	/**
	 * The error of the Result reaches the client as is, so the cause of a failure goes to the log only.
	 *
	 * @return Result with the whole state after the write,
	 * array{codes: string[], until: array<array-key, int>, revision: int}, as data
	 */
	public function __invoke(DismissCommand $command): Result
	{
		$result = new Result();

		try
		{
			$code = DismissCode::tryFrom($command->code)
				?? throw new ArgumentException('Dismiss code is invalid.', 'code');

			$service = new DismissService($this->storage, $command->userId);

			return $result->setData($service->dismissWithState($code, $command->until, $command->expectedRevision));
		}
		catch (DismissRevisionMismatchException)
		{
			return $result->addError(new Error(
				'Dismissed codes are not at the expected revision.',
				DismissCommand::ERROR_REVISION_MISMATCH,
			));
		}
		catch (\Exception $exception)
		{
			$this->logger->error('Could not dismiss the code.', [
				'exception' => $exception,
				'userId' => $command->userId,
				'code' => $command->code,
				'until' => $command->until,
			]);

			return $result->addError(new Error('Could not dismiss the code.', DismissCommand::ERROR_CODE_FAILED));
		}
	}
}
