<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Connection;

use Bitrix\Disk\Document\Vibeoffice\Webhook\SignaturePolicyRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

final class DepartingConfirmations
{
	public const OPTION = 'disk_vibeoffice_departing_confirmations';

	public static function deriveKey(#[\SensitiveParameter] string $webhookSecret): string
	{
		return hash_hmac('sha256', 'vibeoffice:departing-window-closed:v1', $webhookSecret, true);
	}

	public static function fromSource(PlatformSource $source): array
	{
		return [
			'namespace' => $source->namespace,
			'until' => $source->until,
			'key' => bin2hex(self::deriveKey($source->webhookSecret())),
			'receiveMin' => $source->receiveMin,
			'policyBindingId' => $source->policyBindingId,
			'fingerprint' => $source->policyBindingId === null ? null
				: SignaturePolicyRepository::keyFingerprint($source->policyBindingId, $source->webhookSecret()),
		];
	}

	public static function read(): array
	{
		return self::decode(Option::getRealValue('disk', self::OPTION, ''));
	}

	public static function readPrimaryOptions(): array
	{
		$names = [
			self::OPTION, DepartingSources::OPTION, 'disk_vibeoffice_server', 'disk_vibeoffice_key_id',
			'disk_vibeoffice_api_secret', 'disk_vibeoffice_webhook_secret',
		];
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			$helper = $connection->getSqlHelper();
			$quoted = implode(', ', array_map(
				static fn(string $name): string => "'" . $helper->forSql($name) . "'",
				$names,
			));
			$result = $connection->query(
				"SELECT NAME, VALUE FROM b_option WHERE MODULE_ID = 'disk' AND NAME IN ($quoted)",
			);
			$options = [];
			while ($row = $result->fetch())
			{
				$options[$row['NAME']] = $row['VALUE'];
			}

			return $options;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public static function decode(#[\SensitiveParameter] ?string $raw): array
	{
		if ($raw === null)
		{
			return [];
		}
		try
		{
			$records = Json::decode($raw);
		}
		catch (\Throwable)
		{
			throw new DepartingSourcesDamaged('The departing confirmations option is damaged.');
		}
		if (!is_array($records) || !str_starts_with(ltrim($raw), '{'))
		{
			throw new DepartingSourcesDamaged('The departing confirmations option is damaged.');
		}
		$fields = ['namespace', 'until', 'key', 'receiveMin', 'policyBindingId', 'fingerprint'];
		foreach ($records as $id => $record)
		{
			if (
				!self::isHash($id) || !is_array($record) || count($record) !== count($fields)
				|| array_diff($fields, array_keys($record)) !== [] || !self::isHash($record['namespace'])
				|| !self::isHash($record['key']) || hash('sha256', hex2bin($record['key'])) !== $id
				|| !is_int($record['until']) || $record['until'] <= 0 || !in_array($record['receiveMin'], [1, 2], true)
				|| ($record['policyBindingId'] === null ? $record['fingerprint'] !== null
					: !self::isHash($record['policyBindingId']) || !self::isHash($record['fingerprint']))
			)
			{
				throw new DepartingSourcesDamaged('The departing confirmations option is damaged.');
			}
		}

		return $records;
	}

	public static function persist(#[\SensitiveParameter] array $records): void
	{
		if ($records === [])
		{
			Option::delete('disk', ['name' => self::OPTION, 'site_id' => '']);
		}
		else
		{
			Option::set('disk', self::OPTION, Json::encode((object)$records));
		}
	}

	private static function isHash(mixed $value): bool
	{
		return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
	}
}
