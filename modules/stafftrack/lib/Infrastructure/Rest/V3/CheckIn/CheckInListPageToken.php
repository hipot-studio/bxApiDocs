<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn;

use Bitrix\Main\Security\Cipher;
use Bitrix\Main\Security\SecurityException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\StaffTrack\Internal\Service\CheckIn\CheckInDayRowsReader;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\LocalPeriod;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarkerPosition;

/**
 * Opaque page token of check-in.list: the position of the last marker of a page bound to the request.
 * The payload is encrypted with a key derived from the key of the portal and then signed (encrypt-then-MAC),
 * so a client neither reads the position nor forges it. Every field is still checked on decoding.
 */
final class CheckInListPageToken
{
	public const VERSION = 1;

	private const ENCRYPTION_SALT = 'stafftrack.checkin.list.page.key';
	private const SIGN_SALT = 'stafftrack.checkin.list.page.v1';
	private const ENCRYPTION_KEY_SOURCE = 'page-token-key';
	private const MAC_LENGTH = 32;
	private const MAX_LENGTH = 512;
	private const MAX_JSON_DEPTH = 2;
	private const SCOPE_LENGTH = 16;
	private const BASE64URL_PATTERN = '/^[A-Za-z0-9_-]+$/';

	/**
	 * @param list<string>|null $kinds null means no filter, which differs from the list of all kinds
	 */
	public static function scopeOf(?int $userId, string $dateFrom, string $dateTo, ?array $kinds): string
	{
		if ($kinds !== null)
		{
			$kinds = array_values(array_unique(array_map('strval', $kinds)));
			sort($kinds, SORT_STRING);
		}

		$canonical = json_encode(
			['u' => $userId, 'f' => $dateFrom, 't' => $dateTo, 'k' => $kinds],
			JSON_THROW_ON_ERROR,
		);

		return substr(sha1($canonical), 0, self::SCOPE_LENGTH);
	}

	/**
	 * @throws SecurityException
	 */
	public static function encode(PeriodMarkerPosition $position, string $scope): string
	{
		$payload = json_encode(
			[
				'v' => self::VERSION,
				'u' => $position->userId,
				't' => $position->time,
				'i' => $position->markerId,
				'h' => $scope,
			],
			JSON_THROW_ON_ERROR,
		);

		return self::seal($payload);
	}

	public static function decode(string $token, string $scope, LocalPeriod $period): ?PeriodMarkerPosition
	{
		$payload = self::decodePayload($token);
		if ($payload === null)
		{
			return null;
		}

		$version = $payload['v'] ?? null;
		$hash = $payload['h'] ?? null;
		if ($version !== self::VERSION || !is_string($hash) || !hash_equals($scope, $hash))
		{
			return null;
		}

		$userId = $payload['u'] ?? null;
		$time = $payload['t'] ?? null;
		$markerId = $payload['i'] ?? null;
		if (
			!is_int($userId) || $userId <= 0
			|| !is_int($time) || !self::isTimeOfPeriod($time, $period)
			|| !is_int($markerId) || $markerId < 0
		)
		{
			return null;
		}

		return new PeriodMarkerPosition($userId, $time, $markerId);
	}

	/**
	 * @throws SecurityException
	 */
	private static function seal(string $payload): string
	{
		$encrypted = (new Cipher())->encrypt($payload, self::getEncryptionKey());
		$mac = hex2bin((new Signer())->getSignature($encrypted, self::SIGN_SALT));

		return rtrim(strtr(base64_encode($encrypted . $mac), '+/', '-_'), '=');
	}

	private static function open(string $token): ?string
	{
		if ($token === '' || strlen($token) > self::MAX_LENGTH || !preg_match(self::BASE64URL_PATTERN, $token))
		{
			return null;
		}

		$base64 = strtr($token, '-_', '+/');
		$padding = strlen($base64) % 4;
		$binary = base64_decode($padding === 0 ? $base64 : $base64 . str_repeat('=', 4 - $padding), true);
		if ($binary === false || strlen($binary) <= self::MAC_LENGTH)
		{
			return null;
		}

		$encrypted = substr($binary, 0, -self::MAC_LENGTH);
		$mac = substr($binary, -self::MAC_LENGTH);
		if (!(new Signer())->validate($encrypted, bin2hex($mac), self::SIGN_SALT))
		{
			return null;
		}

		try
		{
			return (new Cipher())->decrypt($encrypted, self::getEncryptionKey());
		}
		catch (SecurityException)
		{
			return null;
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function decodePayload(string $token): ?array
	{
		$json = self::open($token);
		if ($json === null)
		{
			return null;
		}

		$payload = json_decode($json, true, self::MAX_JSON_DEPTH);

		return is_array($payload) && !array_is_list($payload) ? $payload : null;
	}

	/**
	 * A marker of the period starts inside the window its points are read from.
	 */
	private static function isTimeOfPeriod(int $time, LocalPeriod $period): bool
	{
		[$windowStart] = CheckInDayRowsReader::getWideDayBoundaries($period->from);
		[, $windowEnd] = CheckInDayRowsReader::getWideDayBoundaries($period->to);

		return $time >= $windowStart->getTimestamp() && $time <= $windowEnd->getTimestamp();
	}

	private static function getEncryptionKey(): string
	{
		return (new Signer())->getSignature(self::ENCRYPTION_KEY_SOURCE, self::ENCRYPTION_SALT);
	}
}
