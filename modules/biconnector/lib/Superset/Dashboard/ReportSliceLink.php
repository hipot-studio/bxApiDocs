<?php

namespace Bitrix\BIConnector\Superset\Dashboard;

use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\Filter\AppliedFilters;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Security\Cipher;
use Bitrix\Main\Security\SecurityException;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

final class ReportSliceLink
{
	private const VERSION = 3;
	private const PREVIOUS_VERSION = 2;
	private const MAX_LENGTH = 4096;
	private const SIGNATURE_SALT = 'biconnector.dashboard.report-slice.v1';

	public static function fields(
		int $id,
		array $resolvedFilters,
		array $urlParams,
		array $charts,
		array $overview,
		array $nativeConfig,
	): array
	{
		$chartIds = array_column($charts, 'id');
		$slice = ReportSlice::fromRead(
			$id, $resolvedFilters, $urlParams, $chartIds, $overview['filter_coverage'] ?? [], $nativeConfig,
			$overview['meta']['period'] ?? null, $overview['available_filters'] ?? [],
		);
		$fields = ['effectiveSlice' => $slice, 'sourceStatus' => 'unavailable'];
		if ($slice === null)
		{
			return $fields;
		}
		$fields['effectiveSlice']['urlParams'] = (object)$slice['urlParams'];
		$token = self::encode($slice, $nativeConfig);
		if ($token !== null)
		{
			$uri = SupersetDashboardTable::wakeUpObject($id)->getDetailUrl(['biSlice' => $token]);
			$fields['sourceStatus'] = 'ready';
			$fields['sourceUrl'] = rtrim(UrlManager::getInstance()->getHostUrl(), '/') . $uri->getUri();
		}

		return $fields;
	}

	public static function encode(array $slice, array $config): ?string
	{
		$controls = ReportSlice::nativeControls($slice, $config);
		if ($controls === null)
		{
			return null;
		}
		$json = json_encode(
			[self::VERSION, self::schemaFingerprint($config, $controls), $slice],
			JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
		);
		if ($json === false || strlen($json) > self::MAX_LENGTH)
		{
			return null;
		}

		try
		{
			$signer = new Signer();
			// Some datasets use a person's name as their actual filter key. Keep the selection opaque in URLs.
			$encrypted = (new Cipher())->encrypt($json, $signer->getSignature('encryption', self::SIGNATURE_SALT));
			$value = rtrim(strtr(base64_encode($encrypted), '+/', '-_'), '=');
			$token = $signer->sign($value, self::SIGNATURE_SALT);
		}
		catch (BadSignatureException | SecurityException)
		{
			return null;
		}

		return strlen($token) <= self::MAX_LENGTH ? $token : null;
	}

	public static function decode(mixed $token, int $id): ?array
	{
		if (!is_string($token) || $token === '' || strlen($token) > self::MAX_LENGTH)
		{
			return null;
		}

		try
		{
			$signer = new Signer();
			$value = $signer->unsign($token, self::SIGNATURE_SALT);
			$ciphertext = base64_decode(strtr($value, '-_', '+/'), true);
			if ($ciphertext === false)
			{
				return null;
			}
			$json = (new Cipher())->decrypt($ciphertext, $signer->getSignature('encryption', self::SIGNATURE_SALT));
			$data = json_decode($json, true, 16);
		}
		catch (BadSignatureException | SecurityException)
		{
			return null;
		}

		$slice = $data[2] ?? null;
		if (!is_array($slice)
			|| !in_array($data[0] ?? null, [1, self::PREVIOUS_VERSION, self::VERSION], true)
			|| !is_string($data[1] ?? null)
			|| ($slice['dashboardId'] ?? null) !== $id || !is_array($slice['appliedFilters'] ?? null)
			|| !is_array($slice['period'] ?? null) || !is_array($slice['urlParams'] ?? null))
		{
			return null;
		}

		return ['version' => $data[0], 'slice' => $slice, 'fingerprint' => $data[1]];
	}

	public static function matchesConfiguration(array $source, array $config): bool
	{
		$slice = $source['slice'];
		$controls = ReportSlice::nativeControls($slice, $config);
		if ($controls === null)
		{
			return false;
		}
		if (in_array($source['version'], [self::PREVIOUS_VERSION, self::VERSION], true))
		{
			$includePresentation = $source['version'] === self::PREVIOUS_VERSION;

			return $source['fingerprint'] === self::schemaFingerprint($config, $controls, $includePresentation);
		}
		if ($source['fingerprint'] === self::fingerprint($config))
		{
			return true;
		}

		// V1 signed the entire configuration. Accept a previous absolute default only if its full hash matches.
		$period = $slice['period'];
		$range = AppliedFilters::toSupersetTimeRange($period['from'], $period['to']);
		foreach ($config as $key => $filter)
		{
			if (($filter['id'] ?? null) === $controls['period']['id'])
			{
				$config[$key]['defaultDataMask'] = [
					'extraFormData' => ['time_range' => $range],
					'filterState' => ['value' => $range],
				];
				break;
			}
		}

		return $source['fingerprint'] === self::fingerprint($config);
	}

	private static function schemaFingerprint(array $config, array $controls, bool $includePresentation = false): string
	{
		$overriddenIds = array_column($controls, 'id');
		foreach ($config as $key => $filter)
		{
			if (!is_array($filter))
			{
				continue;
			}
			if (in_array($filter['id'] ?? null, $overriddenIds, true))
			{
				unset($config[$key]['defaultDataMask']);
			}
			if (!$includePresentation)
			{
				unset($config[$key]['name'], $config[$key]['description']);
				if (is_array($config[$key]['defaultDataMask']['filterState'] ?? null))
				{
					unset($config[$key]['defaultDataMask']['filterState']['label']);
				}
			}
		}

		return self::fingerprint($config);
	}

	private static function fingerprint(array $config): string
	{
		return hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
	}
}
