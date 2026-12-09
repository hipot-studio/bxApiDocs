<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

use Bitrix\Sale\PaySystem\Polling\ExternalPayment;

/**
 * Sber B2B details of an SBP B2B payment link kept in the DATA of its external payment record.
 */
final class LinkData
{
	/** QR code identifier of the link in SBP. */
	public const QRC_ID = 'qrcId';
	/** Payee account the link was registered for. */
	public const ACCOUNT = 'account';
	/** Transaction that paid the payment. */
	public const PAID_DOCGUID = 'paidDocguid';
	/** Handled transaction statuses in the "docguid:status" form. */
	public const PROCESSED = 'processed';

	public static function getAccount(ExternalPayment $link): string
	{
		return (string)$link->getDataValue(self::ACCOUNT, '');
	}

	public static function getPaidDocguid(ExternalPayment $link): ?string
	{
		$docguid = $link->getDataValue(self::PAID_DOCGUID);

		return is_string($docguid) && $docguid !== '' ? $docguid : null;
	}

	/**
	 * @return string[]
	 */
	public static function getProcessed(ExternalPayment $link): array
	{
		$processed = $link->getDataValue(self::PROCESSED, []);

		return is_array($processed) ? array_values(array_map('strval', $processed)) : [];
	}

	public static function makeProcessedKey(string $docguid, string $status): string
	{
		return $docguid . ':' . $status;
	}

	/**
	 * Returns a copy of the link with the given details replaced.
	 *
	 * @param array<string, mixed> $values Keys of this class and their new values.
	 * @param array<string, mixed> $changes Other changes of the record.
	 */
	public static function with(ExternalPayment $link, array $values, array $changes = []): ExternalPayment
	{
		return $link->with(array_merge($changes, [
			'data' => array_merge($link->data, $values),
		]));
	}
}
