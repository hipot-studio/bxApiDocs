<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Webhook;

use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingConfirmations;
use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingSources;
use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingSourcesDamaged;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformNamespace;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class DepartingWindow
{
	public const CLOSED = 'departing_window_closed';
	public const KEY_ID_HEADER = 'X-VO-Departing-Key-Id';
	public const PROOF_HEADER = 'X-VO-Departing-Proof';
	private const CAPABILITY = 'accept_departing_window_closed_v1';
	private static ?\WeakMap $responses = null;

	public static function confirm(
		HttpRequest $request,
		#[\SensitiveParameter] string $rawBody,
		string $timestamp,
		string $signature,
		string $keyId,
		string $proof,
		int $version,
		int $deliveryId,
		\Closure $sign,
		array $departing,
		int $now,
	): bool
	{
		if (!self::isHex($keyId, 64) || !self::isHex($proof, 64))
		{
			return false;
		}
		$record = self::find($keyId, $departing, DepartingConfirmations::read(), $now);
		if ($record === null)
		{
			return false;
		}
		$message = "request\n$signature\n$timestamp\n" . hash('sha256', $rawBody);
		if (!self::matches($record, $message, $proof, $sign, $signature))
		{
			return false;
		}
		try
		{
			$payload = Json::decode($rawBody);
		}
		catch (ArgumentException)
		{
			return false;
		}
		$capability = $payload[self::CAPABILITY] ?? null;
		$nonce = $capability['nonce'] ?? null;
		$sequence = $payload['snapshot_seq'] ?? null;
		if (
			($payload['event'] ?? null) !== 'document.saved' || ($capability['delivery_id'] ?? null) !== $deliveryId
			|| ($capability['key_id'] ?? null) !== $keyId || !self::isHex($nonce, 32) || !is_int($sequence) || $sequence < 1
		)
		{
			return false;
		}

		$lock = (new ConnectionGuard())->withLock(static function () use (
			$keyId, $message, $proof, $sign, $signature, $version, $now, $deliveryId, $sequence, $nonce,
		): Result {
			$options = DepartingConfirmations::readPrimaryOptions();
			$sources = DepartingSources::decode($options[DepartingSources::OPTION] ?? null);
			$activeSecret = $options['disk_vibeoffice_webhook_secret'] ?? '';
			if ($activeSecret === '' || PlatformNamespace::origin($options['disk_vibeoffice_server'] ?? '') === null)
			{
				throw new SignaturePolicyUnavailable(
					'departing_settings_incomplete', 'The current webhook settings are incomplete.',
				);
			}
			if (self::isActiveKey($activeSecret, $keyId, $sign, $signature))
			{
				return new Result();
			}
			foreach ($sources as $source)
			{
				if ($source->until > $now && self::isActiveKey($source->webhookSecret(), $keyId, $sign, $signature))
				{
					return new Result();
				}
			}

			$fresh = self::find($keyId, $sources, DepartingConfirmations::decode(
				$options[DepartingConfirmations::OPTION] ?? null,
			), $now);
			if ($fresh === null || !self::matches($fresh, $message, $proof, $sign, $signature))
			{
				return new Result();
			}
			$policies = new SignaturePolicyRepository();
			if ($fresh['source'] !== null)
			{
				$source = $fresh['source'];
				$policies->accept($version, static fn() => null, $source->webhookSecret(), $source);
			}
			else
			{
				$policies->acceptArchived(
					$version, $fresh['policyBindingId'], $fresh['receiveMin'], $fresh['fingerprint'],
				);
			}
			$body = Json::encode([
				'code' => self::CLOSED, 'delivery_id' => $deliveryId, 'snapshot_seq' => $sequence, 'nonce' => $nonce,
			]);
			$confirmation = self::mac($fresh, "response\n$proof\n410\n" . hash('sha256', $body));

			return (new Result())->setData([
				'body' => $body, 'confirmation' => $confirmation, 'deliveryId' => $deliveryId,
			]);
		});
		if (!$lock->isSuccess())
		{
			throw new SignaturePolicyUnavailable('departing_switch_busy', 'The platform switch is in progress.');
		}
		if ($lock->getData() === [])
		{
			return false;
		}
		self::$responses ??= new \WeakMap();
		self::$responses[$request] = $lock->getData();

		return true;
	}

	public static function applyResponse(HttpRequest $request, HttpResponse $response): ?int
	{
		$confirmation = self::$responses[$request] ?? null;
		if ($confirmation === null || $response->getStatus() !== 410)
		{
			return null;
		}
		unset(self::$responses[$request]);
		$response->setContent($confirmation['body']);
		$headers = $response->getHeaders();
		$headers->set('Content-Type', 'application/json');
		$headers->set('Cache-Control', 'no-store');
		$headers->set('X-VO-Departing-Confirmation', $confirmation['confirmation']);

		return $confirmation['deliveryId'];
	}

	private static function find(string $keyId, array $sources, #[\SensitiveParameter] array $archive, int $now): ?array
	{
		$record = isset($archive[$keyId]) && $archive[$keyId]['until'] <= $now
			? $archive[$keyId] + ['source' => null] : null
		;
		foreach ($sources as $source)
		{
			if ($source->until > $now
				|| hash('sha256', DepartingConfirmations::deriveKey($source->webhookSecret())) !== $keyId)
			{
				continue;
			}
			if ($record !== null)
			{
				throw new DepartingSourcesDamaged('The departing confirmation source is ambiguous.');
			}
			$record = DepartingConfirmations::fromSource($source) + ['source' => $source];
		}

		return $record;
	}

	private static function matches(
		#[\SensitiveParameter] array $record, string $message, string $proof, \Closure $sign, string $signature,
	): bool
	{
		return hash_equals(self::mac($record, $message), $proof)
			&& ($record['source'] === null || hash_equals($sign($record['source']->webhookSecret()), $signature));
	}

	private static function isActiveKey(
		#[\SensitiveParameter] string $secret, string $keyId, \Closure $sign, string $signature,
	): bool
	{
		return hash('sha256', DepartingConfirmations::deriveKey($secret)) === $keyId
			|| hash_equals($sign($secret), $signature);
	}

	private static function mac(#[\SensitiveParameter] array $record, string $message): string
	{
		return hash_hmac('sha256', $message, hex2bin($record['key']));
	}

	private static function isHex(mixed $value, int $length): bool
	{
		return is_string($value) && strlen($value) === $length && preg_match('/\A[0-9a-f]+\z/D', $value) === 1;
	}
}
