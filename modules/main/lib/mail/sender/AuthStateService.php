<?php

declare(strict_types=1);

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\Mail\Smtp\AuthCheckResult;

class AuthStateService
{
	public const LEGACY_GENERATION = '00000000000000000000000000000000';

	public function captureNativeSaveBaseline(int $senderId, ?string $generation): ?array
	{
		return (new AuthStateRecorder())->captureNativeSaveBaseline($senderId, $generation);
	}

	public function recordNativeSave(
		int $senderId,
		string $generation,
		array $validatedSmtp,
		AuthCheckResult $outcome,
		?array $baseline = null
	): void
	{
		(new AuthStateRecorder())->recordNativeSave($senderId, $generation, $validatedSmtp, $outcome, $baseline);
	}

	public function forgetDeletedSender(int $id): void
	{
		// State belongs to the sender row and is removed with it.
	}
}
