<?php

namespace Bitrix\MessageService\Providers\Edna\WhatsApp;

use Bitrix\Main\Data\Cache;

/**
 * Per-request correlation store for the Edna delivery fallback.
 *
 * A single Open Line message with N files is split into N separate Edna sends
 * (N requestId), while CONNECTOR_MID of the IM message keeps only the last one:
 * every send overwrites the param (\CIMMessageParam::Set in imopenlines Connector).
 * To resend the exact failed file on an async media failure, each file send is
 * remembered here keyed by its requestId.
 *
 * Managed cache is used (same mechanism as \Bitrix\MessageService\Providers\CacheManager):
 * it survives across the separate callback HTTP request, expires by TTL and needs
 * no schema. A miss (evicted or expired record) degrades gracefully to the
 * CONNECTOR_MID fallback in \Bitrix\MessageService\Providers\Edna\WhatsApp\OpenLineDeliveryStatus.
 */
class DeliveryFallbackStore
{
	private const CACHE_DIR = '/messageservice/ednaru/delivery_fallback';
	private const TTL = 86400; // Edna delivery callback window (~1 day).

	/**
	 * @param array{imMessageId:int,imChatId:int,connectorChatId:string,line:int,fileLink:string,fileName:string} $record
	 */
	public static function save(string $requestId, array $record): void
	{
		if ($requestId === '')
		{
			return;
		}

		$cache = Cache::createInstance();
		$key = self::key($requestId);
		$cache->clean($key, self::CACHE_DIR);
		$cache->initCache(self::TTL, $key, self::CACHE_DIR);
		$cache->startDataCache();
		$cache->endDataCache($record);
	}

	public static function get(string $requestId): ?array
	{
		if ($requestId === '')
		{
			return null;
		}

		$cache = Cache::createInstance();
		if ($cache->initCache(self::TTL, self::key($requestId), self::CACHE_DIR))
		{
			$value = $cache->getVars();

			return is_array($value) ? $value : null;
		}

		return null;
	}

	public static function delete(string $requestId): void
	{
		if ($requestId === '')
		{
			return;
		}

		Cache::createInstance()->clean(self::key($requestId), self::CACHE_DIR);
	}

	private static function key(string $requestId): string
	{
		return md5($requestId);
	}
}
