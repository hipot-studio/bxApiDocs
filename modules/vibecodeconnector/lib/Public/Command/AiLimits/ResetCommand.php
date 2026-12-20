<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\AiLimits;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;
use Bitrix\Main\UuidGenerator;
use Bitrix\Main\Validation\Rule\Recursive\Validatable;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\AiLimitsResetRequest;

final class ResetCommand extends AbstractCommand
{
	private function __construct(
		private readonly string $scope,
		#[Validatable]
		private readonly AiLimitsResetRequest $request,
		private readonly ResetCommandHandler $handler,
	)
	{
	}

	/** Creates a new confirmation. Persist request()->toArray() before sending for durable recovery. */
	public static function personal(
		array $expectedWindows,
		string $expectedRevision,
		?string $requestPortalKey = null,
		?ResetCommandHandler $handler = null,
	): self
	{
		return self::create('personal', $expectedWindows, $expectedRevision, $requestPortalKey, $handler);
	}

	/** Creates a new company confirmation with its own request identifier. */
	public static function company(
		array $expectedWindows,
		string $expectedRevision,
		?string $requestPortalKey = null,
		?ResetCommandHandler $handler = null,
	): self
	{
		return self::create('company', $expectedWindows, $expectedRevision, $requestPortalKey, $handler);
	}

	/** Restores the original confirmation; never generates a replacement request identifier. */
	public static function restorePersonal(array $parameters, ?ResetCommandHandler $handler = null): self
	{
		return new self('personal', AiLimitsResetRequest::fromArray($parameters), $handler ?? new ResetCommandHandler());
	}

	/** Restores the original company confirmation. */
	public static function restoreCompany(array $parameters, ?ResetCommandHandler $handler = null): self
	{
		return new self('company', AiLimitsResetRequest::fromArray($parameters), $handler ?? new ResetCommandHandler());
	}

	public function scope(): string
	{
		return $this->scope;
	}

	public function request(): AiLimitsResetRequest
	{
		return $this->request;
	}

	protected function execute(): Result
	{
		return ($this->handler)($this);
	}

	private static function create(
		string $scope,
		array $expectedWindows,
		string $expectedRevision,
		?string $requestPortalKey,
		?ResetCommandHandler $handler,
	): self
	{
		$parameters = [
			'requestId' => UuidGenerator::generateV4(),
			'expectedWindows' => $expectedWindows,
			'expectedRevision' => $expectedRevision,
		];
		if ($requestPortalKey !== null)
		{
			$parameters['requestPortalKey'] = $requestPortalKey;
		}

		return new self($scope, AiLimitsResetRequest::fromArray($parameters), $handler ?? new ResetCommandHandler());
	}
}
